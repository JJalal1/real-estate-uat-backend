import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/auth_controller.dart';
import '../data/support_repository.dart';
import '../domain/support_models.dart';
import 'support_staff_messages.dart';
import 'support_tasks_screen.dart';

final _supportSummaryProvider = FutureProvider.autoDispose.family<SupportAdminSummary, int>(
  (ref, actor) => ref.watch(supportRepositoryProvider).adminSummary(),
);

class SupportWorkspaceScreen extends ConsumerWidget {
  const SupportWorkspaceScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final user = ref.watch(authControllerProvider).asData?.value;
    if (user == null) return const Scaffold(body: Center(child: AppText('سجّل الدخول للمتابعة.')));
    final provider = _supportSummaryProvider(user.id);
    final state = ref.watch(provider);
    return AppDirectionality(

      child: Scaffold(
        appBar: AppBar(
          title: const AppText('مركز الدعم'),
          actions: [
            IconButton(
                tooltip: 'تحديث لوحة الدعم',
                onPressed: state.isLoading ? null : () => ref.invalidate(provider),
                icon: const EbrokerIcon(Icons.refresh))
          ],
        ),
        body: Column(children: [
          if (state.hasValue && (state.isRefreshing || (state.hasError && isTransientApiFailure(state.error!))))
            AppRefreshStatus(loading: state.isLoading, error: state.hasError ? friendlyApiError(state.error!) : null,
              onRetry: () => ref.invalidate(provider)),
          Expanded(child: state.when(skipError: state.hasValue && state.hasError && isTransientApiFailure(state.error!),
          skipLoadingOnReload: false,
          loading: () => const AppLoadingState(label: 'جارٍ تحميل لوحة الدعم…'),
          error: (error, _) => AppErrorState(message: friendlyApiError(error), onRetry: () => ref.invalidate(provider)),
          data: (summary) => RefreshIndicator(
            onRefresh: () async {
              ref.invalidate(provider);
              try { await ref.read(provider.future); } catch (_) { /* The state displays the failure and retry. */ }
            },
            child: ListView(
              physics: const AlwaysScrollableScrollPhysics(),
              padding: const EdgeInsets.fromLTRB(14, 12, 14, 28),
              children: [
                _SupportMetrics(summary: summary),
                if (summary.slaWarning > 0 ||
                    summary.overdueUnescalated > 0) ...[
                  const SizedBox(height: 10),
                  Card(
                    color: Theme.of(context).colorScheme.errorContainer,
                    child: ListTile(
                      leading: const EbrokerIcon(Icons.timer_outlined),
                      title: const AppText('تنبيه مدة الاستجابة',
                          style: TextStyle(fontWeight: FontWeight.w600)),
                      subtitle: Text(
                          'اقتربت ${summary.slaWarning} حالة من تجاوز SLA، ومتأخرة ${summary.overdueUnescalated} حالة.'),
                    ),
                  ),
                ],
                const SizedBox(height: 16),
                AppText('العمل',
                    style: Theme.of(context)
                        .textTheme
                        .titleLarge
                        ?.copyWith(fontWeight: FontWeight.w600)),
                const SizedBox(height: 8),
                Card(
                  clipBehavior: Clip.antiAlias,
                  child: Column(children: [
                    ListTile(
                      leading: const EbrokerIcon(Icons.assignment_outlined),
                      title: const AppText('المهام'),
                      onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(
                        builder: (_) => const SupportTasksScreen(initialScope: 'all'),
                      )),
                    ),
                    ListTile(
                      leading: const EbrokerIcon(Icons.forum_outlined),
                      title: const AppText('الرسائل'),
                      onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(
                        builder: (_) => const SupportMessagesScreen(),
                      )),
                    ),
                    if (user.hasPermission('users.view') == true ||
                        user.isPlatformOwner == true)
                      _row(
                          context,
                          Icons.person_search_outlined,
                          'المستخدمون',
                          'البحث بالاسم أو الهاتف أو البريد ومشاهدة سياق الدعم.',
                          '/support/users'),
                    if (user.hasPermission('content.moderate'))
                      _row(context, Icons.policy_outlined, 'الرقابة على المحتوى',
                        'المراجعة البشرية وسياسات النصوص حسب الصلاحية.', '/admin/content-moderation'),
                    if (user.hasPermission('support.view_worklog') == true ||
                        user.isPlatformOwner == true)
                      _row(
                          context,
                          Icons.history_outlined,
                          'سجل العمل والمتابعة',
                          'الإجراءات والحالات المحوّلة والمغلقة ووقت كل إجراء.',
                          '/support/worklog'),
                    if (user.hasPermission('accounts.verify_profiles') == true ||
                        user.isPlatformOwner == true)
                      _row(
                          context,
                          Icons.verified_user_outlined,
                          'توثيق أنواع الحسابات',
                          'مراجعة المالك والدلال ومكتب العقارات ومستندات كل نوع.',
                          '/admin/account-verifications',
                          last: true),
                  ]),
                ),
                if (summary.team.isNotEmpty) ...[
                  const SizedBox(height: 16),
                  AppText('متابعة مركز الدعم',
                      style: Theme.of(context)
                          .textTheme
                          .titleLarge
                          ?.copyWith(fontWeight: FontWeight.w600)),
                  const SizedBox(height: 8),
                  ...summary.team.map((member) => Card(
                          child: ListTile(
                        leading: const CircleAvatar(
                            child: EbrokerIcon(Icons.support_agent)),
                        title: Text(member.name,
                            style:
                                const TextStyle(fontWeight: FontWeight.w700)),
                        subtitle: Text(
                            'حالات نشطة مسندة: ${member.assignedActive} • إجراءات آخر 7 أيام: ${member.actions7d}'),
                      ))),
                ],
              ],
            ),
          ),
        )),
        ]),
      ),
    );
  }

  Widget _row(BuildContext context, IconData icon, String title,
      String subtitle, String route,
      {bool last = false}) {
    return Column(children: [
      ListTile(
          leading: EbrokerIcon(icon),
          title:
              Text(title, style: const TextStyle(fontWeight: FontWeight.w700)),
          subtitle: Text(subtitle),
          trailing: const EbrokerIcon(Icons.chevron_left),
          onTap: () => context.push(route)),
      if (!last) const Divider(height: 1),
    ]);
  }
}

