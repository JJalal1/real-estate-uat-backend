import 'package:real_estate_mobile/core/widgets/ebroker_add_listing_button.dart';
import 'package:real_estate_mobile/features/discovery/presentation/home_ai_search_entry.dart';
import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/localization/app_language.dart';
import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:real_estate_mobile/core/widgets/app_components.dart';
import 'package:real_estate_mobile/core/widgets/ebroker_widgets.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/account/presentation/account_screen.dart';

class _GuestAuth extends AuthController {
  @override
  Future<AuthUser?> build() async => null;
}

Widget localized(String language, Widget child) => MaterialApp(
  locale: Locale(language),
  supportedLocales: const [Locale('ar'), Locale('en')],
  localizationsDelegates: const [
    AqariLocalizations.delegate,
    GlobalMaterialLocalizations.delegate,
    GlobalWidgetsLocalizations.delegate,
    GlobalCupertinoLocalizations.delegate,
  ],
  home: AppDirectionality(child: Scaffold(body: child)),
);

void main() {
  test('English property categories preserve real-estate meaning', () {
    const en = AqariLocalizations(true);
    const categories = {'شقق':'Apartments','منازل':'Houses','فلل':'Villas','عمائر':'Buildings',
      'أراضٍ':'Land','محلات':'Shops','مكاتب':'Offices','مزارع':'Farms'};
    for (final entry in categories.entries) {
      expect(en.text(entry.key), entry.value);
    }
  });
  testWidgets('English home banner and add-listing semantics use the selected locale', (tester) async {
    final semantics = tester.ensureSemantics();
    try {
    await tester.pumpWidget(localized('en', Column(children: [
      const HomeFeatureBanner(title:'المساعد الذكي',description:'ابحث عن عقار أو جهّز إعلانك'),
      EbrokerAddListingButton(isOpen:false,onPressed:() {}),
      const EbrokerText('فلل'),
    ])));
    await tester.pumpAndSettle();
    expect(find.text('Smart assistant'), findsOneWidget);
    expect(find.text('Find a property or prepare your listing'), findsOneWidget);
    expect(find.bySemanticsLabel('Add listing'), findsOneWidget);
    expect(find.text('فلل'), findsOneWidget); // User content stays literal.
    } finally { semantics.dispose(); }
  });
  test(
    'app-owned dynamic property facts use English without changing Arabic sources',
    () {
      const ar = AqariLocalizations(false), en = AqariLocalizations(true);
      expect(ar.text('٣ غرف'), '٣ غرف');
      expect(en.text('٣ غرف'), '3 rooms');
      expect(en.text('١ حمام'), '1 bathroom');
      expect(en.text('قبل ٣ أيام'), '3 days ago');
    },
  );
  testWidgets(
    'visitor can select English then Arabic from the actual account preference',
    (tester) async {
      tester.view.physicalSize = const Size(412, 915);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.resetPhysicalSize);
      addTearDown(tester.view.resetDevicePixelRatio);
      String? stored;
      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            authControllerProvider.overrideWith(_GuestAuth.new),
            appLanguageProvider.overrideWith(
              (ref) => AppLanguageController(
                loadPreference: () async => stored,
                savePreference: (value) async {
                  stored = value;
                },
              ),
            ),
          ],
          child: Consumer(
            builder: (context, ref, _) => localized(
              ref.watch(appLanguageProvider).code,
              const AccountScreen(),
            ),
          ),
        ),
      );
      await tester.pumpAndSettle();
      final preference = find.byKey(const ValueKey('app-language-preference'));
      await tester.ensureVisible(preference);
      await tester.pumpAndSettle();
      await tester.tap(preference);
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const ValueKey('app-language-en')));
      await tester.pumpAndSettle();
      expect(stored, 'en');
      expect(find.text('Language'), findsOneWidget);
      expect(find.text('My account'), findsOneWidget);
      expect(find.text('Welcome'), findsOneWidget);
      expect(find.text('Browse properties freely and sign in when needed.'), findsOneWidget);
      await tester.ensureVisible(preference);
      await tester.pumpAndSettle();
      await tester.tap(preference);
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const ValueKey('app-language-ar')));
      await tester.pumpAndSettle();
      expect(stored, 'ar');
      expect(find.text('اللغة'), findsOneWidget);
    },
  );
  test(
    'language is saved and restored without changing session or account data',
    () async {
      String? stored;
      AppLanguageController open() => AppLanguageController(
        loadPreference: () async => stored,
        savePreference: (value) async {
          stored = value;
        },
      );
      final first = open();
      await first.select(AppLanguage.english);
      first.dispose();
      expect(stored, 'en');
      final next = open();
      await Future<void>.delayed(Duration.zero);
      expect(next.state, AppLanguage.english);
      await next.select(AppLanguage.arabic);
      expect(stored, 'ar');
      next.dispose();
    },
  );

  test(
    'slow preference load cannot overwrite a newer user selection',
    () async {
      final load = Completer<String?>();
      final controller = AppLanguageController(
        loadPreference: () => load.future,
        savePreference: (_) async {},
      );
      await controller.select(AppLanguage.english);
      load.complete('ar');
      await Future<void>.delayed(Duration.zero);
      expect(controller.state, AppLanguage.english);
      controller.dispose();
      await controller.select(AppLanguage.arabic);
    },
  );

  test('preference writes are serialized during rapid switches', () async {
    final gate = Completer<void>();
    final saved = <String>[];
    final controller = AppLanguageController(
      loadPreference: () async => null,
      savePreference: (value) async {
        if (value == 'en') await gate.future;
        saved.add(value);
      },
    );
    final en = controller.select(AppLanguage.english);
    final ar = controller.select(AppLanguage.arabic);
    gate.complete();
    await Future.wait([en, ar]);
    expect(saved, ['en', 'ar']);
    expect(controller.state, AppLanguage.arabic);
    controller.dispose();
  });

  testWidgets(
    'English is LTR, Arabic RTL, and generic user text is never translated',
    (tester) async {
      const content = Column(
        children: [
          AppText('حسابي', key: ValueKey('ui-label')),
          EbrokerText('حسابي', key: ValueKey('user-content')),
          EbrokerText.ui('المحافظة'),
        ],
      );
      await tester.pumpWidget(localized('en', content));
      await tester.pumpAndSettle();
      expect(find.text('My account'), findsOneWidget);
      expect(find.text('حسابي'), findsOneWidget);
      expect(find.text('Governorate'), findsOneWidget);
      expect(
        Directionality.of(
          tester.element(find.byKey(const ValueKey('ui-label'))),
        ),
        TextDirection.ltr,
      );
      await tester.pumpWidget(localized('ar', content));
      await tester.pumpAndSettle();
      expect(find.text('حسابي'), findsNWidgets(2));
      expect(
        Directionality.of(
          tester.element(find.byKey(const ValueKey('ui-label'))),
        ),
        TextDirection.rtl,
      );
    },
  );

  testWidgets(
    'previous price keeps cents, is struck once, and never replaces the new price',
    (tester) async {
      await tester.pumpWidget(
        localized(
          'en',
          const AppPropertyPrice(
            price: '90000.25',
            previousPrice: 100000.50,
            currency: 'YER',
          ),
        ),
      );
      await tester.pumpAndSettle();
      expect(
        find.byKey(const ValueKey('listing-previous-price')),
        findsOneWidget,
      );
      expect(find.text('100,000.5'), findsOneWidget);
      expect(
        find.text('90,000.25 Yemeni rial', findRichText: true),
        findsOneWidget,
      );
      await tester.pumpWidget(
        localized(
          'ar',
          const AppPropertyPrice(
            price: '90000.25',
            previousPrice: 80000,
            currency: 'YER',
          ),
        ),
      );
      await tester.pumpAndSettle();
      expect(
        find.byKey(const ValueKey('listing-previous-price')),
        findsNothing,
      );
      expect(find.text('٩٠٬٠٠٠٫٢٥ ريال', findRichText: true), findsOneWidget);
    },
  );
}
