import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/platform/client_request_key.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../financial/data/financial_repository.dart';
import '../data/support_workspace_repository.dart';
import '../domain/support_workspace_models.dart';
import 'support_customer_chat_screen.dart';

final _supportReceivables = FutureProvider.autoDispose((ref) {
  ref.watch(financialRevisionProvider);
  ref.watch(supportWorkspaceRevisionProvider);
  return ref.watch(supportWorkspaceRepositoryProvider).receivables();
});

final _receivable =
    FutureProvider.autoDispose.family<Map<String, dynamic>, int>((ref, id) {
  ref.watch(financialRevisionProvider);
  return ref.watch(financialRepositoryProvider).adminReceivableFollowUp(id);
});

Future<void> openSupportReceivables(BuildContext context, WidgetRef ref) =>
    _openPage(
        context, ref, 'مستحقات المستخدمين', const SupportReceivablesScreen());

Future<void> openSupportReceivable(
        BuildContext context, WidgetRef ref, int id) =>
    _openPage(context, ref, 'متابعة مستحق', _SupportReceivableDetails(id: id));

Future<void> _openPage(
    BuildContext context, WidgetRef ref, String title, Widget page) async {
  final scope = ref.read(accountRequestScopeProvider);
  if (!scope.isCurrent) return;
  await Navigator.of(context).push<void>(MaterialPageRoute(
    builder: (_) => ActorBoundPage(
      title: title,
      requestScope: scope,
      builder: (_) => page,
    ),
  ));
}

class SupportReceivablesScreen extends ConsumerStatefulWidget {
  const SupportReceivablesScreen({super.key});

  @override
  ConsumerState<SupportReceivablesScreen> createState() =>
      _SupportReceivablesState();
}

enum _ReceiptFilter { all, waiting, review }

class _SupportReceivablesState extends ConsumerState<SupportReceivablesScreen> {
  _ReceiptFilter _filter = _ReceiptFilter.all;

  @override
  Widget build(BuildContext context) {
    final state = ref.watch(_supportReceivables);
    return _CollectionScaffold(
      title: 'مستحقات المستخدمين',
      body: RefreshIndicator(
        onRefresh: () async {
          try {
            ref.invalidate(_supportReceivables);
            await ref.read(_supportReceivables.future);
          } catch (_) {
            // The list shows its request error and retry action.
          }
        },
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          padding: const EdgeInsets.fromLTRB(14, 10, 14, 20),
          children: [
            SegmentedButton<_ReceiptFilter>(
              showSelectedIcon: false,
              segments: const [
                ButtonSegment(value: _ReceiptFilter.all, label: AppText('الكل')),
                ButtonSegment(
                    value: _ReceiptFilter.waiting,
                    label: AppText('بانتظار السداد')),
                ButtonSegment(
                    value: _ReceiptFilter.review, label: AppText('قيد المراجعة')),
              ],
              selected: {_filter},
              onSelectionChanged: (choice) =>
                  setState(() => _filter = choice.single),
              style: SegmentedButton.styleFrom(
                textStyle:
                    const TextStyle(fontSize: 12, fontWeight: FontWeight.w600),
                padding: const EdgeInsets.symmetric(horizontal: 5, vertical: 4),
              ),
            ),
            const SizedBox(height: 10),
            ...state.when(
              loading: () => <Widget>[const AppLoadingState()],
              error: (error, _) => [
                AppErrorState(
                  message: friendlyApiError(error),
                  onRetry: () => ref.invalidate(_supportReceivables),
                ),
              ],
              data: (rows) => _items(rows),
            ),
          ],
        ),
      ),
    );
  }

  List<Widget> _items(List<Map<String, dynamic>> rows) {
    final items = rows.where((row) =>
        const {'buyer', 'renter'}.contains(row['debtor_role']) &&
        switch (_filter) {
          _ReceiptFilter.all => true,
          _ReceiptFilter.waiting => row['awaiting_review'] != true,
          _ReceiptFilter.review => row['awaiting_review'] == true,
        });
    if (items.isEmpty) {
      return const [
        AppEmptyState(
          title: 'لا توجد مستحقات',
          message: 'لا توجد مستحقات مستخدمين بالحالة المحددة.',
          icon: Icons.receipt_long_outlined,
        ),
      ];
    }
    return [
      for (final row in items)
        Padding(
          padding: const EdgeInsets.only(bottom: 10),
          child: _UserReceivableCard(
            data: row,
            onDetails: () =>
                openSupportReceivable(context, ref, row['id'] as int),
            onReview: row['can_review_receipt'] != false &&
                    row['pending_payment_task_id'] is int
                ? () async {
                    await context.push<void>(
                        '/support/workspace/tasks/${row['pending_payment_task_id']}');
                    if (mounted) ref.invalidate(_supportReceivables);
                  }
                : null,
          ),
        ),
    ];
  }
}