class _SupportMetrics extends StatelessWidget {
  const _SupportMetrics({required this.summary});
  final SupportAdminSummary summary;
  @override
  Widget build(BuildContext context) {
    final rows = [
      ('محادثات دعم جديدة', summary.newTickets, Icons.mark_email_unread_outlined),
      ('مسندة لي', summary.assignedToMe, Icons.assignment_ind_outlined),
      ('مفتوحة', summary.open, Icons.inbox_outlined),
      ('متأخرة', summary.overdueUnescalated, Icons.schedule_outlined),
      ('بلاغات جديدة', summary.newReports, Icons.report_problem_outlined),
      ('قيد المعالجة', summary.inProgress, Icons.autorenew),
    ];
    return LayoutBuilder(builder: (context, constraints) {
      final columns = MediaQuery.textScalerOf(context).scale(14) > 20 ? 1 : 2;
      final width = (constraints.maxWidth - (columns - 1) * 8) / columns;
      return Wrap(spacing: 8, runSpacing: 8, children: [
        for (var i = 0; i < rows.length; i++) SizedBox(width: width, child: Card(
          child: Padding(
              padding: const EdgeInsets.all(12),
              child: Row(children: [
                EbrokerIcon(rows[i].$3),
                const SizedBox(width: 10),
                Expanded(
                    child: Column(
                        mainAxisAlignment: MainAxisAlignment.center,
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                      Text('${rows[i].$2}',
                          style: const TextStyle(
                              fontSize: 22, fontWeight: FontWeight.w600)),
                      Text(rows[i].$1)
                    ])),
              ])))),
      ]);
    });
  }
}
