import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/access_control_repository.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../data/manager_administration_repository.dart';
import 'manager_administration_widgets.dart';

const _actions = {
  'access.roles_changed': 'تعديل دور حساب',
  'access.permission_overrides_changed': 'تعديل صلاحيات حساب',
  'account.status_changed': 'تحديث حالة حساب',
  'account.verification_approved': 'اعتماد التحقق من الحساب',
  'account.verification_more_info_requested': 'طلب استكمال بيانات التحقق',
  'account.verification_rejected': 'رفض التحقق من الحساب',
  'broker.account_verification_approved': 'اعتماد تحقق الدلال',
  'broker.account_verification_rejected': 'رفض تحقق الدلال',
  'support.report_group_decision': 'اتخاذ قرار على بلاغ',
  'support.publication_restored': 'إعادة تفعيل النشر',
  'admin.account_restriction_applied': 'تقييد حساب',
  'admin.account_restriction_lifted': 'رفع قيد عن حساب',
};

String managerAuditTitle(ManagerAuditEvent row) {
  final snapshot = row.after;
  if (row.action == 'admin.account_restriction_applied' && snapshot is Map) {
    final kind = snapshot['kind'];
    final label = administrationRestrictionLabels[kind];
    if (label != null) return label;
  }
  return _actions[row.action] ?? 'إجراء إداري';
}

IconData managerAuditIcon(String action) => switch (action) {
      'access.roles_changed' ||
      'access.permission_overrides_changed' =>
        Icons.admin_panel_settings_outlined,
      'admin.account_restriction_applied' ||
      'account.status_changed' =>
        Icons.lock_outline,
      'admin.account_restriction_lifted' ||
      'support.publication_restored' =>
        Icons.lock_open_outlined,
      _ => Icons.history,
    };

String managerAuditTime(
  BuildContext context,
  ManagerAuditEvent row, {
  bool includeDay = false,
}) {
  final time = administrationAdenTime(row.createdAt);
  if (time == null) return '';
  final localTime = arabicDigits(MaterialLocalizations.of(context)
      .formatTimeOfDay(TimeOfDay.fromDateTime(time)));
  return includeDay
      ? '${administrationRelativeDate(context, time)}، $localTime'
      : localTime;
}

final _audit = FutureProvider.autoDispose
    .family<AdministrationPage<ManagerAuditEvent>, (String, String, int?, int)>(
  (ref, filter) => ref.watch(managerAdministrationRepositoryProvider).audit(
        period: filter.$1 == 'all' ? null : filter.$1,
        action: filter.$2.isEmpty ? null : filter.$2,
        targetUserId: filter.$3,
        page: filter.$4,
      ),
);

class ManagerAuditScreen extends StatelessWidget {
  const ManagerAuditScreen({this.initialAction, this.userId, super.key});

  final String? initialAction;
  final int? userId;

  @override
  Widget build(BuildContext context) => ActorBoundPage(
        title: 'سجل النشاط الإداري',
        builder: (_) => _AuditBody(
          action: _actions.containsKey(initialAction) ? initialAction! : '',
          period: initialAction != null || userId != null ? 'all' : '7d',
          userId: userId,
        ),
      );
}

class _AuditBody extends ConsumerStatefulWidget {
  const _AuditBody({required this.action, required this.period, this.userId});

  final String action;
  final String period;
  final int? userId;

  @override
  ConsumerState<_AuditBody> createState() => _AuditBodyState();
}

class _AuditBodyState extends ConsumerState<_AuditBody> {
  late var _action = widget.action;
  late var _period = widget.period;
  var _page = 1;