class _UserReceivableCard extends StatelessWidget {
  const _UserReceivableCard(
      {required this.data, required this.onDetails, required this.onReview});
  final Map<String, dynamic> data;
  final VoidCallback onDetails;
  final VoidCallback? onReview;

  @override
  Widget build(BuildContext context) {
    final awaitingReview = data['awaiting_review'] == true;
    final action = onReview;
    final colors = Theme.of(context).colorScheme;
    return _CollectionCard(
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text(_property(data), style: Theme.of(context).textTheme.titleSmall),
        const SizedBox(height: 4),
        const AppStatusBadge(
            label: 'مستحق على مستخدم', tone: AppStatusTone.warning),
        const SizedBox(height: 4),
        Text(_debtor(data), style: TextStyle(color: colors.onSurfaceVariant)),
        const Divider(height: 16),
        Row(children: [
          Expanded(
              child: Align(
            alignment: AlignmentDirectional.centerStart,
            child: AppStatusBadge(
              label: awaitingReview ? 'إيصال قيد المراجعة' : 'بانتظار السداد',
              tone: awaitingReview ? AppStatusTone.info : AppStatusTone.warning,
            ),
          )),
          const SizedBox(width: 6),
          Text(_amount(data),
              style: const TextStyle(fontWeight: FontWeight.w800)),
        ]),
        const SizedBox(height: 8),
        SizedBox(
          width: double.infinity,
          child: awaitingReview && action != null
              ? FilledButton(
                  onPressed: action, child: const AppText('مراجعة الإيصال'))
              : OutlinedButton(
                  onPressed: onDetails, child: const AppText('عرض التفاصيل')),
        ),
      ]),
    );
  }
}

class BrokerCollectionTaskCard extends ConsumerWidget {
  const BrokerCollectionTaskCard({
    required this.task,
    required this.working,
    required this.enabled,
    required this.onPressed,
    super.key,
  });

  final SupportTaskItem task;
  final bool working;
  final bool enabled;
  final VoidCallback onPressed;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final live = ref
        .watch(_supportReceivables)
        .asData
        ?.value
        .where((row) => row['id'] == task.sourceId)
        .firstOrNull;
    final title = live?['property_title'] ?? task.metadata['property_title'];
    final person = live?['debtor_name']?.toString() ?? task.requesterName;
    final amount = live?['remaining_amount'] ??
        (task.isClosed ? null : task.metadata['initial_remaining_amount']);
    final currency = live?['currency'] ?? task.metadata['currency'];
    final date = task.createdAt?.toUtc().add(const Duration(hours: 3));
    final localizations = MaterialLocalizations.of(context);
    final note = Theme.of(context).textTheme.bodySmall;
    final overdue =
        !task.isClosed && !((live?['awaiting_review'] as bool?) ?? false);
    final label = task.canClaim ? 'استلام المهمة' : 'عرض التفاصيل';
    return _CollectionCard(
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        AppText('متابعة مستحق', style: Theme.of(context).textTheme.titleSmall),
        if (title != null) ...[
          const SizedBox(height: 4),
          Text(title.toString(),
              style: const TextStyle(fontWeight: FontWeight.w700)),
        ],
        if (person != null) Text('$person · دلال', style: note),
        const Divider(height: 18),
        Row(children: [
          Expanded(
              child: Align(
            alignment: AlignmentDirectional.centerStart,
            child: AppStatusBadge(
              label: task.isClosed
                  ? 'منجزة'
                  : overdue
                      ? 'متأخر'
                      : 'إيصال قيد المراجعة',
              tone: task.isClosed
                  ? AppStatusTone.success
                  : overdue
                      ? AppStatusTone.warning
                      : AppStatusTone.info,
            ),
          )),
          if (amount != null && currency != null)
            Text(moneyLabel(amount, currency.toString()),
                style: const TextStyle(fontWeight: FontWeight.w800)),
        ]),
        if (date != null) ...[
          const Divider(height: 16),
          AppText(
              'أُرسل التذكير الآلي · ${localizations.formatShortMonthDay(date)} '
              '${localizations.formatTimeOfDay(TimeOfDay.fromDateTime(date))}',
              style: note),
        ],
        const SizedBox(height: 8),
        SizedBox(
          width: double.infinity,
          child: FilledButton(
            onPressed: enabled ? onPressed : null,
            child: AppText(working ? 'جارٍ الاستلام…' : label),
          ),
        ),
      ]),
    );
  }
}

