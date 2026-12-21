import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/localization/app_language.dart';
import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:real_estate_mobile/core/widgets/app_components.dart';

void main() {
  test('saves and restores English, then switches back to Arabic', () async {
    String? preference;
    AppLanguageController open() => AppLanguageController(
          loadPreference: () async => preference,
          savePreference: (value) async => preference = value,
        );

    final first = open();
    expect(first.state, AppLanguage.arabic);
    await first.select(AppLanguage.english);
    first.dispose();
    expect(preference, 'en');
    final reopened = open();
    await Future<void>.delayed(Duration.zero);
    expect(reopened.state, AppLanguage.english);
    await reopened.select(AppLanguage.arabic);
    expect(preference, 'ar');
    reopened.dispose();
  });

  testWidgets('renders English LTR and Arabic RTL through the same widgets',
      (tester) async {
    Future<void> open(String language) => tester.pumpWidget(MaterialApp(
          locale: Locale(language),
          supportedLocales: const [Locale('ar'), Locale('en')],
          localizationsDelegates: const [
            AqariLocalizations.delegate,
            GlobalMaterialLocalizations.delegate,
            GlobalWidgetsLocalizations.delegate,
            GlobalCupertinoLocalizations.delegate,
          ],
          home: const AppDirectionality(child: Scaffold(
            appBar: AppAppBar(title: 'حسابي'),
            body: AppText('حفظ التخفيض', key: ValueKey('localized-action')),
          )),
        ));

    await open('en');
    await tester.pumpAndSettle();
    expect(find.text('My account'), findsOneWidget);
    expect(find.text('Save reduction'), findsOneWidget);
    expect(Directionality.of(tester.element(find.byKey(const ValueKey('localized-action')))),
        TextDirection.ltr);
    await open('ar');
    await tester.pumpAndSettle();
    expect(find.text('حسابي'), findsOneWidget);
    expect(find.text('حفظ التخفيض'), findsOneWidget);
    expect(Directionality.of(tester.element(find.byKey(const ValueKey('localized-action')))),
        TextDirection.rtl);
  });

  testWidgets('strikes the previous price and keeps the new one prominent', (tester) async {
    await tester.pumpWidget(const MaterialApp(home: Scaffold(body: AppPropertyPrice(
      price: '90000',
      previousPrice: 100000,
      currency: 'YER',
    ))));
    final stroke = find.byKey(const ValueKey('listing-previous-price'));
    expect(find.descendant(of: stroke, matching: find.text('١٠٠٬٠٠٠')), findsOneWidget);
    final size = tester.getSize(stroke);
    final primary = Theme.of(tester.element(stroke)).colorScheme.primary;
    final center = size.height * .52;
    final rise = (size.width * .035).clamp(0.0, size.height * .20).toDouble();
    final strokeWidth = (Paint()..strokeWidth = 1.15).strokeWidth;
    expect(stroke, paints..line(
      p1: Offset(0, center + rise),
      p2: Offset(size.width, center - rise),
      color: primary,
      strokeWidth: strokeWidth,
    ));
    expect(find.text('٩٠٬٠٠٠ ريال', findRichText: true), findsOneWidget);
  });
}
