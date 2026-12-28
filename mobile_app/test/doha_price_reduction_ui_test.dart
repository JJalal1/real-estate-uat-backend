import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/properties/data/property_repository.dart';
import 'package:real_estate_mobile/features/properties/domain/property_details.dart';
import 'package:real_estate_mobile/features/properties/domain/property_price_reduction.dart';
import 'package:real_estate_mobile/features/properties/presentation/listing_price_reduction_sheet.dart';
import 'doha_price_reduction_contract_test.dart' show previewJson, receiptJson;

class _EmailAuth extends AuthController {
  AuthUser user(int id) => AuthUser.fromJson({
    'id': id,
    'name': 'Synthetic email actor',
    'email': 'synthetic@example.test',
    'email_verified_at': '2026-12-28T00:00:00Z',
    'phone_verified_at': null,
    'account_status': 'active',
    'profile_completed_at': '2026-12-28T00:00:00Z',
  });
  @override
  Future<AuthUser?> build() async => user(1);
  void switchActor() => state = AsyncData(user(2));
}

class _Prices implements PropertyRepository {
  final previews = <String>[];
  final commits = <PropertyPriceReduction>[];
  final pending = <Completer<PropertyPriceReduction>>[];
  bool loseFirstResponse = false, rejectStale = false, holdPreviews = false;
  @override
  Future<PropertyPriceReduction> quotePriceReduction(
    int id,
    String amount,
  ) async {
    previews.add(amount);
    if (holdPreviews) {
      final result = Completer<PropertyPriceReduction>();
      pending.add(result);
      return result.future;
    }
    return PropertyPriceReduction.fromJson(
      previewJson(next: double.parse(amount)),
    );
  }

  @override
  Future<PropertyPriceReductionReceipt> reducePrice(
    int id,
    PropertyPriceReduction quote,
  ) async {
    commits.add(quote);
    if (rejectStale) {
      final options = RequestOptions(path: '/properties/42/price-reduction');
      throw DioException(
        requestOptions: options,
        type: DioExceptionType.badResponse,
        response: Response(
          requestOptions: options,
          statusCode: 409,
          data: {'code': 'PRICE_PREVIEW_STALE'},
        ),
      );
    }
    if (loseFirstResponse && commits.length == 1) {
      throw DioException(
        requestOptions: RequestOptions(path: '/properties/42/price-reduction'),
        type: DioExceptionType.receiveTimeout,
      );
    }
    return PropertyPriceReductionReceipt.fromJson(
      receiptJson(quote, replayed: commits.length > 1, current: quote.newPrice),
      quote,
    );
  }

  @override
  dynamic noSuchMethod(Invocation invocation) => throw UnimplementedError();
}

Future<ProviderContainer> _openSheet(
  WidgetTester tester,
  _Prices prices, {
  String language = 'ar',
}) async {
  tester.view.physicalSize = const Size(800, 1400);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);
  final container = ProviderContainer(
    overrides: [
      authControllerProvider.overrideWith(_EmailAuth.new),
      propertyRepositoryProvider.overrideWithValue(prices),
    ],
  );
  addTearDown(container.dispose);
  await container.read(authControllerProvider.future);
  final listing = PropertyDetails.fromJson({
    'id': 42,
    'title': 'حسابي',
    'purpose': 'sale',
    'currency': 'YER',
    'price': 100000,
    'is_owner': true,
    'can_reduce_price': true,
  });
  await tester.pumpWidget(
    UncontrolledProviderScope(
      container: container,
      child: MaterialApp(
        locale: Locale(language),
        supportedLocales: const [Locale('ar'), Locale('en')],
        localizationsDelegates: const [
          AqariLocalizations.delegate,
          GlobalMaterialLocalizations.delegate,
          GlobalWidgetsLocalizations.delegate,
          GlobalCupertinoLocalizations.delegate,
        ],
        home: Scaffold(
          body: Builder(
            builder: (context) => FilledButton(
              onPressed: () => showModalBottomSheet<bool>(
                context: context,
                isScrollControlled: true,
                builder: (_) => ListingPriceReductionSheet(listing: listing),
              ),
              child: const Text('open'),
            ),
          ),
        ),
      ),
    ),
  );
  await tester.tap(find.text('open'));
  await tester.pumpAndSettle();
  return container;
}

Future<void> _enterPrice(WidgetTester tester, String value) async {
  await tester.enterText(
    find.byKey(const ValueKey('listing-new-price')),
    value,
  );
  await tester.pump(const Duration(milliseconds: 400));
  await tester.pumpAndSettle();
}