  @override
  Widget build(BuildContext context) {
    final filter = (_period, _action, widget.userId, _page);
    final result = ref.watch(_audit(filter));
    return AppDirectionality(

      child: Scaffold(
        backgroundColor: administrationBackground(context),
        appBar: AppAppBar(
          title: 'سجل النشاط الإداري',
          centerTitle: true,
          leading: administrationBackButton(context),
        ),
        body: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 14, 16, 8),
              child: Row(
                children: [
                  Expanded(
                      child: AdministrationFilter(
                    icon: Icons.filter_alt_outlined,
                    showArrow: false,
                    value: _action,
                    options: const {'': 'كل الإجراءات', ..._actions},
                    onChanged: (value) => setState(() {
                      _action = value;
                      _page = 1;
                    }),
                  )),
                  const SizedBox(width: 10),
                  Expanded(
                      child: AdministrationFilter(
                    icon: Icons.calendar_today_outlined,
                    showArrow: false,
                    value: _period,
                    options: const {
                      ...administrationPeriods,
                      'all': 'كل الفترات'
                    },
                    onChanged: (value) => setState(() {
                      _period = value;
                      _page = 1;
                    }),
                  )),
                ],
              ),
            ),
            Expanded(
                child: result.when(
              loading: () => const Center(child: CircularProgressIndicator()),
              error: (error, _) => AppErrorState(
                message: friendlyApiError(error),
                onRetry: () => ref.invalidate(_audit(filter)),
              ),
              data: (data) {
                if (data.items.isEmpty && _page == 1) {
                  return const AppEmptyState(
                    title: 'لا توجد إجراءات مطابقة',
                    message: 'يمكنك تغيير نوع الإجراء أو الفترة.',
                    icon: Icons.history,
                  );
                }
                final dates = <String?, List<ManagerAuditEvent>>{};
                for (final row in data.items) {
                  (dates[row.day] ??= []).add(row);
                }
                return ListView(
                  padding: const EdgeInsets.fromLTRB(16, 6, 16, 24),
                  children: [
                    for (final group in dates.entries) ...[
                      if (DateTime.tryParse(group.key ?? '') case final date?)
                        Padding(
                          padding: const EdgeInsets.symmetric(vertical: 10),
                          child: AppSectionHeader(
                              title: administrationRelativeDate(context, date)),
                        ),
                      AdministrationCard(
                          child: Column(children: [
                        for (final (index, row) in group.value.indexed) ...[
                          if (index > 0)
                            const Divider(height: 1, indent: 14, endIndent: 14),
                          _AuditRow(row),
                        ],
                      ])),
                    ],
                    AdministrationPagination(
                      page: _page,
                      hasNext: data.hasNext,
                      onChanged: (page) => setState(() => _page = page),
                    ),
                  ],
                );
              },
            )),
          ],
        ),
      ),
    );
  }
}

final _permissionNames = FutureProvider.autoDispose((ref) async {
  final catalog = await ref.watch(accessControlRepositoryProvider).catalog();
  return {
    for (final permission in catalog.permissions)
      permission.key: permission.nameAr
  };
});

class _AuditRow extends ConsumerWidget {
  const _AuditRow(this.row);

