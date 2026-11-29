import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

Finder saiMenu(bool fixed) => find.byKey(ValueKey(fixed ? 'listing-sai-amount' : 'listing-sai-rate'));

List<double?> saiMenuValues(WidgetTester tester, bool fixed) {
  final dropdown = find.descendant(of: saiMenu(fixed), matching: find.byType(DropdownButton<double>));
  return tester.widget<DropdownButton<double>>(dropdown).items!.map((item) => item.value).toList();
}

Future<void> chooseSai(WidgetTester tester, bool fixed, String label) async {
  final menu = saiMenu(fixed);
  await tester.ensureVisible(menu);
  await tester.tap(menu);
  await tester.pumpAndSettle();
  final item = find.text(label).last;
  await tester.ensureVisible(item);
  await tester.tap(item);
  await tester.pumpAndSettle();
}
