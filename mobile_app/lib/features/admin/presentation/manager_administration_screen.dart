import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../account/data/auth_controller.dart';
import '../../moderation/presentation/content_moderation_screen.dart';
import '../../regions/presentation/governorate_picker.dart';
import '../data/general_manager_repository.dart';
import '../data/manager_administration_repository.dart';
import '../domain/general_manager_insights.dart';
import 'general_manager_accounts_screen.dart';
import 'manager_administration_widgets.dart';
import 'manager_audit_screen.dart';
import 'manager_restrictions_screen.dart';

final _latestActivity = FutureProvider.autoDispose(
  (ref) => ref.watch(managerAdministrationRepositoryProvider).audit(perPage: 3),
);

final _conversationReport =
    FutureProvider.autoDispose.family<GeneralManagerOperations, (String, int?)>(
  (ref, filter) => ref.watch(generalManagerRepositoryProvider).operations(
        filter.$1,
        governorateId: filter.$2,
      ),
);

class ManagerAdministrationScreen extends StatelessWidget {
  const ManagerAdministrationScreen({super.key});

  @override
  Widget build(BuildContext context) => ActorScopedPage(
        title: 'الإدارة والتقارير',
        builder: (_) => const _AdministrationBody(),
      );
}

class _AdministrationBody extends ConsumerStatefulWidget {
  const _AdministrationBody();

  @override
  ConsumerState<_AdministrationBody> createState() =>
      _AdministrationBodyState();
}

class _AdministrationBodyState extends ConsumerState<_AdministrationBody> {
  var _period = '7d';
  int? _governorateId;

  Future<void> _open(Widget page) async {
    await Navigator.of(context).push<void>(
      MaterialPageRoute(builder: (_) => page),
    );
    if (mounted) ref.invalidate(_latestActivity);
  }

