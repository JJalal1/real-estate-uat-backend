import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../data/general_manager_repository.dart';
import 'general_manager_accounts_screen.dart';
import 'general_manager_finance_screens.dart';
import 'general_manager_operations_screen.dart';

final _administrativeActivity = FutureProvider.autoDispose(
  (ref) => ref.watch(generalManagerRepositoryProvider).activity(),
);

class GeneralManagerAdministrationFinancialHubScreen extends ConsumerWidget {
  const GeneralManagerAdministrationFinancialHubScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) => Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(
          appBar: AppAppBar(title: 'الإدارة', actions: [
            IconButton(
              tooltip: 'تحديث النشاط',
              icon: const Icon(Icons.refresh),
              onPressed: () => ref.invalidate(_administrativeActivity),
            ),
          ]),
          body: ListView(padding: const EdgeInsets.all(16), children: [
            _entry(
                context,
                'فرق المحافظات',
                'إنشاء الفرق وتعيين المدير والأعضاء',
                Icons.groups_outlined,
                const GeneralManagerOperationsScreen(
                    GeneralManagerSection.teams),
                onReturn: () => ref.invalidate(_administrativeActivity)),
            _entry(
                context,
                'الحسابات والأدوار',
                'تعديل الأدوار وحالة الحساب',
                Icons.admin_panel_settings_outlined,
                const GeneralManagerAccountsScreen(),
                onReturn: () => ref.invalidate(_administrativeActivity)),
            _entry(
                context,
                'إدارة طرق الدفع',
                'التفعيل والمستفيد والحساب والحدود',
                Icons.account_balance_wallet_outlined,
                const GeneralManagerPaymentMethodsScreen(),
                onReturn: () => ref.invalidate(_administrativeActivity)),
            const SizedBox(height: 14),
            const AppSectionHeader(title: 'النشاط الإداري'),
            ref.watch(_administrativeActivity).when(
              loading: () => const LinearProgressIndicator(),
              error: (error, _) => ListTile(
                title: Text(friendlyApiError(error)),
                trailing: IconButton(
                  tooltip: 'إعادة المحاولة',
                  icon: const Icon(Icons.refresh),
                  onPressed: () => ref.invalidate(_administrativeActivity),
                ),
              ),
              data: (rows) => rows.isEmpty
                  ? const ListTile(title: Text('لا يوجد نشاط إداري مسجل.'))
                  : Card(
                      child: Column(children: [
                        for (final row in rows)
                          ListTile(
                            key: ValueKey(row['id']),
                            leading: const Icon(Icons.history_outlined),
                            title: Text(_activityTitle(row)),
                            subtitle: Text([
                              if (row['actor'] != null) row['actor'],
                              if (row['day_in_yemen'] != null) row['day_in_yemen'],
                            ].join(' · ')),
                            onTap: () => context.push<void>('/admin/audit-log'),
                          ),
                      ]),
                    ),
            ),
          ]),
        ),
      );

  Widget _entry(BuildContext context, String title, String subtitle,
          IconData icon, Widget page, {required VoidCallback onReturn}) =>
      Card(
          child: ListTile(
        leading: Icon(icon),
        title: Text(title),
        subtitle: Text(subtitle),
        trailing: const Icon(Icons.chevron_left),
        onTap: () async {
          await Navigator.of(context).push<void>(MaterialPageRoute(builder: (_) => page));
          if (context.mounted) onReturn();
        },
      ));

  String _activityTitle(Map<String, dynamic> row) => switch (row['action']) {
    'support_team.saved' => 'حفظ فريق محافظة',
    'support_team.delegation_updated' when row['manager_appointed'] == true =>
      'تعيين مدير فريق',
    'support_team.delegation_updated' => 'تحديث عضوية أو صلاحيات فريق',
    'access.roles_changed' => 'تعديل أدوار الحساب',
    'access.permission_overrides_changed' => 'تعديل صلاحيات الحساب',
    'finance.payment_method_updated' => 'تعديل طريقة دفع',
    'finance.payment_reviewed' => 'اعتماد دفعة',
    _ => 'تحديث إداري',
  };
}
