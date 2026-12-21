import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/widgets/app_components.dart';
import 'package:real_estate_mobile/core/widgets/ebroker_otp_field.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/properties/data/property_repository.dart';
import 'package:real_estate_mobile/features/properties/domain/property_details.dart';
import 'package:real_estate_mobile/features/properties/domain/property_price_reduction.dart';
import 'package:real_estate_mobile/features/properties/presentation/listing_price_reduction_sheet.dart';

import 'broker_experience_ui_test.dart' show BrokerTestAuth;

class _QuoteRepository implements PropertyRepository {
  @override
  Future<PropertyPriceReduction> quotePriceReduction(int propertyId, double amount) async =>
      PropertyPriceReduction(
        currentPrice: 95000000,
        newPrice: amount,
        currency: 'YER',
        before: const PropertyPriceCharges(1900000, 190000),
        after: const PropertyPriceCharges(18, 1.8),
      );

  @override
  dynamic noSuchMethod(Invocation invocation) => throw UnimplementedError();
}

void main() {
  testWidgets('a price reduction spells out the input and displays full zeros in its comparison',
      (tester) async {
    final scope = ProviderContainer(overrides: [
      authControllerProvider.overrideWith(BrokerTestAuth.new),
      propertyRepositoryProvider.overrideWithValue(_QuoteRepository()),
    ]);
    addTearDown(scope.dispose);
    await scope.read(authControllerProvider.future);
    final property = PropertyDetails.fromJson({
      'id': 1,
      'title': 'عمارة للبيع',
      'purpose': 'sale',
      'price': 95000000,
      'currency': 'YER',
      'status': 'published',
    });
    await tester.pumpWidget(UncontrolledProviderScope(
      container: scope,
      child: MaterialApp(
        home: Scaffold(body: ListingPriceReductionSheet(listing: property)),
      ),
    ));
    final field = find.byKey(const ValueKey('listing-new-price'));
    await tester.enterText(field, '900');
    await tester.pump();
    expect(find.text('تسعمائة ريال يمني'), findsOneWidget);
    await tester.pump(const Duration(milliseconds: 400));
    await tester.pumpAndSettle();
    expect(find.text('95,000,000 ريال'), findsOneWidget);
    expect(find.text('900 ريال'), findsOneWidget);
    expect(find.text('1.80 ريال'), findsOneWidget);
    await tester.enterText(field, '');
    await tester.pump();
    expect(find.byKey(const ValueKey('listing-new-price-in-words')), findsNothing);
  });

  testWidgets('old price paints a separate stroke over its number', (tester) async {
    await tester.pumpWidget(const MaterialApp(
      home: Scaffold(body: AppPropertyPrice(price: '95000', currency: 'YER', previousPrice: 100000)),
    ));
    final stroke = find.byKey(const ValueKey('listing-previous-price'));
    expect(tester.widget<CustomPaint>(stroke).foregroundPainter, isNotNull);
    final oldPrice = tester.widget<Text>(
        find.descendant(of: stroke, matching: find.text('١٠٠٬٠٠٠')));
    expect(oldPrice.style?.decoration, isNot(TextDecoration.lineThrough));
    expect(find.descendant(of: stroke, matching: find.text('ريال')), findsNothing);
  });

  testWidgets('dark verification renders every entered digit in white', (tester) async {
    final controller = TextEditingController();
    addTearDown(controller.dispose);
    await tester.pumpWidget(MaterialApp(
      theme: ThemeData.dark(),
      home: Scaffold(body: EbrokerOtpField(controller: controller)),
    ));
    await tester.enterText(find.byType(TextField), '123456');
    await tester.pump();
    for (final digit in '123456'.split('')) {
      final field = tester.widget<Text>(find.text(digit));
      expect(field.style?.color, Colors.white);
    }
  });

  testWidgets('slightly smaller action uses a readable label and a 48 dp touch target',
      (tester) async {
    await tester.pumpWidget(MaterialApp(
      home: Scaffold(body: Center(child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          AppButton(key: const ValueKey('standard'), label: 'عرض النتيجة', onPressed: () {}),
          AppButton(key: const ValueKey('compact'), label: 'عرض النتيجة', compact: true, onPressed: () {}),
        ],
      ))),
    ));
    Size button(String key) => tester.getSize(find.descendant(
      of: find.byKey(ValueKey(key)),
      matching: find.byType(MaterialButton),
    ));
    expect(button('compact').height, moreOrLessEquals(48));
    expect(button('compact').height, lessThan(button('standard').height));
    expect(button('compact').width, lessThan(button('standard').width));
  });
}
