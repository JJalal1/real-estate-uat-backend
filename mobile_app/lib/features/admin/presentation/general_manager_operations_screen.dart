import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../regions/presentation/governorate_picker.dart';
import '../../support/data/support_workspace_repository.dart';
import '../../support/domain/support_workspace_models.dart';
import '../../support/presentation/support_report_task_screen.dart';
import '../data/general_manager_repository.dart';
import '../domain/general_manager_insights.dart';
import 'general_manager_assistant_panel.dart';
import 'general_manager_finance_screens.dart';

enum GeneralManagerSection { home, reports, journey }

const _periods = {'day': 'اليوم', '7d': '٧ أيام', '30d': '٣٠ يومًا'};

final _operations = FutureProvider.autoDispose
    .family<GeneralManagerOperations, (String, int?)>((ref, filter) {
  return ref
      .watch(generalManagerRepositoryProvider)
      .operations(filter.$1, governorateId: filter.$2);
});

class GeneralManagerOperationsScreen extends ConsumerStatefulWidget {
  const GeneralManagerOperationsScreen(this.section, {super.key});
  final GeneralManagerSection section;

  @override
  ConsumerState<GeneralManagerOperationsScreen> createState() =>
      _GeneralManagerOperationsScreenState();
}

class _GeneralManagerOperationsScreenState
    extends ConsumerState<GeneralManagerOperationsScreen> {
  late String _period;
  int? _province;
  Map<int, String> _provinceNames = {};

  @override
  void initState() {
    super.initState();
    _period = widget.section == GeneralManagerSection.home ? 'day' : '7d';
  }

  @override
  Widget build(BuildContext context) {
    final filter = (_period, _province);
    final loaded = ref.watch(_operations(filter));
    final home = widget.section == GeneralManagerSection.home;
    final data = loaded.asData?.value;
    if (data != null && _province == null) {
      _provinceNames = {
        for (final province in data.governorates)
          if (province['id'] is num)
            (province['id'] as num).toInt(): province['name'].toString(),
      };
    }
    final title = switch (widget.section) {
      GeneralManagerSection.home => 'الرئيسية',
      GeneralManagerSection.reports => 'التقارير',
      GeneralManagerSection.journey => 'رحلة العقار',
    };

    return AppDirectionality(

      child: Scaffold(
        backgroundColor: home && Theme.of(context).brightness == Brightness.light
            ? const Color(0xFFF0F2F9)
            : null,
        appBar: AppAppBar(title: title, actions: [
          if (home)
            IconButton(
              tooltip: 'الرسائل',
              icon: Badge(
                alignment: Alignment.topRight,
                backgroundColor: Theme.of(context).colorScheme.primary,
                isLabelVisible: (data?.unreadMessages ?? 0) > 0,
                label: Text(arabicDigits('${data?.unreadMessages ?? 0}')),
                child: const Icon(Icons.chat_bubble_outline),
              ),
              onPressed: () async {
                await context.push<void>('/support/internal');
                if (mounted) ref.invalidate(_operations(filter));
              },
            )
          else
            IconButton(
                tooltip: 'تحديث',
                icon: const Icon(Icons.refresh),
                onPressed: () => ref.invalidate(_operations(filter))),
        ]),
        body: RefreshIndicator(
          onRefresh: () async {
            ref.invalidate(_operations(filter));
            try {
              await ref.read(_operations(filter).future);
            } catch (_) {}
          },
          child: ListView(
            physics: const AlwaysScrollableScrollPhysics(),
            padding: EdgeInsets.fromLTRB(16, home ? 22 : 16, 16, 20),
            children: [
              if (!home) ...[_filters(), const SizedBox(height: 14)],
              if (loaded.isLoading)
                const Padding(
                    padding: EdgeInsets.all(24),
                    child: Center(child: CircularProgressIndicator()))
              else if (loaded.hasError)
                _InlineFailure(
                    error: loaded.error!,
                    onRetry: () => ref.invalidate(_operations(filter)))
              else if (data != null) ...[
                if (home && data.assistantAvailable && TickerMode.of(context))
                  const GeneralManagerAssistantPanel(),
                ..._content(context, data),
              ]
              else
                _filters(),
            ],
          ),
        ),
      ),
    );
  }

  Widget _filters() => Wrap(spacing: 8, runSpacing: 8, children: [
        _ProvincePicker(
          names: _provinceNames,
          selected: _province,
          onSelected: (value) => setState(() => _province = value),
        ),
        _PeriodPicker(
          period: _period,
          onSelected: (value) => setState(() => _period = value),
        ),
      ]);

  List<Widget> _content(BuildContext context, GeneralManagerOperations data) {
    switch (widget.section) {
      case GeneralManagerSection.home:
        final theme = Theme.of(context);
        final scheme = theme.colorScheme;
        final light = theme.brightness == Brightness.light;
        final divider = Divider(color: scheme.outlineVariant, height: 1);
        final dealsCount = _reportCount(data.marketReport, 'sale') +
            _reportCount(data.marketReport, 'rent');
        return [
          _HomePanel(
            color: light ? const Color(0xFFEDF7F7) : scheme.surfaceContainer,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                ColoredBox(
                  color: light ? const Color(0xFFDEEFEF) : scheme.primaryContainer,
                  child: Padding(
                    padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 14),
                    child: AppText('يحتاج قرارك',
                        style: theme.textTheme.titleLarge?.copyWith(
                            fontSize: 22, fontWeight: FontWeight.w800)),
                  ),
                ),
                _DecisionRow(
                  title: 'حالات محالة من الدعم',
                  count: data.decisions,
                  icon: Icons.flag_outlined,
                  onTap: () async {
                    await Navigator.of(context).push<void>(MaterialPageRoute(
                      builder: (_) => _ExecutiveDecisionList(governorateId: _province),
                    ));
                    _refreshHome();
                  },
                ),
                Padding(padding: const EdgeInsets.symmetric(horizontal: 14), child: divider),
                _DecisionRow(
                  title: 'مستحقات تنتظر الإسناد',
                  count: data.unassignedReceivablesCount,
                  icon: Icons.assignment_ind_outlined,
                  onTap: () async {
                    await Navigator.of(context).push<void>(MaterialPageRoute(
                      builder: (_) => _UnassignedReceivables(
                        governorateId: _province,
                        period: _period,
                      ),
                    ));
                    _refreshHome();
                  },
                ),
              ],
            ),
          ),
          const SizedBox(height: 20),
          AppText('ملخص العمل',
              style: theme.textTheme.titleLarge?.copyWith(
                  fontSize: 22, fontWeight: FontWeight.w800)),
          const SizedBox(height: 8),
          _filters(),
          const SizedBox(height: 16),
          LayoutBuilder(builder: (context, constraints) {
            final width = constraints.maxWidth;
            final sideBySide =
                width >= 290 && MediaQuery.textScalerOf(context).scale(14) < 22;
            final cardWidth = sideBySide ? (width - 8) / 2 : width;
            return Wrap(spacing: 8, runSpacing: 8, children: [
              SizedBox(
                width: cardWidth,
                child: _HomeMetric(
                  icon: Icons.handshake_outlined,
                  title: 'الصفقات المكتملة',
                  values: [(arabicDigits('$dealsCount'), null)],
                ),
              ),
              SizedBox(
                width: cardWidth,
                child: _HomeMetric(
                  icon: Icons.toll_outlined,
                  title: 'المقبوض المؤكد',
                  values: [
                    if (data.confirmedAmounts.isEmpty) ('٠', null),
                    for (final amount in data.confirmedAmounts.entries)
                      if (amount.value != null)
                        (formatMoneyAmount(amount.value!), currencyLabel(amount.key)),
                  ],
                ),
              ),
            ]);
          }),
          const SizedBox(height: 10),
          _HomePanel(
            child: ListTile(
              contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
              leading: Icon(Icons.receipt_long_outlined, color: scheme.primary, size: 26),
              title: const AppText('المستحق القائم الآن', style: TextStyle(fontWeight: FontWeight.w800)),
              subtitle: AppText(data.outstandingAmounts.isEmpty
                  ? 'لا توجد مستحقات قائمة'
                  : data.outstandingAmounts.entries
                      .where((amount) => amount.value != null)
                      .map((amount) => moneyLabel(amount.value!, amount.key))
                      .join('\n')),
              trailing: Icon(Icons.chevron_left, color: scheme.onSurfaceVariant),
              onTap: () async {
                await openManagerReceivables(context, governorateId: _province);
                _refreshHome();
              },
            ),
          ),
        ];
      case GeneralManagerSection.reports:
        return [
          const AppSectionHeader(title: 'حركة السوق'),
          Card(
            child: Column(children: [
              for (final metric in const {
                'conversations': 'محادثات مع الدلّالين',
                'sale': 'صفقات البيع المكتملة',
                'rent': 'صفقات الإيجار المكتملة',
              }.entries)
                ListTile(
                  title: Text(metric.value),
                  trailing: Text('${_reportCount(data.marketReport, metric.key)}'),
                ),
            ]),
          ),
          const AppSectionHeader(title: 'محافظات الفترة'),
          for (final province in data.regionalReport)
            if (_province != null || ['conversations', 'sale', 'rent']
                .any((key) => _reportCount(province, key) > 0))
              Card(
                child: ListTile(
                  title: Text(province['name'].toString()),
                  subtitle: AppText(
                    'محادثات ${_reportCount(province, 'conversations')} · '
                    'بيع ${_reportCount(province, 'sale')} · '
                    'إيجار ${_reportCount(province, 'rent')}',
                  ),
                ),
              ),
          if (data.regionalReport.every((row) =>
              ['conversations', 'sale', 'rent'].every((key) => _reportCount(row, key) == 0)))
            const ListTile(title: AppText('لا توجد حركة سوق في الفترة المحددة.')),
          Card(
            child: ListTile(
              leading: const Icon(Icons.account_balance_wallet_outlined),
              title: const AppText('المالية'),
              trailing: const Icon(Icons.chevron_left),
              onTap: _openFinance,
            ),
          ),
        ];
      case GeneralManagerSection.journey:
        return [
          const AppSectionHeader(title: 'النشاط داخل المنصة'),
          Card(
              child: Column(children: [
            for (final item in const {
              'conversations': 'المحادثات',
              'viewings': 'طلبات المعاينة',
              'agreements': 'الاتفاقات',
              'rental_contracts': 'عقود الإيجار داخل التطبيق',
            }.entries)
              ListTile(
                  title: Text(item.value),
                  onTap: () => openExecutiveRecords(context, item.value, item.key, period: _period, province: _province),
                  trailing: Text('${data.journey[item.key] ?? 0}')),
          ])),
        ];
    }
  }

  void _refreshHome() {
    if (mounted) ref.invalidate(_operations((_period, _province)));
  }

  Future<void> _openFinance() async {
    final scope = ref.read(accountRequestScopeProvider);
    await Navigator.of(context).push<void>(MaterialPageRoute(
      builder: (_) => ActorBoundPage(
        title: 'المالية',
        requestScope: scope,
        builder: (_) => GeneralManagerFinanceWorkspaceScreen(
          governorateId: _province,
        ),
      ),
    ));
    if (mounted && scope.isCurrent) ref.invalidate(_operations((_period, _province)));
  }

}

