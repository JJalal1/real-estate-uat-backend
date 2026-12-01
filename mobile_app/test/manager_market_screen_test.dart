import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/admin/data/general_manager_repository.dart';
import 'package:real_estate_mobile/features/admin/domain/general_manager_insights.dart';
import 'package:real_estate_mobile/features/admin/presentation/manager_market_screen.dart';
import 'package:real_estate_mobile/features/broker/data/broker_repository.dart';
import 'package:real_estate_mobile/features/broker/domain/broker_models.dart';

import 'support/owner_ux_fixtures.dart' show UxAuth, uxUser;

class _ExecutiveMarket extends Fake implements GeneralManagerRepository {
  final filters = <(String, int?)>[];
  final verificationQueries = <(int, int?, String?, String?)>[];

  @override
  Future<GeneralManagerInsights> filteredMarket(String period,
      {int? governorateId}) async {
    filters.add((period, governorateId));
    final specific = governorateId != null;
    return GeneralManagerInsights.fromJson({
      'market': {
        'governorates': [
          {'id': 1, 'name': 'صنعاء'},
          {'id': 2, 'name': 'عدن'},
        ],
        'deals': {
          'total': specific ? 5 : 18,
          'sale': specific ? 3 : 11,
          'rent': specific ? 2 : 7,
          'by_governorate': [
            if (!specific)
              {'id': 1, 'name': 'صنعاء', 'total': 13, 'sale': 8, 'rent': 5},
            {'id': 2, 'name': 'عدن', 'total': 5, 'sale': 3, 'rent': 2},
          ],
        },
        'published_properties': specific ? 39 : 100,
        'pending_listing_reviews': specific ? 3 : 8,
        'by_type': [
          {'type': 'apartment', 'total': specific ? 10 : 16}
        ],
        'registrations': {
          'users': specific ? 14 : 24,
          'brokers': specific ? 3 : 6,
          'offices': specific ? 1 : 2,
          'by_governorate': [
            if (!specific)
              {
                'id': 1,
                'name': 'صنعاء',
                'users': 10,
                'brokers': 3,
                'offices': 1
              },
            {'id': 2, 'name': 'عدن', 'users': 14, 'brokers': 3, 'offices': 1},
          ],
        },
      },
    });
  }

  @override
  Future<Map<String, dynamic>> professionalVerificationRecords(int page,
      {int? governorateId, String? state, String? search}) async {
    verificationQueries.add((page, governorateId, state, search));
    return {
      'data': [
        {
          'id': 21,
          'title': 'مكتب الأفق',
          'type': 'office',
          'state': state ?? 'pending',
          'day_in_yemen': '2026-11-29',
        },
      ],
      'meta': {'current_page': page, 'last_page': page, 'total': page},
    };
  }
}

class _Directory extends Fake implements BrokerRepository {
  final filters = <(String?, String?, double?)>[];

  @override
  Future<BrokerPage<BrokerProfile>> directory({
    String? governorate,
    int page = 1,
    int perPage = 15,
    bool regionOnly = false,
    String? search,
    String? accountType,
    double? minRating,
  }) async {
    expect(regionOnly, isTrue);
    filters.add((governorate, accountType, minRating));
    return BrokerPage(
      items: const [
        BrokerProfile(
          id: 9,
          name: 'مكتب الأفق',
          type: 'office',
          verified: true,
          governorate: 'عدن',
          rating: 4.6,
          ratingCount: 5,
          completedDeals: 3,
          activeListings: 8,
        ),
      ],
      page: page,
      lastPage: page,
    );
  }
}

Future<void> _mount(WidgetTester tester, _ExecutiveMarket market,
    {BrokerRepository? directory}) async {
  tester.view
    ..devicePixelRatio = 1
    ..physicalSize = const Size(400, 800);
  addTearDown(tester.view.reset);
  await tester.pumpWidget(ProviderScope(
    overrides: [
      authControllerProvider
          .overrideWith(() => UxAuth(uxUser(roles: ['super_admin']))),
      generalManagerRepositoryProvider.overrideWithValue(market),
      if (directory != null)
        brokerRepositoryProvider.overrideWithValue(directory),
    ],
    child: MaterialApp(
      home: Consumer(builder: (context, ref, _) {
        ref.watch(authControllerProvider);
        return const ManagerMarketScreen();
      }),
    ),
  ));
  await tester.pumpAndSettle();
}

