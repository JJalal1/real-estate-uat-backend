import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/presentation/account_screen.dart';
import 'package:real_estate_mobile/features/admin/data/general_manager_repository.dart';
import 'package:real_estate_mobile/features/admin/domain/general_manager_insights.dart';
import 'package:real_estate_mobile/features/admin/presentation/general_manager_operations_screen.dart';

import 'support/owner_ux_fixtures.dart' show UxAuth, uxUser;

class _ExecutiveResults extends Fake implements GeneralManagerRepository {
  final periods = <String>[];

  @override
  Future<GeneralManagerOperations> operations(String period,
      {int? governorateId}) async {
    periods.add(period);
    return const GeneralManagerOperations(
      {'received': 5, 'completed': 2, 'published': 1},
      {},
      0,
      0,
      financeFollowUp: {
        'confirmed_amounts': {'YER': 54000},
        'outstanding_amounts': {'YER': 18900},
        'unassigned_receivables_count': 1,
        'unassigned_receivables': [
          {'id': 42, 'property_title': 'شقة في بيت بوس', 'status': 'under_review',
            'remaining_amount': 18900, 'currency': 'YER'},
        ],
      },
    );
  }

  @override
  Future<List<Map<String, dynamic>>> activity() async => [];
}

void main() {
  testWidgets(
      'executive home shows decisions, live dues and period-scoped confirmed amounts',
      (tester) async {
    final results = _ExecutiveResults();
    await tester.pumpWidget(ProviderScope(
        overrides: [
          generalManagerRepositoryProvider.overrideWithValue(results),
          authControllerProvider.overrideWith(() => UxAuth(uxUser(roles: ['super_admin']))),
        ],
        child: const MaterialApp(
            home: GeneralManagerOperationsScreen(GeneralManagerSection.home))));
    await tester.pumpAndSettle();

    expect(find.text('يحتاج قرارك'), findsOneWidget);
    expect(find.text('حالات محالة من الدعم'), findsOneWidget);
    expect(find.text('مستحقات تنتظر الإسناد'), findsOneWidget);
    expect(find.text('مهام متأخرة'), findsNothing);
    expect(find.text('الصفقات المكتملة'), findsOneWidget);
    expect(find.text('٥٤٬٠٠٠'), findsOneWidget);
    expect(find.text('المستحق القائم الآن'), findsOneWidget);
    expect(find.byTooltip('الرسائل'), findsOneWidget);

    await tester.tap(find.text('اليوم'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('٧ أيام'));
    await tester.pumpAndSettle();
    expect(results.periods, ['day', '7d']);
    expect(find.text('ملخص العمل'), findsOneWidget);
    await tester.tap(find.text('مستحقات تنتظر الإسناد'));
    await tester.pumpAndSettle();
    expect(find.text('شقة في بيت بوس'), findsOneWidget);
    expect(find.text('إسناد لموظف'), findsOneWidget);
  });

  testWidgets(
      'staff account exposes work notifications and hides consumer actions',
      (tester) async {
    await tester.pumpWidget(ProviderScope(overrides: [
      authControllerProvider
          .overrideWith(() => UxAuth(uxUser(roles: ['support_agent']))),
    ], child: const MaterialApp(home: AccountScreen())));
    await tester.pumpAndSettle();

    expect(find.text('إشعارات العمل'), findsOneWidget);
    expect(find.text('البحث الذكي'), findsNothing);
    expect(find.text('شوهد مؤخرًا'), findsNothing);
    expect(find.text('مدفوعاتي'), findsNothing);
    expect(find.text('تفضيلات الإشعارات'), findsNothing);
  });
}