class _HomePanel extends StatelessWidget {
  const _HomePanel({required this.child, this.color});
  final Widget child;
  final Color? color;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Material(
      color: color ?? scheme.surface,
      clipBehavior: Clip.antiAlias,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(11),
        side: BorderSide(color: scheme.outlineVariant),
      ),
      child: child,
    );
  }
}

class _DecisionRow extends StatelessWidget {
  const _DecisionRow({
    required this.title,
    required this.count,
    required this.icon,
    required this.onTap,
  });
  final String title;
  final int count;
  final IconData icon;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final mint = theme.brightness == Brightness.light
        ? const Color(0xFFD0EFEE)
        : scheme.primaryContainer;
    return ListTile(
      contentPadding: const EdgeInsets.symmetric(horizontal: 14),
      minVerticalPadding: 10,
      minTileHeight: 66,
      leading: CircleAvatar(
        radius: 20,
        backgroundColor: mint,
        child: Icon(icon, color: scheme.onPrimaryContainer),
      ),
      title: Text(title),
      trailing: Row(mainAxisSize: MainAxisSize.min, children: [
        Container(
          padding: const EdgeInsets.symmetric(horizontal: 11, vertical: 1),
          decoration: BoxDecoration(
            color: mint,
            borderRadius: BorderRadius.circular(9),
          ),
          child: Text(arabicDigits('$count'),
              style: TextStyle(color: scheme.onPrimaryContainer, fontWeight: FontWeight.w800)),
        ),
        const SizedBox(width: 10),
        Icon(Icons.chevron_left, color: scheme.onSurfaceVariant),
      ]),
      onTap: onTap,
    );
  }
}