  final ManagerAuditEvent row;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final facts = [
      if (row.target != null) row.target!,
      if (row.actor != null) 'بواسطة ${row.actor}',
    ].join(' · ');
    final title = Text(managerAuditTitle(row),
        style: Theme.of(context).textTheme.titleSmall);
    final subtitle = facts.isNotEmpty
        ? Text(facts,
            style: Theme.of(context).textTheme.bodySmall?.copyWith(
                  color: Theme.of(context).colorScheme.onSurfaceVariant,
                ))
        : null;
    final icon = Icon(managerAuditIcon(row.action),
        color: Theme.of(context).colorScheme.primary);
    final permissionNames = row.action == 'access.permission_overrides_changed'
        ? ref.watch(_permissionNames).valueOrNull ?? const <String, String>{}
        : const <String, String>{};
    final before = _stateText(context, row.before, permissionNames);
    final after = _stateText(context, row.after, permissionNames);
    final time = managerAuditTime(context, row);
    final trailing = time.isEmpty
        ? null
        : Text(time, style: Theme.of(context).textTheme.bodySmall);
    if (before == null && after == null) {
      return ListTile(
          leading: icon, title: title, subtitle: subtitle, trailing: trailing);
    }
    return ExpansionTile(
      leading: icon,
      title: title,
      subtitle: subtitle,
      shape: const Border(),
      collapsedShape: const Border(),
      trailing: Row(mainAxisSize: MainAxisSize.min, children: [
        if (trailing != null) trailing,
        const SizedBox(width: 2),
        const Icon(Icons.expand_more, size: 19),
      ]),
      children: [
        Container(
          margin: const EdgeInsets.fromLTRB(13, 0, 13, 12),
          decoration: BoxDecoration(
            color: administrationAccentSurface(context),
            borderRadius: BorderRadius.circular(10),
          ),
          child: IntrinsicHeight(
              child: Row(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (before != null)
                Expanded(child: _detail(context, 'قبل', before)),
              if (before != null && after != null)
                VerticalDivider(
                    width: 1,
                    indent: 10,
                    endIndent: 10,
                    color: Theme.of(context)
                        .colorScheme
                        .primary
                        .withValues(alpha: .3)),
              if (after != null)
                Expanded(child: _detail(context, 'بعد', after)),
            ],
          )),
        ),
      ],
    );
  }

  Widget _detail(BuildContext context, String title, String value) => Padding(
        padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 8),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(title, style: Theme.of(context).textTheme.bodySmall),
            const SizedBox(height: 3),
            Text(value),
          ],
        ),
      );

  String? _stateText(
    BuildContext context,
    Object? value,
    Map<String, String> permissionNames,
  ) {
    if (value is String) return administrationAuditStatus(value);
    if (value is List) {
      if (row.action == 'access.roles_changed') {
        final roles = value
            .whereType<String>()
            .where((role) => role != 'registered_user' && role != 'broker')
            .map(administrationRoleLabel)
            .whereType<String>();
        return roles.isEmpty ? 'بدون دور إداري' : roles.join(' · ');
      }
      if (row.action == 'access.permission_overrides_changed') {
        if (value.isEmpty) return 'حسب الدور';
        final details = <String>[];
        var unknownPermissions = 0;
        for (final override in value.whereType<Map>()) {
          final name = permissionNames[override['key']];
          if (name == null) {
            unknownPermissions++;
            continue;
          }
          final effect = switch (override['effect']) {
            'allow' => 'سماح مباشر',
            'deny' => 'منع مباشر',
            _ => null,
          };
          details.add(effect == null ? name : '$name · $effect');
        }
        if (unknownPermissions > 0) {
          final count = MaterialLocalizations.of(context)
              .formatDecimal(unknownPermissions);
          details.add('$count صلاحيات مباشرة');
        }
        return details.isEmpty ? null : details.join('\n');
      }
    }
    if (value is! Map) return null;
    final status = value['account_status'] ?? value['status'];
    final kind = value['kind'];
    final reason = value['reason'];
    final restrictionStatus = switch (value['restriction_status']) {
      'active' => 'قيد قائم',
      'lifted' => 'قيد مرفوع',
      'none' => 'بدون قيد',
      _ => null,
    };
    final expiry = administrationAdenTime(
        DateTime.tryParse('${value['expires_at'] ?? ''}'));
    final details = <String>[
      if (status is String && administrationAuditStatus(status) != null)
        administrationAuditStatus(status)!,
      if (kind is String && administrationRestrictionLabels[kind] != null)
        administrationRestrictionLabels[kind]!,
      if (restrictionStatus != null) restrictionStatus,
      if (expiry != null) 'ينتهي في ${administrationDate(context, expiry)}',
      if (reason is String && reason.trim().isNotEmpty) reason,
    ];
    return details.isEmpty ? null : details.join(' · ');
  }
}