class _SupportReceivableDetails extends ConsumerWidget {
  const _SupportReceivableDetails({required this.id});
  final int id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final provider = _receivable(id);
    final state = ref.watch(provider);
    return _CollectionScaffold(
      title: 'متابعة مستحق',
      body: state.when(
        loading: () => const AppLoadingState(),
        error: (error, _) => AppErrorState(
          message: friendlyApiError(error),
          onRetry: () => ref.invalidate(provider),
        ),
        data: (data) => ListView(
          padding: const EdgeInsets.all(14),
          children: [
            _CollectionCard(
              child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(_property(data),
                        style: Theme.of(context).textTheme.titleSmall),
                    const SizedBox(height: 4),
                    Text(_debtor(data)),
                    const Divider(height: 20),
                    _Fact(label: 'المبلغ المتبقي', value: _amount(data)),
                    const SizedBox(height: 8),
                    _Fact(label: 'الحالة', value: _status(data)),
                    if (data['assignee_name'] case final String assignee) ...[
                      const SizedBox(height: 8),
                      _Fact(label: 'مسؤول المتابعة', value: assignee),
                    ],
                  ]),
            ),
            if (data['can_remind'] == true) ...[
              const SizedBox(height: 10),
              FilledButton.icon(
                onPressed: () => _openPage(
                  context,
                  ref,
                  'إرسال تذكير',
                  _ComposeReminder(id: id, data: data),
                ),
                icon: const Icon(Icons.notifications_none_outlined),
                label: const AppText('إرسال تذكير'),
              ),
            ],
            if (data['can_contact_debtor'] == true &&
                data['support_case_id'] is int) ...[
              const SizedBox(height: 8),
              OutlinedButton.icon(
                onPressed: () => _openPage(
                  context,
                  ref,
                  'محادثة الدعم',
                  SupportCustomerChatScreen(
                    caseId: data['support_case_id'] as int,
                    requesterName: data['debtor_name'] as String?,
                  ),
                ),
                icon: const Icon(Icons.chat_bubble_outline),
                label: const AppText('محادثة الدعم'),
              ),
            ],
          ],
        ),
      ),
    );
  }
}

class _ComposeReminder extends ConsumerStatefulWidget {
  const _ComposeReminder({required this.id, required this.data});
  final int id;
  final Map<String, dynamic> data;

  @override
  ConsumerState<_ComposeReminder> createState() => _ComposeReminderState();
}

class _ComposeReminderState extends ConsumerState<_ComposeReminder> {
  final _controller = TextEditingController();
  final _keysByBody = <String, String>{};
  bool _working = false;
  String? _error;

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  Future<void> _send() async {
    final text = _controller.text.trim();
    if (text.length < 2 || _working) return;
    final scope = ref.read(accountRequestScopeProvider);
    if (!scope.isCurrent) return;
    final messenger = ScaffoldMessenger.of(context);
    setState(() {
      _working = true;
      _error = null;
    });
    try {
      await ref.read(supportWorkspaceRepositoryProvider).remindReceivable(
            widget.id,
            text,
            _keysByBody.putIfAbsent(text, newClientRequestKey),
          );
      if (!mounted || !scope.isCurrent) return;
      ref.read(supportWorkspaceRevisionProvider.notifier).state++;
      ref.invalidate(_receivable(widget.id));
      messenger
          .showSnackBar(const SnackBar(content: AppText('تم إرسال التذكير.')));
      Navigator.of(context).pop();
    } catch (error) {
      if (!mounted || !scope.isCurrent) return;
      setState(() {
        _working = false;
        _error = friendlyApiError(error);
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final data = widget.data;
    final colors = Theme.of(context).colorScheme;
    return _CollectionScaffold(
      title: 'إرسال تذكير',
      body: ListView(
        padding: const EdgeInsets.all(14),
        children: [
          _CollectionCard(
            child: Row(children: [
              Expanded(
                  child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                    AppText(data['debtor_name']?.toString() ?? 'صاحب المستحق',
                        style: Theme.of(context).textTheme.titleSmall),
                    Text(_property(data),
                        style: TextStyle(color: colors.onSurfaceVariant)),
                  ])),
              const SizedBox(width: 8),
              Text(_amount(data),
                  style: const TextStyle(fontWeight: FontWeight.w800)),
            ]),
          ),
          const SizedBox(height: 10),
          _CollectionCard(
            child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Row(children: [
                    const Expanded(
                        child: AppText('نص التذكير',
                            style: TextStyle(fontWeight: FontWeight.w700))),
                    TextButton(
                      onPressed: _working
                          ? null
                          : () => setState(() {
                                final name = data['debtor_name']?.toString();
                                _controller.text =
                                    '${name == null ? 'مرحبًا' : 'مرحبًا $name'}، حان موعد سداد '
                                    'مستحق المنصة بقيمة ${_amount(data)} عن ${_property(data)}.';
                              }),
                      child: const AppText('استخدام نص جاهز'),
                    ),
                  ]),
                  TextField(
                    key: const ValueKey('support-receivable-reminder'),
                    controller: _controller,
                    minLines: 3,
                    maxLines: 6,
                    maxLength: 1000,
                    readOnly: _working,
                    onChanged: (_) => setState(() {}),
                    decoration: (const InputDecoration(
                      border: OutlineInputBorder(),
                      hintText: 'اكتب نص التذكير',
                    )).localized(context),
                  ),
                  const Divider(height: 20),
                  const AppText('خيارات التنبيه',
                      style: TextStyle(fontWeight: FontWeight.w700)),
                  const SizedBox(height: 5),
                  const Row(children: [
                    Expanded(child: _NotificationAction('سداد المستحق')),
                    SizedBox(width: 8),
                    Expanded(child: _NotificationAction('محادثة الدعم')),
                  ]),
                  if (_error case final error?)
                    Padding(
                      padding: const EdgeInsets.only(top: 8),
                      child: Text(error, style: TextStyle(color: colors.error)),
                    ),
                  const SizedBox(height: 12),
                  FilledButton(
                    onPressed: _working || _controller.text.trim().length < 2
                        ? null
                        : _send,
                    child: AppText(_working ? 'جارٍ الإرسال…' : 'إرسال التنبيه'),
                  ),
                ]),
          ),
        ],
      ),
    );
  }
}