class _HomeMetric extends StatelessWidget {
  const _HomeMetric({required this.icon, required this.title, required this.values});
  final IconData icon;
  final String title;
  final List<(String, String?)> values;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return _HomePanel(
      child: ConstrainedBox(
        constraints: const BoxConstraints(minHeight: 118),
        child: Padding(
          padding: const EdgeInsets.fromLTRB(10, 13, 10, 10),
          child: Column(children: [
            Row(mainAxisAlignment: MainAxisAlignment.center, children: [
              Icon(icon, color: theme.colorScheme.primary),
              const SizedBox(width: 5),
              Flexible(child: Text(title, textAlign: TextAlign.center)),
            ]),
            const SizedBox(height: 7),
            for (final (amount, currency) in values) ...[
              Text(amount, textAlign: TextAlign.center,
                  style: theme.textTheme.headlineSmall?.copyWith(fontWeight: FontWeight.w800)),
              if (currency != null)
                Text(currency, textAlign: TextAlign.center,
                    style: TextStyle(color: theme.colorScheme.onSurfaceVariant)),
            ],
          ]),
        ),
      ),
    );
  }
}

class _UnassignedReceivables extends StatelessWidget {
  const _UnassignedReceivables({required this.governorateId, required this.period});
  final int? governorateId;
  final String period;

