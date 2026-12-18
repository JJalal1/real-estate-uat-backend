import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/presentation/actor_scoped_page.dart';
import 'package:real_estate_mobile/features/admin/presentation/general_manager_finance_screens.dart';
import 'package:real_estate_mobile/features/financial/data/financial_repository.dart';

import 'support/owner_ux_fixtures.dart' show UxAuth, uxUser;

class _FollowUpRepository extends Fake implements FinancialRepository {
  final assignment = Completer<Map<String, dynamic>>();
  final requests = <(int, int)>[];

  static const due = <String, dynamic>{
    'id': 42,
    'reference': 'DUE-42',
    'debtor_name': 'المعلن',
    'amount_total': 900000,
    'amount_paid': 200000,
    'remaining_amount': 700000,
    'currency': 'YER_NEW',
    'status': 'open',
    'awaiting_review': true,
  };

  @override
  Future<Map<String, dynamic>> adminReceivableFollowUp(
          int receivableId) async =>
      {
        ...due,
        'can_assign': true,
        'can_message': false,
        'candidates': [
          {'id': 3, 'name': 'مسؤول المتابعة التجريبي'},
        ],
      };

  @override
  Future<Map<String, dynamic>> assignReceivableFollowUp(
    int receivableId,
    int employeeId,
  ) {
    requests.add((receivableId, employeeId));
    return assignment.future;
  }
}

void main() {
  testWidgets(
      'assignment switches the receivable action to contextual messaging',
      (tester) async {
    final repository = _FollowUpRepository();
    final executive = uxUser(id: 123, roles: ['super_admin']);
    await tester.pumpWidget(ProviderScope(
      overrides: [
        authControllerProvider.overrideWith(() => UxAuth(executive)),
        financialRepositoryProvider.overrideWithValue(repository),
      ],
      child: MaterialApp(
        home: ActorScopedPage(
          title: 'متابعة المستحق',
          builder: (_) =>
              const GeneralManagerFinanceWorkspaceScreen(receivableId: 42),
        ),
      ),
    ));
    await tester.pumpAndSettle();

    expect(find.text('المبلغ المتبقي'), findsOneWidget);
    expect(find.text('دفعة بانتظار الاعتماد'), findsOneWidget);
    await tester.tap(find.text('إسناد لموظف'));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 350));
    await tester.tap(find.text('مسؤول المتابعة التجريبي'));
    await tester.pump(const Duration(milliseconds: 500));

    expect(repository.requests, [(42, 3)]);
    await tester.tap(find.text('إسناد لموظف'));
    await tester.pump();
    expect(repository.requests, [(42, 3)]);

    repository.assignment.complete({
      ..._FollowUpRepository.due,
      'task_id': 66,
      'assignee_name': 'مسؤول المتابعة التجريبي',
      'can_assign': false,
      'can_message': true,
    });
    await tester.pumpAndSettle();

    expect(find.text('إسناد لموظف'), findsNothing);
    expect(find.text('مراسلة المسؤول'), findsOneWidget);
    expect(find.text('#66'), findsOneWidget);
  });
}
