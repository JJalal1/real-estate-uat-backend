import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../support/data/support_workspace_repository.dart';
import '../../support/domain/support_workspace_models.dart';
import '../../support/presentation/support_report_task_screen.dart';
import '../data/general_manager_repository.dart';
import '../domain/general_manager_insights.dart';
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

    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        appBar: AppAppBar(title: title, actions: [
          if (home)
            IconButton(
              tooltip: 'الرسائل',
              icon: Badge(
                isLabelVisible: (data?.unreadMessages ?? 0) > 0,
                label: Text('${data?.unreadMessages ?? 0}'),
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
            padding: const EdgeInsets.all(16),
            children: [
              Wrap(spacing: 8, runSpacing: 8, children: [
                _ProvincePicker(
                  names: _provinceNames,
                  selected: _province,
                  onSelected: (value) => setState(() => _province = value),
                ),
                _PeriodPicker(
                    period: _period,
                    onSelected: (value) => setState(() => _period = value)),
              ]),
              const SizedBox(height: 14),
              if (loaded.isLoading)
                const Padding(
                    padding: EdgeInsets.all(24),
                    child: Center(child: CircularProgressIndicator()))
              else if (loaded.hasError)
                _InlineFailure(
                    error: loaded.error!,
                    onRetry: () => ref.invalidate(_operations(filter)))
              else if (data != null)
                ..._content(context, data),
            ],
          ),
        ),
      ),
    );
  }

  List<Widget> _content(BuildContext context, GeneralManagerOperations data) {
    switch (widget.section) {
      case GeneralManagerSection.home:
        final receivableId = data.unassignedReceivableId;
        return [
          if (receivableId != null || data.decisions > 0)
            Card(
              color: Theme.of(context).colorScheme.primaryContainer,
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('يحتاج قرارك',
                        style: Theme.of(context).textTheme.titleLarge),
                    if (receivableId != null)
                      ListTile(
                        contentPadding: EdgeInsets.zero,
                        title: const Text('إسناد مستحق بلا مسؤول'),
                        subtitle: data.unassignedReceivableReference == null
                            ? null
                            : Text(data.unassignedReceivableReference!),
                        trailing: const Icon(Icons.chevron_left),
                        onTap: () => _openFinance(receivableId: receivableId),
                      ),
                    if (data.decisions > 0)
                      ListTile(
                        contentPadding: EdgeInsets.zero,
                        title: const Text('عرض الحالات التي تحتاج قرارًا'),
                        trailing: const Icon(Icons.chevron_left),
                        onTap: () async {
                          await Navigator.of(context).push<void>(MaterialPageRoute(
                            builder: (_) => _ExecutiveDecisionList(
                                governorateId: _province),
                          ));
                          if (mounted) ref.invalidate(_operations((_period, _province)));
                        },
                      ),
                  ],
                ),
              ),
            ),
          AppSectionHeader(title: _period == 'day' ? 'مؤشرات اليوم' : 'مؤشرات الفترة'),
          Card(
            child: Column(children: [
              ListTile(
                leading: const Icon(Icons.handshake_outlined),
                title: const Text('الصفقات المكتملة'),
                trailing: Text(
                    '${_reportCount(data.marketReport, 'sale') + _reportCount(data.marketReport, 'rent')}'),
              ),
              ListTile(
                leading: const Icon(Icons.receipt_long_outlined),
                title: const Text('المستحق القائم الآن'),
                subtitle: Text(data.outstandingAmounts.isEmpty
                    ? 'لا توجد مستحقات قائمة'
                    : data.outstandingAmounts.entries
                        .where((amount) => amount.value != null)
                        .map((amount) => moneyLabel(amount.value!, amount.key))
                        .join('\n')),
                onTap: _openFinance,
              ),
            ]),
          ),
          Card(
            child: ListTile(
              leading: const Icon(Icons.account_balance_wallet_outlined),
              title: const Text('المالية'),
              trailing: const Icon(Icons.chevron_left),
              onTap: _openFinance,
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
                  subtitle: Text(
                    'محادثات ${_reportCount(province, 'conversations')} · '
                    'بيع ${_reportCount(province, 'sale')} · '
                    'إيجار ${_reportCount(province, 'rent')}',
                  ),
                ),
              ),
          if (data.regionalReport.every((row) =>
              ['conversations', 'sale', 'rent'].every((key) => _reportCount(row, key) == 0)))
            const ListTile(title: Text('لا توجد حركة سوق في الفترة المحددة.')),
          Card(
            child: ListTile(
              leading: const Icon(Icons.account_balance_wallet_outlined),
              title: const Text('المالية'),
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

  Future<void> _openFinance({int? receivableId}) async {
    final scope = ref.read(accountRequestScopeProvider);
    await Navigator.of(context).push<void>(MaterialPageRoute(
      builder: (_) => ActorBoundPage(
        title: 'المالية',
        requestScope: scope,
        builder: (_) => GeneralManagerFinanceWorkspaceScreen(
          receivableId: receivableId,
          governorateId: _province,
        ),
      ),
    ));
    if (mounted && scope.isCurrent) ref.invalidate(_operations((_period, _province)));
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
                  const ListTile(title: Text('لا توجد حالات بانتظار قرارك.')),
                for (final task in data.items)
                  Card(
                      child: ListTile(
                    leading: const Icon(Icons.flag_outlined),
                    title: Text(task.subject),
                    subtitle: Text(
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
          const SnackBar(content: Text('اكتب توجيهًا لمركز الدعم.')));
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
          const SnackBar(content: Text('أُرسل القرار إلى مركز الدعم.')));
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
                  const Chip(label: Text('بانتظار قرارك')),
                Chip(label: Text('حالة ${task.sourceReference ?? task.id}')),
              ]),
              Text(task.subject, style: Theme.of(context).textTheme.titleLarge),
              Text(task.governorateName ?? 'مركز الدعم'),
              const SizedBox(height: 12),
              Card(
                  child: ListTile(
                      title: const Text('سبب التصعيد'),
                      subtitle: Text(task.escalationReason ?? 'غير مسجّل'))),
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
                const Text('إعادة إلى مركز الدعم مع التوجيه'),
                const SizedBox(height: 8),
                TextField(
                    controller: _note,
                    minLines: 2,
                    maxLines: 5,
                    maxLength: 1200,
                    decoration:
                        const InputDecoration(labelText: 'توجيهك لمركز الدعم')),
                FilledButton.icon(
                    onPressed: _saving ? null : _resolve,
                    icon: const Icon(Icons.send_outlined),
                    label: const Text('إرسال القرار إلى الدعم')),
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
    return PopupMenuButton<int>(
      tooltip: 'المحافظة',
      initialValue: selected ?? 0,
      onSelected: (id) => onSelected(id == 0 ? null : id),
      itemBuilder: (_) => [
        const PopupMenuItem(value: 0, child: Text('كل المحافظات')),
        for (final entry in names.entries)
          PopupMenuItem(value: entry.key, child: Text(entry.value)),
      ],
      child: Chip(
          avatar: const Icon(Icons.place_outlined, size: 18),
          label: Text(names[selected] ?? 'كل المحافظات')),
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
          if (rows.isEmpty) const ListTile(title: Text('لا توجد سجلات تطابق هذا الاختيار.')),
          for (final row in rows) ListTile(
            title: Text(row['title']?.toString() ?? widget.title),
            subtitle: Text([ 'رقم السجل ${row['id']}', if (_states[row['state']] case final state?) state,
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