  @override
  Widget build(BuildContext context) => ActorBoundPage(
        title: 'مستحقات تنتظر الإسناد',
        builder: (_) => Consumer(builder: (context, ref, _) {
          final filter = (period, governorateId);
          return Scaffold(
            appBar: const AppAppBar(title: 'مستحقات تنتظر الإسناد'),
            backgroundColor: Theme.of(context).brightness == Brightness.light
                ? const Color(0xFFF0F2F9)
                : null,
            body: ref.watch(_operations(filter)).when(
              loading: () => const AppLoadingState(),
              error: (error, _) => AppErrorState(
                message: friendlyApiError(error),
                onRetry: () => ref.invalidate(_operations(filter)),
              ),
              data: (data) => ListView(
                padding: const EdgeInsets.all(16),
                children: [
                  if (data.unassignedReceivables.isEmpty)
                    const ListTile(title: AppText('لا توجد مستحقات تنتظر الإسناد.')),
                  for (final item in data.unassignedReceivables)
                    if (item['id'] is num)
                      Padding(
                        padding: const EdgeInsets.only(bottom: 12),
                        child: _UnassignedDueCard(
                          item: item,
                          onOpen: (assign) async {
                            await Navigator.of(context).push<void>(MaterialPageRoute(
                              builder: (_) => ReceivableFollowUpScreen(
                                receivableId: (item['id'] as num).toInt(),
                                startAssignment: assign,
                              ),
                            ));
                            if (context.mounted) ref.invalidate(_operations(filter));
                          },
                        ),
                      ),
                ],
              ),
            ),
          );
        }),
      );
}

