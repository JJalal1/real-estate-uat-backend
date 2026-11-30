import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/financial/data/financial_repository.dart';
import 'package:real_estate_mobile/features/support/data/support_workspace_repository.dart';
import 'package:real_estate_mobile/features/support/presentation/support_receivables_screen.dart';

import 'support/owner_ux_fixtures.dart' show UxAuth, uxUser;

class _SupportReceivables extends Fake implements SupportWorkspaceRepository {
  final reminders = <(int, String, String)>[];

  @override
  Future<List<Map<String, dynamic>>> receivables() async => [
        {
          'id': 19,
          'property_title': 'فيلا في بيت بوس',
          'debtor_name': 'ماجد علي',
          'debtor_role': 'renter',
          'remaining_amount': 14000,
          'currency': 'YER',
          'awaiting_review': true,
          'pending_payment_task_id': 9,
        },
        {
          'id': 21,
          'property_title': 'شقة في صنعاء',
          'debtor_name': 'عمر محمد',
          'debtor_role': 'buyer',
          'remaining_amount': 3500,
          'currency': 'YER',
          'awaiting_review': false,
        },
        {
          'id': 22,
          'property_title': 'بيت في عدن',
          'debtor_role': 'broker',
          'awaiting_review': true,
        },
      ];

  @override
  Future<void> remindReceivable(int id, String body, String clientKey) async {
    reminders.add((id, body, clientKey));
    if (reminders.length == 1) throw StateError('test retry');
  }
}

class _Finance extends Fake implements FinancialRepository {
  @override
  Future<Map<String, dynamic>> adminReceivableFollowUp(
          int receivableId) async =>
      {
        'id': receivableId,
        'property_title': 'شقة في بيت بوس',
        'debtor_name': 'إبراهيم ناصر',
        'debtor_role': 'broker',
        'remaining_amount': 1400,
        'currency': 'YER',
        'can_remind': true,
        'can_contact_debtor': true,
        'support_case_id': 12,
      };
}

void main() {
  testWidgets(
      'user dues are visible with payment review filtering and task action',
      (tester) async {
    await tester.pumpWidget(ProviderScope(
      overrides: [
        supportWorkspaceRepositoryProvider
            .overrideWithValue(_SupportReceivables()),
      ],
      child: const MaterialApp(home: SupportReceivablesScreen()),
    ));
    await tester.pumpAndSettle();

    expect(find.text('فيلا في بيت بوس'), findsOneWidget);
    expect(find.text('شقة في صنعاء'), findsOneWidget);
    expect(find.text('بيت في عدن'), findsNothing);
    expect(find.text('مراجعة الإيصال'), findsOneWidget);
    await tester.tap(find.text('قيد المراجعة'));
    await tester.pumpAndSettle();
    expect(find.text('فيلا في بيت بوس'), findsOneWidget);
    expect(find.text('شقة في صنعاء'), findsNothing);
  });

  testWidgets('reminders can use the ready message and retry the same request',
      (tester) async {
    final support = _SupportReceivables();
    await tester.pumpWidget(ProviderScope(
      overrides: [
        supportWorkspaceRepositoryProvider.overrideWithValue(support),
        financialRepositoryProvider.overrideWithValue(_Finance()),
        authControllerProvider
            .overrideWith(() => UxAuth(uxUser(roles: ['support_agent']))),
      ],
      child:
          MaterialApp(home: Scaffold(body: Consumer(builder: (context, ref, _) {
        ref.watch(authControllerProvider);
        return TextButton(
          onPressed: () => openSupportReceivable(context, ref, 32),
          child: const Text('فتح المستحق'),
        );
      }))),
    ));
    await tester.pumpAndSettle();

    await tester.tap(find.text('فتح المستحق'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('إرسال تذكير'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('استخدام نص جاهز'));
    await tester.pumpAndSettle();
    final send = find.text('إرسال التنبيه');
    await tester.ensureVisible(send);
    await tester.tap(send);
    await tester.pumpAndSettle();
    await tester.ensureVisible(send);
    await tester.tap(send);
    await tester.pumpAndSettle();

    expect(support.reminders, hasLength(2));
    expect(support.reminders.first.$1, 32);
    expect(support.reminders.first.$2, contains('إبراهيم ناصر'));
    expect(support.reminders.first, support.reminders.last);
    expect(find.text('متابعة مستحق'), findsOneWidget);
  });
}