  @override
  Widget build(BuildContext context) {
    final activity = ref.watch(_latestActivity);
    final report = ref.watch(_conversationReport((_period, _governorateId)));
    final governorates = ref.watch(_conversationReport(('7d', null)));
    final colors = Theme.of(context).colorScheme;
    final type = Theme.of(context).textTheme;
    return AppDirectionality(

      child: Scaffold(
        backgroundColor: administrationBackground(context),
        appBar: const AppAppBar(title: 'الإدارة والتقارير'),
        body: RefreshIndicator(
          onRefresh: () async {
            ref.invalidate(_latestActivity);
            ref.invalidate(_conversationReport);
            await Future.wait([
              ref.read(_latestActivity.future),
              ref.read(_conversationReport((_period, _governorateId)).future),
            ]).then<void>((_) {}, onError: (Object _, StackTrace __) {});
          },
          child: ListView(
            physics: const AlwaysScrollableScrollPhysics(),
            padding: const EdgeInsets.fromLTRB(16, 18, 16, 28),
            children: [
              const AppSectionHeader(title: 'إدارة المنصة'),
              const SizedBox(height: 12),
              IntrinsicHeight(
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Expanded(
                        child: _entry(
                      title: 'الحسابات والأدوار',
                      detail: 'الأدوار والصلاحيات',
                      icon: Icons.admin_panel_settings_outlined,
                      onTap: () => _open(const GeneralManagerAccountsScreen()),
                    )),
                    const SizedBox(width: 10),
                    Expanded(
                        child: _entry(
                      title: 'الحسابات المقيّدة',
                      detail: 'الإيقاف والحظر',
                      icon: Icons.lock_outline,
                      onTap: () => _open(const ManagerRestrictionsScreen()),
                    )),
                  ],
                ),
              ),
              const SizedBox(height: 20),
              if (ref.watch(authControllerProvider).asData?.value?.hasPermission('content.moderate') == true) ...[
                _entry(title: 'الرقابة على المحتوى', detail: 'القاموس والسياسات والمراجعة البشرية',
                  icon: Icons.policy_outlined, onTap: () => _open(const ContentModerationScreen())),
                const SizedBox(height: 20),
              ],
              Row(
                children: [
                  const Expanded(
                      child: AppSectionHeader(title: 'آخر النشاط الإداري')),
                  TextButton(
                    onPressed: () => _open(const ManagerAuditScreen()),
                    child: const Row(mainAxisSize: MainAxisSize.min, children: [
                      AppText('عرض السجل'),
                      Icon(Icons.chevron_left,
                          size: 16, textDirection: TextDirection.ltr)
                    ]),
                  ),
                ],
              ),
              const SizedBox(height: 6),
              AdministrationCard(
                child: activity.when(
                  loading: () => const LinearProgressIndicator(),
                  error: (error, _) => ListTile(
                    title: Text(friendlyApiError(error)),
                    trailing: IconButton(
                      tooltip: 'إعادة المحاولة',
                      icon: const Icon(Icons.refresh),
                      onPressed: () => ref.invalidate(_latestActivity),
                    ),
                  ),
                  data: (data) => data.items.isEmpty
                      ? const ListTile(title: AppText('لا يوجد نشاط إداري مسجل.'))
                      : Column(children: [
                          for (final (index, row) in data.items.indexed) ...[
                            if (index > 0)
                              const Divider(
                                  height: 1, indent: 14, endIndent: 14),
                            ListTile(
                              dense: true,
                              minTileHeight: 54,
                              minVerticalPadding: 6,
                              contentPadding:
                                  const EdgeInsets.symmetric(horizontal: 14),
                              key: ValueKey(row.id),
                              leading: Icon(managerAuditIcon(row.action),
                                  color: colors.primary),
                              title: Text(managerAuditTitle(row),
                                  style: type.titleSmall),
                              subtitle: Text(
                                managerAuditTime(context, row,
                                    includeDay: true),
                                style: type.bodySmall
                                    ?.copyWith(color: colors.onSurfaceVariant),
                              ),
                              trailing: const Icon(Icons.chevron_left,
                                  textDirection: TextDirection.ltr),
                              onTap: () => _open(ManagerAuditScreen(
                                  initialAction: row.action)),
                            ),
                          ],
                        ]),
                ),
              ),
              const SizedBox(height: 22),
              const AppSectionHeader(title: 'التقارير'),
              const SizedBox(height: 11),
              Row(
                children: [
                  Expanded(
                    child: GovernorateField<int>(
                      value: _governorateId,
                      decoration: const InputDecoration(isDense: true),
                      options: {
                        null: 'كل المحافظات',
                        for (final row
                            in governorates.valueOrNull?.governorates ??
                                const <Map<String, dynamic>>[])
                          if (row['id'] is int)
                            row['id'] as int: row['name'].toString(),
                      },
                      onChanged: (value) => setState(() {
                        _governorateId = value;
                      }),
                    ),
                  ),
                  const SizedBox(width: 10),
                  Expanded(
                    child: AdministrationFilter(
                      value: _period,
                      options: administrationPeriods,
                      icon: Icons.calendar_today_outlined,
                      showArrow: false,
                      onChanged: (value) => setState(() => _period = value),
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 10),
              AdministrationCard(
                color: administrationAccentSurface(context),
                child: ListTile(
                  contentPadding:
                      const EdgeInsets.symmetric(horizontal: 15, vertical: 6),
                  leading: Icon(Icons.chat_bubble_outline,
                      color: colors.primary, size: 27),
                  title: AppText('محادثات الدلالين',
                      style: Theme.of(context).textTheme.titleMedium),
                  trailing: report.when(
                    loading: () => const SizedBox.square(
                      dimension: 19,
                      child: CircularProgressIndicator(strokeWidth: 2),
                    ),
                    error: (error, _) => IconButton(
                      tooltip: 'إعادة المحاولة',
                      icon: const Icon(Icons.refresh),
                      onPressed: () {
                        ref.invalidate(
                            _conversationReport((_period, _governorateId)));
                        ref.invalidate(_conversationReport(('7d', null)));
                      },
                    ),
                    data: (value) => Text(
                      arabicDigits(
                          MaterialLocalizations.of(context).formatDecimal(
                        (value.marketReport['conversations'] as num?)
                                ?.toInt() ??
                            0,
                      )),
                      style: Theme.of(context).textTheme.headlineSmall,
                    ),
                  ),
                  subtitle:
                      report.hasError ? const AppText('تعذّر تحميل العدد') : null,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _entry({
    required String title,
    required String detail,
    required IconData icon,
    required VoidCallback onTap,
  }) =>
      AdministrationCard(
        child: InkWell(
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 13),
            child: Column(
              mainAxisAlignment: MainAxisAlignment.center,
              children: [
                AdministrationIcon(icon, size: 49),
                const SizedBox(height: 10),
                Text(title,
                    textAlign: TextAlign.center,
                    style: Theme.of(context).textTheme.titleMedium),
                const SizedBox(height: 3),
                Text(detail,
                    textAlign: TextAlign.center,
                    style: Theme.of(context).textTheme.bodySmall),
              ],
            ),
          ),
        ),
      );
}