class _UnassignedDueCard extends StatelessWidget {
  const _UnassignedDueCard({required this.item, required this.onOpen});
  final Map<String, dynamic> item;
  final ValueChanged<bool> onOpen;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final underReview = item['status'] == 'under_review';
    final debtor = switch (item['debtor_role']) {
      'buyer' => 'المشتري',
      'renter' => 'المستأجر',
      _ => 'المعلن',
    };
    return _HomePanel(child: Padding(
      padding: const EdgeInsets.all(12),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Icon(Icons.home_outlined, size: 27, color: scheme.primary),
          const SizedBox(width: 8),
          Expanded(child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            AppText('${item['property_title'] ?? item['reference'] ?? 'مستحق المنصة'}',
                style: theme.textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w800)),
            if (item['governorate_name'] != null)
              Text('${item['governorate_name']}',
                  style: TextStyle(color: scheme.onSurfaceVariant)),
          ])),
        ]),
        if (item['debtor_name'] != null) ...[
          const SizedBox(height: 12),
          Text(debtor, style: TextStyle(color: scheme.onSurfaceVariant)),
          Text('${item['debtor_name']}', style: const TextStyle(fontWeight: FontWeight.w800)),
        ],
        const Divider(height: 22),
        Container(
          padding: const EdgeInsets.all(11),
          decoration: BoxDecoration(
            color: scheme.primaryContainer.withValues(alpha: .65),
            borderRadius: BorderRadius.circular(9),
          ),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            const AppText('المبلغ المتبقي'),
            if (item['remaining_amount'] != null && item['currency'] != null)
              Text(moneyLabel(item['remaining_amount'], '${item['currency']}'),
                  style: theme.textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w800)),
            Chip(
              avatar: Icon(underReview ? Icons.hourglass_empty : Icons.schedule, size: 16),
              label: AppText(underReview ? 'دفعة بانتظار الاعتماد' : 'بانتظار السداد'),
              backgroundColor: theme.brightness == Brightness.light
                  ? const Color(0xFFFFEDD5)
                  : scheme.surfaceContainer,
            ),
          ]),
        ),
        const SizedBox(height: 12),
        LayoutBuilder(builder: (context, constraints) {
          final sideBySide = constraints.maxWidth >= 280 &&
              MediaQuery.textScalerOf(context).scale(14) < 22;
          final width = sideBySide ? (constraints.maxWidth - 8) / 2 : constraints.maxWidth;
          return Wrap(spacing: 8, runSpacing: 8, children: [
            SizedBox(width: width, child: AppButton(
              label: 'إسناد لموظف', icon: Icons.person_add_alt_outlined,
              onPressed: () => onOpen(true),
            )),
            SizedBox(width: width, child: OutlinedButton(
              style: OutlinedButton.styleFrom(
                minimumSize: const Size(0, 52),
                foregroundColor: scheme.onSurface,
                side: BorderSide(color: scheme.onSurface),
              ),
              onPressed: () => onOpen(false),
              child: const AppText('عرض التفاصيل'),
            )),
          ]);
        }),
      ]),
    ));
  }
}

class _ExecutiveDecisionList extends ConsumerStatefulWidget {
  const _ExecutiveDecisionList({this.governorateId});
  final int? governorateId;

  @override
  ConsumerState<_ExecutiveDecisionList> createState() =>
      _ExecutiveDecisionListState();
}