class _NotificationAction extends StatelessWidget {
  const _NotificationAction(this.label);
  final String label;

  @override
  Widget build(BuildContext context) => Container(
        alignment: Alignment.center,
        padding: const EdgeInsets.symmetric(horizontal: 5, vertical: 8),
        decoration: BoxDecoration(
          border:
              Border.all(color: Theme.of(context).colorScheme.outlineVariant),
          borderRadius: BorderRadius.circular(7),
        ),
        child: Text(label,
            textAlign: TextAlign.center, style: const TextStyle(fontSize: 12)),
      );
}

class _CollectionCard extends StatelessWidget {
  const _CollectionCard({required this.child});
  final Widget child;

  @override
  Widget build(BuildContext context) => Card(
        margin: EdgeInsets.zero,
        elevation: 0,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(12),
          side: BorderSide(color: Theme.of(context).colorScheme.outlineVariant),
        ),
        child: Padding(padding: const EdgeInsets.all(12), child: child),
      );
}

class _Fact extends StatelessWidget {
  const _Fact({required this.label, required this.value});
  final String label;
  final String value;

  @override
  Widget build(BuildContext context) => Row(children: [
        Expanded(child: Text(label)),
        const SizedBox(width: 6),
        Flexible(
            child: Text(value,
                textAlign: TextAlign.end,
                style: const TextStyle(fontWeight: FontWeight.w700))),
      ]);
}

class _CollectionScaffold extends StatelessWidget {
  const _CollectionScaffold({required this.title, required this.body});
  final String title;
  final Widget body;

  @override
  Widget build(BuildContext context) => AppDirectionality(

        child: Scaffold(
            appBar: AppAppBar(title: title, centerTitle: true), body: body),
      );
}

String _property(Map<String, dynamic> data) =>
    data['property_title']?.toString() ??
    data['reference']?.toString() ??
    'مستحق المنصة';

String _debtor(Map<String, dynamic> data) {
  final role = switch (data['debtor_role']) {
    'buyer' => 'مشتري',
    'renter' => 'مستأجر',
    'broker' => 'دلال',
    _ => null,
  };
  return [
    data['debtor_name']?.toString() ?? 'صاحب المستحق',
    if (role != null) role,
  ].join(' · ');
}

String _status(Map<String, dynamic> data) => switch (data['status']) {
      'paid' => 'تم السداد',
      'waived' => 'معفى',
      'cancelled' => 'ملغى',
      _ when data['awaiting_review'] == true => 'إيصال قيد المراجعة',
      'overdue' => 'متأخر',
      'partial' => 'مدفوع جزئيًا',
      _ => 'بانتظار السداد',
    };

String _amount(Map<String, dynamic> data) => moneyLabel(
    data['remaining_amount'] ?? 0, data['currency']?.toString() ?? '');