void main() {
  testWidgets(
    'preview compares server dues and only explicit confirmed save refreshes data',
    (tester) async {
      final prices = _Prices();
      final container = await _openSheet(tester, prices);
      await _enterPrice(tester, '٩٠٬٠٠٠');
      expect(prices.previews, ['90000.00']);
      expect(prices.commits, isEmpty);
      expect(find.text('قبل التخفيض'), findsOneWidget);
      expect(find.text('بعد التخفيض'), findsOneWidget);
      expect(find.text('٤٥٠ ريال'), findsOneWidget);
      await tester.tap(
        find.byKey(const ValueKey('save-listing-price-reduction')),
      );
      await tester.pumpAndSettle();
      expect(prices.commits.length, 1);
      expect(container.read(propertyDataRevisionProvider), 1);
      expect(find.byType(ListingPriceReductionSheet), findsNothing);
    },
  );

  testWidgets(
    'lost response retains exactly the same preview and freezes input until replay',
    (tester) async {
      final prices = _Prices()..loseFirstResponse = true;
      await _openSheet(tester, prices);
      await _enterPrice(tester, '90000');
      final button = find.byKey(const ValueKey('save-listing-price-reduction'));
      await tester.tap(button);
      await tester.pumpAndSettle();
      expect(find.text('تحقّق من نتيجة الحفظ'), findsOneWidget);
      expect(
        tester
            .widget<TextField>(find.byKey(const ValueKey('listing-new-price')))
            .enabled,
        isFalse,
      );
      await tester.tap(button);
      await tester.pumpAndSettle();
      expect(prices.previews.length, 1);
      expect(prices.commits.length, 2);
      expect(identical(prices.commits[0], prices.commits[1]), isTrue);
      expect(find.byType(ListingPriceReductionSheet), findsNothing);
    },
  );

  testWidgets('stale server state never presents a successful save', (
    tester,
  ) async {
    final prices = _Prices()..rejectStale = true;
    final container = await _openSheet(tester, prices);
    await _enterPrice(tester, '90000');
    await tester.tap(
      find.byKey(const ValueKey('save-listing-price-reduction')),
    );
    await tester.pumpAndSettle();
    expect(
      find.text('تغيّر السعر أو السعي. حدّث المعاينة قبل الحفظ.'),
      findsOneWidget,
    );
    expect(container.read(propertyDataRevisionProvider), 0);
    expect(
      tester
          .widget<FilledButton>(
            find.byKey(const ValueKey('save-listing-price-reduction')),
          )
          .onPressed,
      isNull,
    );
  });

  testWidgets('English controls and LTR preserve the user listing title', (
    tester,
  ) async {
    final prices = _Prices();
    await _openSheet(tester, prices, language: 'en');
    expect(find.text('Reduce price'), findsOneWidget);
    expect(find.text('حسابي'), findsOneWidget);
    expect(find.text('My account'), findsNothing);
    await _enterPrice(tester, '90000.25');
    expect(find.text('Before reduction'), findsOneWidget);
    final words = find.byKey(const ValueKey('listing-new-price-in-words'));
    expect(
      tester.widget<Text>(words).data,
      isNot(matches(RegExp('[\u0600-\u06ff]'))),
    );
    expect(Directionality.of(tester.element(words)), TextDirection.ltr);
  });

  testWidgets('invalid proposals do not request a preview or write a price', (
    tester,
  ) async {
    final prices = _Prices();
    await _openSheet(tester, prices);
    for (final value in ['100000', '0', '90000.001', '1e3']) {
      await _enterPrice(tester, value);
    }
    expect(prices.previews, isEmpty);
    expect(prices.commits, isEmpty);
  });

  testWidgets('account change closes the pending operation without saving', (
    tester,
  ) async {
    final prices = _Prices();
    final container = await _openSheet(tester, prices);
    await _enterPrice(tester, '90000');
    (container.read(authControllerProvider.notifier) as _EmailAuth)
        .switchActor();
    await tester.pumpAndSettle();
    expect(find.byType(ListingPriceReductionSheet), findsNothing);
    expect(prices.commits, isEmpty);
  });

  testWidgets('late preview cannot replace the current typed proposal', (
    tester,
  ) async {
    final prices = _Prices()..holdPreviews = true;
    await _openSheet(tester, prices);
    await tester.enterText(
      find.byKey(const ValueKey('listing-new-price')),
      '90000',
    );
    await tester.pump(const Duration(milliseconds: 400));
    await tester.enterText(
      find.byKey(const ValueKey('listing-new-price')),
      '80000',
    );
    await tester.pump(const Duration(milliseconds: 400));
    expect(prices.pending.length, 2);
    prices.pending[1].complete(
      PropertyPriceReduction.fromJson(previewJson(next: 80000)),
    );
    await tester.pumpAndSettle();
    prices.pending[0].complete(
      PropertyPriceReduction.fromJson(previewJson(next: 90000)),
    );
    await tester.pumpAndSettle();
    await tester.tap(
      find.byKey(const ValueKey('save-listing-price-reduction')),
    );
    await tester.pumpAndSettle();
    expect(prices.commits.single.newPrice, 80000);
  });
}