class _ExecutiveDecisionListState
    extends ConsumerState<_ExecutiveDecisionList> {
  int _page = 1;
  late Future<SupportTaskPage> _items = _request();

  Future<SupportTaskPage> _request() => ref
      .read(generalManagerRepositoryProvider)
      .decisions(governorateId: widget.governorateId, page: _page);

  void _selectPage(int page) => setState(() {
        _page = page;
        _items = _request();
      });

  @override
  Widget build(BuildContext context) => ActorBoundPage(
        title: 'يحتاج قرارك',
        builder: (_) => Scaffold(
          appBar: const AppAppBar(title: 'يحتاج قرارك'),
          body: FutureBuilder<SupportTaskPage>(
            future: _items,
            builder: (context, snapshot) {
              if (snapshot.connectionState != ConnectionState.done) {
                return const AppLoadingState();
              }
              if (snapshot.hasError) {
                return AppErrorState(
                    message: friendlyApiError(snapshot.error!),
                    onRetry: () => _selectPage(_page));
              }
              final data = snapshot.data!;
              return ListView(padding: const EdgeInsets.all(16), children: [
                if (data.items.isEmpty)
                  const ListTile(title: AppText('لا توجد حالات بانتظار قرارك.')),
                for (final task in data.items)
                  Card(
                      child: ListTile(
                    leading: const Icon(Icons.flag_outlined),
                    title: Text(task.subject),
                    subtitle: AppText(
                        [
                          task.governorateName ?? 'مركز الدعم',
                          if (task.escalationReason != null)
                            task.escalationReason!
                        ].join('\n'),
                        maxLines: 4),
                    trailing: const Icon(Icons.chevron_left),
                    onTap: () async {
                      await context.push<void>(
                          '/admin/general-manager/decisions/${task.id}');
                      if (mounted) _selectPage(1);
                    },
                  )),
                if (data.lastPage > 1)
                  Wrap(alignment: WrapAlignment.center, children: [
                    IconButton(
                        tooltip: 'الصفحة السابقة',
                        icon: const Icon(Icons.chevron_right),
                        onPressed:
                            _page > 1 ? () => _selectPage(_page - 1) : null),
                    Text('صفحة $_page من ${data.lastPage}'),
                    IconButton(
                        tooltip: 'الصفحة التالية',
                        icon: const Icon(Icons.chevron_left),
                        onPressed:
                            data.hasMore ? () => _selectPage(_page + 1) : null),
                  ]),
              ]);
            },
          ),
        ),
      );
}

class GeneralManagerDecisionScreen extends StatelessWidget {
  const GeneralManagerDecisionScreen({required this.taskId, super.key});
  final int taskId;

  @override
  Widget build(BuildContext context) => ActorBoundPage(
        title: 'تفاصيل التصعيد',
        builder: (_) => _DecisionDetails(taskId: taskId),
      );
}

class _DecisionDetails extends ConsumerStatefulWidget {
  const _DecisionDetails({required this.taskId});
  final int taskId;

  @override
  ConsumerState<_DecisionDetails> createState() => _DecisionDetailsState();
}

class _DecisionDetailsState extends ConsumerState<_DecisionDetails> {
  final _note = TextEditingController();
  late Future<(SupportTaskItem, List<SupportTaskEventItem>)> _data = _load();
  bool _saving = false;