Future<void> _tap(WidgetTester tester, Finder target) async {
  await tester.scrollUntilVisible(target, 140);
  await tester.tap(target);
  await tester.pumpAndSettle();
}

void main() {
  testWidgets(
      'market filters govern the deal, live inventory and registration counts',
      (tester) async {
    final market = _ExecutiveMarket();
    await _mount(tester, market);

    expect(market.filters, [('7d', null)]);
    expect(find.text('الصفقات المكتملة'), findsOneWidget);
    expect(find.text('١٨'), findsOneWidget);
    await _tap(tester, find.text('كل المحافظات'));
    await tester.tap(find.text('عدن').last);
    await tester.pumpAndSettle();
    expect(market.filters, [('7d', null)]);
    await tester.tap(find.byKey(const ValueKey('governorate-apply')));
    await tester.pumpAndSettle();
    await _tap(tester, find.text('آخر ٧ أيام'));
    await tester.tap(find.text('آخر ٣٠ يومًا'));
    await tester.pumpAndSettle();

    expect(market.filters, [('7d', null), ('7d', 2), ('30d', 2)]);
    expect(find.text('منشورة الآن'), findsOneWidget);
    expect(find.text('٣٩'), findsOneWidget);
    expect(find.text('بانتظار المراجعة'), findsOneWidget);
    expect(find.text('توزيع العقارات حسب المحافظة'), findsNothing);

    await _tap(tester, find.text('حسب المحافظة'));
    expect(find.text('التسجيلات حسب المحافظة'), findsOneWidget);
    expect(find.widgetWithText(Table, 'عدن'), findsOneWidget);
    expect(find.widgetWithText(Table, '١٤'), findsOneWidget);
    expect(find.widgetWithText(Table, 'صنعاء'), findsNothing);
  });

  testWidgets(
      'professional verification is searchable and retains the selected governorate',
      (tester) async {
    final market = _ExecutiveMarket();
    await _mount(tester, market);
    await _tap(tester, find.text('كل المحافظات'));
    await tester.tap(find.text('عدن').last);
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('governorate-apply')));
    await tester.pumpAndSettle();
    await _tap(tester, find.text('التحقق المهني'));

    expect(find.text('طلبات التوثيق المهني'), findsOneWidget);
    expect(find.text('مكتب الأفق'), findsOneWidget);
    expect(find.text('رقم السجل'), findsOneWidget);
    expect(find.text('٢١'), findsOneWidget);
    expect(find.text('مكتب عقاري'), findsOneWidget);
    expect(find.text('اعتماد'), findsNothing);
    await tester.tap(find.text('بانتظار مستندات'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextField), '٢١');
    await tester.pump(const Duration(milliseconds: 310));
    await tester.pumpAndSettle();

    expect(market.verificationQueries.last, (1, 2, 'needs_more_info', '٢١'));
    expect(find.text('بانتظار مستندات'), findsNWidgets(2));
  });

  testWidgets(
      'manager directory exposes filters and existing public profile and chat actions',
      (tester) async {
    final directory = _Directory();
    await _mount(tester, _ExecutiveMarket(), directory: directory);
    await _tap(tester, find.text('دليل الدلالين والمكاتب'));

    expect(directory.filters, [(null, null, null)]);
    expect(find.text('الملف العام'), findsOneWidget);
    expect(find.text('محادثة'), findsOneWidget);
    expect(find.text('٨ عقارات نشطة'), findsOneWidget);
    await tester.tap(find.text('مكاتب'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('كل التقييمات'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('٤ نجوم فأكثر'));
    await tester.pumpAndSettle();

    expect(directory.filters.last, (null, 'office', 4.0));
  });
}