  Future<(SupportTaskItem, List<SupportTaskEventItem>)> _load() async {
    final scope = ref.read(accountRequestScopeProvider);
    final item = await ref
        .read(generalManagerRepositoryProvider)
        .decision(widget.taskId);
    scope.verify();
    final events = await ref
        .read(supportWorkspaceRepositoryProvider)
        .taskEvents(widget.taskId);
    scope.verify();
    return (item, events);
  }

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  Future<void> _resolve() async {
    final note = _note.text.trim();
    if (note.length < 3) {
      ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: AppText('اكتب توجيهًا لمركز الدعم.')));
      return;
    }
    final scope = ref.read(accountRequestScopeProvider);
    setState(() => _saving = true);
    try {
      await ref
          .read(generalManagerRepositoryProvider)
          .resolveDecision(widget.taskId, note);
      if (!mounted || !scope.isCurrent) return;
      ref.invalidate(_operations);
      ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: AppText('أُرسل القرار إلى مركز الدعم.')));
      Navigator.of(context).pop();
    } catch (error) {
      if (mounted && scope.isCurrent) _showFailure(context, error);
    } finally {
      if (mounted && scope.isCurrent) setState(() => _saving = false);
    }
  }

  String _eventName(String event) => switch (event) {
        'escalated_to_executive' => 'رفع الحالة للمدير العام',
        'escalation_resolved' => 'أُرسل قرار التصعيد إلى الدعم',
        'escalated' => 'تصعيد للمدير العام',
        'created' => 'استُلمت الحالة',
        'assigned' => 'أُسندت المهمة',
        'claimed' => 'استلم الموظف المهمة',
        'completed' => 'أُنجزت المهمة',
        'released_to_inbox' => 'عادت إلى الوارد',
        _ => 'تحديث على الحالة',
      };

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: const AppAppBar(title: 'تفاصيل التصعيد'),
        body: FutureBuilder<(SupportTaskItem, List<SupportTaskEventItem>)>(
          future: _data,
          builder: (context, snapshot) {
            if (snapshot.connectionState != ConnectionState.done) {
              return const AppLoadingState();
            }
            if (snapshot.hasError) {
              return AppErrorState(
                  message: friendlyApiError(snapshot.error!),
                  onRetry: () => setState(() {
                    _data = _load();
                  }));
            }
            final (task, events) = snapshot.data!;
            if (task.sourceType == 'report') {
              return SupportReportTaskScreen(task: task, manager: true);
            }
            return ListView(padding: const EdgeInsets.all(16), children: [
              Wrap(spacing: 8, children: [
                if (task.awaitingExecutiveDecision)
                  const Chip(label: AppText('بانتظار قرارك')),
                Chip(label: AppText('حالة ${task.sourceReference ?? task.id}')),
              ]),
              Text(task.subject, style: Theme.of(context).textTheme.titleLarge),
              AppText(task.governorateName ?? 'مركز الدعم'),
              const SizedBox(height: 12),
              Card(
                  child: ListTile(
                      title: const AppText('سبب التصعيد'),
                      subtitle: AppText(task.escalationReason ?? 'غير مسجّل'))),
              const SizedBox(height: 12),
              const AppSectionHeader(title: 'سجل الحالة'),
              for (final event in events)
                ListTile(
                  leading: const Icon(Icons.history),
                  title: Text(_eventName(event.event)),
                  subtitle: Text([
                    if (event.actorName != null) event.actorName!,
                    if (event.createdAt != null)
                      MaterialLocalizations.of(context)
                          .formatShortDate(event.createdAt!.toLocal()),
                    if (event.metadata['note'] != null)
                      event.metadata['note'].toString()
                  ].join('\n')),
                ),
              if (task.awaitingExecutiveDecision) ...[
                const Divider(),
                const AppText('إعادة إلى مركز الدعم مع التوجيه'),
                const SizedBox(height: 8),
                TextField(
                    controller: _note,
                    minLines: 2,
                    maxLines: 5,
                    maxLength: 1200,
                    decoration:
                        (const InputDecoration(labelText: 'توجيهك لمركز الدعم')).localized(context)),
                FilledButton.icon(
                    onPressed: _saving ? null : _resolve,
                    icon: const Icon(Icons.send_outlined),
                    label: const AppText('إرسال القرار إلى الدعم')),
              ],
            ]);
          },
        ),
      );
}

class _ProvincePicker extends StatelessWidget {
  const _ProvincePicker(
      {required this.names, required this.selected, required this.onSelected});
  final Map<int, String> names;
  final int? selected;
  final ValueChanged<int?> onSelected;

  @override
  Widget build(BuildContext context) {
    return ActionChip(
      avatar: const Icon(Icons.place_outlined, size: 18),
      label: AppText(names[selected] ?? 'كل المحافظات'),
      onPressed: () async {
        final choice = await showGovernoratePicker<int>(
          context,
          options: {null: 'كل المحافظات', ...names},
          value: selected,
        );
        if (context.mounted && choice != null) onSelected(choice.$1);
      },
    );
  }
}

class _PeriodPicker extends StatelessWidget {
  const _PeriodPicker({required this.period, required this.onSelected});
  final String period;
  final ValueChanged<String> onSelected;

  @override
  Widget build(BuildContext context) => PopupMenuButton<String>(
        tooltip: 'الفترة',
        initialValue: period,
        onSelected: onSelected,
        itemBuilder: (_) => [
          for (final entry in _periods.entries)
            PopupMenuItem(value: entry.key, child: Text(entry.value))
        ],
        child: Chip(
            avatar: const Icon(Icons.calendar_today_outlined, size: 18),
            label: Text(_periods[period]!)),
      );
}

int _reportCount(Map<String, dynamic> data, String key) =>
    (data[key] as num?)?.toInt() ?? 0;

void openExecutiveRecords(BuildContext context, String title, String metric,
    {String period = 'day', int? province, String? type}) {
  Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => ActorBoundPage(
    title: title, builder: (_) => _ExecutiveRecords(title: title, metric: metric, period: period,
        province: province, type: type))));
}

final _records = FutureProvider.autoDispose.family<Map<String, dynamic>, (String, String, int, int?, String?)>((ref, key) =>
    ref.watch(generalManagerRepositoryProvider).records(key.$1, key.$2, key.$3,
        governorateId: key.$4, type: key.$5));

class _ExecutiveRecords extends ConsumerStatefulWidget {
  const _ExecutiveRecords({required this.title, required this.metric, required this.period,
    this.province, this.type});
  final String title, metric, period;
  final int? province;
  final String? type;
  @override
  ConsumerState<_ExecutiveRecords> createState() => _ExecutiveRecordsState();
}

class _ExecutiveRecordsState extends ConsumerState<_ExecutiveRecords> {
  int _page = 1;
  static const _states = {
    'available':'متاح','sold':'مباع','rented':'مؤجّر','paused':'متوقف',
    'new':'جديدة','in_progress':'قيد المعالجة','waiting_user':'بانتظار المستخدم',
    'waiting_internal':'بانتظار متابعة داخلية','needs_followup':'للمتابعة','escalated':'مصعّدة',
    'completed':'منجزة','rejected':'مرفوض','cancelled':'ملغاة','approved':'معتمد',
    'pending':'قيد المراجعة','needs_more_info':'بانتظار مستندات',
  };
  @override
  Widget build(BuildContext context) {
    final provider = _records((widget.metric, widget.period, _page, widget.province, widget.type));
    final result = ref.watch(provider);
    return Scaffold(appBar: AppAppBar(title: widget.title), body: result.when(
      loading: () => const Center(child: CircularProgressIndicator()),
      error: (error, _) => _InlineFailure(error: error, onRetry: () => ref.invalidate(provider)),
      data: (page) {
        final rows = (page['data'] as List).whereType<Map>();
        final meta = page['meta'] as Map;
        return ListView(padding: const EdgeInsets.all(16), children: [
          if (rows.isEmpty) const ListTile(title: AppText('لا توجد سجلات تطابق هذا الاختيار.')),
          for (final row in rows) ListTile(
            title: Text(row['title']?.toString() ?? widget.title),
            subtitle: AppText([ 'رقم السجل ${row['id']}', if (_states[row['state']] case final state?) state,
              if (row['day_in_yemen'] != null) row['day_in_yemen'].toString() ].join(' · ')),
            onTap: widget.metric == 'market_properties' ? () => context.push('/properties/${row['id']}') : null,
          ),
          if ((meta['last_page'] as int) > 1) Row(mainAxisAlignment: MainAxisAlignment.center, children: [
            IconButton(tooltip: 'السابقة', icon: const Icon(Icons.chevron_right), onPressed: _page <= 1 ? null : () => setState(() => _page--)),
            Text('$_page / ${meta['last_page']}'),
            IconButton(tooltip: 'التالية', icon: const Icon(Icons.chevron_left), onPressed: _page >= (meta['last_page'] as int) ? null : () => setState(() => _page++)),
          ]),
        ]);
      },
    ));
  }
}

class _InlineFailure extends StatelessWidget {
  const _InlineFailure({required this.error, required this.onRetry});
  final Object error;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) => ListTile(
      title: Text(friendlyApiError(error)),
      trailing: IconButton(
          tooltip: 'إعادة المحاولة',
          icon: const Icon(Icons.refresh),
          onPressed: onRetry));
}

void _showFailure(BuildContext context, Object error) =>
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(friendlyApiError(error))));
