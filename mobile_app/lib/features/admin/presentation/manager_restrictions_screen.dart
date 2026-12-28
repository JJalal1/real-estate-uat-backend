import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/access_control_repository.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/auth_controller.dart';
import '../../account/domain/access_models.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../data/manager_administration_repository.dart';
import 'general_manager_finance_screens.dart';
import 'manager_administration_widgets.dart';
import 'manager_audit_screen.dart';

final _restrictions = FutureProvider.autoDispose.family<
    AdministrationPage<ManagerRestriction>, (int?, String, String, int, bool?)>(
  (ref, filter) =>
      ref.watch(managerAdministrationRepositoryProvider).restrictions(
            userId: filter.$1,
            search: filter.$2,
            scope: filter.$3 == 'publication' ? 'publication' : null,
            kind: switch (filter.$3) {
              'account' => 'account_suspension',
              'permanent' => 'permanent',
              _ => null,
            },
            page: filter.$4,
            active: filter.$5,
          ),
);

final _activeAccountRestrictions =
    FutureProvider.autoDispose.family<List<ManagerRestriction>, int>(
  (ref, userId) async {
    final result =
        await ref.watch(managerAdministrationRepositoryProvider).restrictions(
              userId: userId,
              active: true,
            );
    return result.items;
  },
);

class ManagerRestrictionsScreen extends StatelessWidget {
  const ManagerRestrictionsScreen(
      {super.key, this.history = false, this.userId});

  final bool history;
  final int? userId;

  @override
  Widget build(BuildContext context) => ActorBoundPage(
        title: history ? 'سجل القيود' : 'الحسابات المقيّدة',
        builder: (_) => _RestrictionsBody(history: history, userId: userId),
      );
}

class ManagerAccountRestrictionsScreen extends StatelessWidget {
  const ManagerAccountRestrictionsScreen({required this.user, super.key});

  final AccessUserSummary user;

  @override
  Widget build(BuildContext context) => _RestrictionsBody(user: user);
}

class _RestrictionsBody extends ConsumerStatefulWidget {
  const _RestrictionsBody({this.user, this.history = false, this.userId});

  final AccessUserSummary? user;
  final bool history;
  final int? userId;

  @override
  ConsumerState<_RestrictionsBody> createState() => _RestrictionsBodyState();
}

class _RestrictionsBodyState extends ConsumerState<_RestrictionsBody> {
  final _search = TextEditingController();
  var _query = '';
  var _category = '';
  var _page = 1;
  var _saving = false;
  String? _status;

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final user = widget.user;
    final actor = ref.watch(authControllerProvider).asData?.value;
    final executive = actor != null &&
        (actor.isPlatformOwner || actor.roles.contains('super_admin'));
    final canRestrict = executive &&
        user != null &&
        actor.id != user.id &&
        !user.isPlatformOwner &&
        !user.roles.contains('super_admin');
    final filter = (
      user?.id ?? widget.userId,
      _query,
      _category,
      _page,
      widget.history || user != null ? null : true,
    );
    final rows = ref.watch(_restrictions(filter));
    final currentRestrictions =
        user == null ? null : ref.watch(_activeAccountRestrictions(user.id));
    final active = currentRestrictions?.asData?.value;
    final accountRestriction =
        active?.where((row) => row.scope == 'account').firstOrNull;
    final status = switch (accountRestriction?.kind) {
      'permanent' => 'banned',
      'account_temporary' || 'debt_payment_only' => 'suspended',
      _ => active == null
          ? _status ?? user?.effectiveAccountStatus ?? user?.accountStatus
          : _status ?? user?.accountStatus,
    };
    final title = widget.history
        ? 'سجل القيود'
        : user == null
            ? 'الحسابات المقيّدة'
            : 'حالة الحساب والقيود';
    final showHistoryLink = user == null && !widget.history;
    final enlarged = MediaQuery.textScalerOf(context).scale(14) > 19;
    return AppDirectionality(

      child: Scaffold(
        backgroundColor: administrationBackground(context),
        appBar: AppAppBar(
          title: title,
          centerTitle: true,
          leading: administrationBackButton(context),
          actions: [
            if (showHistoryLink)
              if (enlarged)
                IconButton(
                  tooltip: 'سجل القيود',
                  onPressed: _openHistory,
                  icon: const Icon(Icons.history),
                )
              else
                TextButton.icon(
                  onPressed: _openHistory,
                  icon: const Icon(Icons.history),
                  label: const AppText('سجل القيود'),
                ),
          ],
        ),
        body: SafeArea(
          top: false,
          child: RefreshIndicator(
            onRefresh: () async {
              if (user != null) {
                ref.invalidate(_activeAccountRestrictions(user.id));
              }
              ref.invalidate(_restrictions(filter));
              await ref
                  .read(_restrictions(filter).future)
                  .then<void>((_) {}, onError: (Object _, StackTrace __) {});
            },
            child: ListView(
              physics: const AlwaysScrollableScrollPhysics(),
              padding: const EdgeInsets.fromLTRB(16, 14, 16, 24),
              children: [
                if (_saving) const LinearProgressIndicator(),
                if (user == null) ...[
                  if (widget.userId == null) ...[
                    AdministrationSearch(
                      controller: _search,
                      hint: 'ابحث باسم الحساب',
                      onSearch: () => setState(() {
                        _query = _search.text.trim();
                        _page = 1;
                      }),
                    ),
                    const SizedBox(height: 10),
                  ],
                  _categorySelector(),
                  const SizedBox(height: 10),
                ] else ...[
                  AdministrationCard(
                      child: ListTile(
                    leading: const AdministrationIcon(Icons.person_outline),
                    title: Text(user.name),
                    subtitle: Text(administrationStatusLabel(status ?? '')),
                  )),
                  if (currentRestrictions?.hasError == true)
                    TextButton.icon(
                      onPressed: () =>
                          ref.invalidate(_activeAccountRestrictions(user.id)),
                      icon: const Icon(Icons.refresh),
                      label: const AppText('إعادة تحميل حالة الحساب'),
                    ),
                  if (canRestrict)
                    for (final kind in const [
                      'publication',
                      'account_temporary',
                      'permanent'
                    ])
                      _actionCard(user, kind, active),
                  Wrap(
                    spacing: 10,
                    runSpacing: 4,
                    children: [
                      if (actor?.hasPermission('audit.view') == true &&
                          executive)
                        OutlinedButton.icon(
                          onPressed: () => Navigator.of(context).push<void>(
                            MaterialPageRoute(
                                builder: (_) =>
                                    ManagerAuditScreen(userId: user.id)),
                          ),
                          icon: const Icon(Icons.history),
                          label: const AppText('سجل النشاط'),
                        ),
                      if (!user.isPlatformOwner &&
                          actor?.id != user.id &&
                          actor?.hasPermission('users.manage_status') == true &&
                          status != 'active' &&
                          active != null &&
                          accountRestriction == null)
                        OutlinedButton(
                          onPressed: _saving
                              ? null
                              : () => _activateLegacyAccount(user),
                          child: const AppText('تفعيل الحساب'),
                        ),
                    ],
                  ),
                  const Padding(
                    padding: EdgeInsets.symmetric(vertical: 10),
                    child: AppSectionHeader(title: 'سجل القيود'),
                  ),
                ],
                rows.when(
                  loading: () => const Padding(
                    padding: EdgeInsets.all(28),
                    child: Center(child: CircularProgressIndicator()),
                  ),
                  error: (error, _) => AppErrorState(
                    message: friendlyApiError(error),
                    onRetry: () => ref.invalidate(_restrictions(filter)),
                  ),
                  data: (data) => data.items.isEmpty && _page == 1
                      ? user == null
                          ? const AppEmptyState(
                              title: 'لا توجد قيود مطابقة',
                              message:
                                  'تظهر هنا القيود بحسب البحث والفئة المختارة.',
                              icon: Icons.lock_open_outlined,
                            )
                          : const ListTile(
                              title: AppText('لا توجد قيود مسجلة على الحساب.'))
                      : Column(
                          crossAxisAlignment: CrossAxisAlignment.stretch,
                          children: [
                            for (final row in data.items)
                              Padding(
                                padding: const EdgeInsets.only(bottom: 9),
                                child:
                                    _restrictionCard(row, canLift: executive),
                              ),
                            AdministrationPagination(
                              page: _page,
                              hasNext: data.hasNext,
                              onChanged: (value) =>
                                  setState(() => _page = value),
                            ),
                          ],
                        ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }

  void _openHistory({int? userId}) {
    Navigator.of(context).push<void>(
      MaterialPageRoute(
          builder: (_) =>
              ManagerRestrictionsScreen(history: true, userId: userId)),
    );
  }

  Widget _actionCard(
      AccessUserSummary user, String kind, List<ManagerRestriction>? active) {
    final destructive = kind == 'permanent';
    final colors = Theme.of(context).colorScheme;
    final current = active
        ?.where((row) =>
            row.scope == (kind == 'publication' ? 'publication' : 'account'))
        .firstOrNull;
    final sameAction = current?.kind == kind ||
        (kind == 'account_temporary' && current?.kind == 'debt_payment_only');
    final title = administrationRestrictionLabels[kind]!;
    final label = sameAction
        ? 'عرض القيد الحالي'
        : switch (kind) {
            'publication' => 'إيقاف نشر إعلانات جديدة',
            'account_temporary' => 'إيقاف مؤقت',
            _ => 'حظر الحساب وإزالة الإعلانات',
          };
    final VoidCallback? action = _saving || active == null
        ? null
        : sameAction
            ? () => _details(current!, mayLift: true)
            : current == null
                ? () => _apply(user, kind)
                : null;
    return Padding(
      padding: const EdgeInsets.only(top: 11),
      child: AdministrationCard(
        child: Padding(
          padding: const EdgeInsets.all(13),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(title,
                  style: Theme.of(context).textTheme.titleMedium?.copyWith(
                        color: destructive ? colors.error : null,
                      )),
              const SizedBox(height: 4),
              AppText(
                switch (kind) {
                  'publication' => 'الإعلانات الحالية متاحة للبيع والتأجير.',
                  'account_temporary' =>
                    'تُخفى جميع إعلانات الحساب خلال مدة الإيقاف.',
                  _ => 'تُزال جميع إعلانات الحساب من السوق.',
                },
                style: Theme.of(context).textTheme.bodyMedium,
              ),
              const SizedBox(height: 10),
              if (kind == 'account_temporary')
                FilledButton(onPressed: action, child: Text(label))
              else
                OutlinedButton(
                  onPressed: action,
                  style: destructive
                      ? OutlinedButton.styleFrom(
                          foregroundColor: colors.error,
                          side: BorderSide(color: colors.error),
                        )
                      : null,
                  child: Text(label),
                ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _categorySelector() {
    const categories = {
      '': 'الكل',
      'publication': 'إيقاف النشر',
      'account': 'إيقاف الحساب',
      'permanent': 'الحظر',
    };
    final colors = Theme.of(context).colorScheme;
    return Wrap(
      alignment: WrapAlignment.spaceBetween,
      spacing: 6,
      runSpacing: 4,
      children: [
        for (final category in categories.entries)
          ChoiceChip(
            label: Text(category.value),
            selected: category.key == _category,
            showCheckmark: false,
            selectedColor: colors.primary,
            backgroundColor: colors.surface,
            labelStyle: TextStyle(
              color: category.key == _category
                  ? colors.onPrimary
                  : colors.onSurface,
              fontSize: 13,
            ),
            padding: const EdgeInsets.symmetric(horizontal: 5, vertical: 4),
            labelPadding: const EdgeInsets.symmetric(horizontal: 4),
            side: BorderSide(
                color: category.key == _category
                    ? colors.primary
                    : colors.outlineVariant),
            shape:
                RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
            onSelected: (_) => setState(() {
              _category = category.key;
              _page = 1;
            }),
          ),
      ],
    );
  }

  Widget _restrictionCard(ManagerRestriction row, {required bool canLift}) {
    final end = administrationAdenTime(row.expiresAt);
    final start = administrationAdenTime(row.createdAt);
    final lifted = administrationAdenTime(row.liftedAt);
    final amount = _remainingAmount(row);
    final payment = _paymentStatus(row);
    final label = switch (row.kind) {
      'permanent' => 'محظور',
      'account_temporary' || 'debt_payment_only' => 'إيقاف الحساب',
      _ => administrationRestrictionLabels[row.kind] ?? 'قيد على الحساب',
    };
    final color = row.active
        ? switch (row.kind) {
            'publication' => 'accent',
            'permanent' => 'error',
            _ => 'warning',
          }
        : null;
    final badge = AdministrationBadge(
      widget.user == null
          ? (row.active ? label : '$label · منتهٍ')
          : (row.active ? 'قيد قائم' : 'قيد منتهٍ'),
      tone: color,
    );
    return AdministrationCard(
      child: InkWell(
        onTap: () => _details(row, mayLift: canLift && row.active),
        child: Padding(
          padding: const EdgeInsets.all(13),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Expanded(
                      flex: 2,
                      child: Text(widget.user == null ? row.userName : label,
                          style: Theme.of(context).textTheme.titleMedium)),
                  const SizedBox(width: 5),
                  Expanded(
                      child: Align(
                          alignment: AlignmentDirectional.centerEnd,
                          child: badge)),
                  const SizedBox(width: 5),
                  const Icon(Icons.chevron_left,
                      size: 20, textDirection: TextDirection.ltr),
                ],
              ),
              if (row.reason != null) ...[
                const SizedBox(height: 5),
                Text(row.reason!, maxLines: 2, overflow: TextOverflow.ellipsis),
              ],
              if (start != null && (end == null || !row.active))
                AppText('منذ ${administrationDate(context, start)}'),
              if (row.active && (end != null || amount != null))
                AppText([
                  if (amount != null) 'المتبقي $amount',
                  if (end != null)
                    'ينتهي في ${administrationDate(context, end)}',
                ].join(' · ')),
              if (row.active && payment != null) Text(payment),
              if (lifted != null)
                AppText(row.automaticallyLifted
                    ? 'رُفع تلقائيًا بعد السداد · ${administrationDate(context, lifted, full: true)}'
                    : 'رُفع في ${administrationDate(context, lifted, full: true)}'),
              if (!row.active && lifted == null && end != null)
                AppText(
                    'انتهى في ${administrationDate(context, end, full: true)}'),
            ],
          ),
        ),
      ),
    );
  }

  Future<void> _details(ManagerRestriction row, {required bool mayLift}) async {
    final actor = ref.read(authControllerProvider).asData?.value;
    final receivableId = row.receivableId;
    final canOpenReceivable =
        receivableId != null && actor?.hasPermission('finance.view') == true;
    final action = await showActorDialog<String>(
      context: context,
      ref: ref,
      builder: (dialog) => AlertDialog(
        title:
            AppText(administrationRestrictionLabels[row.kind] ?? 'تفاصيل القيد'),
        content: SingleChildScrollView(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              _fact('الحساب', row.userName),
              _fact('السبب', row.reason),
              _fact('الإجراء بواسطة', row.actor),
              _fact('بدأ في', _date(row.createdAt)),
              _fact(row.active ? 'ينتهي في' : 'تاريخ انتهاء المدة',
                  _date(row.expiresAt)),
              _fact('المستحق المرتبط', row.receivableReference),
              _fact('المبلغ المتبقي', _remainingAmount(row)),
              _fact('حالة السداد', _paymentStatus(row)),
              if (canOpenReceivable)
                TextButton.icon(
                  onPressed: () => Navigator.pop(dialog, 'receivable'),
                  icon: const Icon(Icons.receipt_long_outlined),
                  label: const AppText('فتح المستحق'),
                ),
              _fact(
                  row.automaticallyLifted
                      ? 'رُفع تلقائيًا بعد السداد'
                      : 'تاريخ رفع القيد',
                  _date(row.liftedAt)),
              if (!row.automaticallyLifted) _fact('رُفع بواسطة', row.liftedBy),
              _fact('سبب رفع القيد', row.liftReason),
            ],
          ),
        ),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(dialog),
              child: const AppText('إغلاق')),
          if (widget.user == null && !widget.history)
            TextButton(
              onPressed: () => Navigator.pop(dialog, 'history'),
              child: const AppText('سجل الحساب'),
            ),
          if (mayLift && !_saving)
            FilledButton(
                onPressed: () => Navigator.pop(dialog, 'lift'),
                child: const AppText('رفع القيد')),
        ],
      ),
    );
    if (!mounted) return;
    if (action == 'history') {
      _openHistory(userId: row.userId);
      return;
    }
    if (action == 'receivable' && receivableId != null && actor != null) {
      final scope = ref.read(accountRequestScopeProvider);
      await Navigator.of(context).push<void>(MaterialPageRoute(
        builder: (_) => ActorBoundPage(
          title: 'متابعة المستحق',
          actorId: actor.id,
          requestScope: scope,
          builder: (_) => ReceivableFollowUpScreen(receivableId: receivableId),
        ),
      ));
      if (mounted && scope.isCurrent) _refreshRestrictions();
      return;
    }
    if (action != 'lift') return;
    final reason = await showActorDialog<String>(
      context: context,
      ref: ref,
      builder: (_) => const _RestrictionReasonDialog(),
    );
    if (!mounted || reason == null) return;
    await _save(() => ref
        .read(managerAdministrationRepositoryProvider)
        .liftRestriction(row.id, reason));
  }

  String? _date(DateTime? value) {
    final date = administrationAdenTime(value);
    return date == null ? null : administrationDate(context, date, full: true);
  }

  String? _remainingAmount(ManagerRestriction row) =>
      row.remainingAmount != null && row.currency != null
          ? moneyLabel(row.remainingAmount!, row.currency!)
          : null;

  String? _paymentStatus(ManagerRestriction row) =>
      switch (row.receivableStatus) {
        'paid' => 'تم السداد',
        'disputed' => 'المستحق محل نزاع',
        _ when row.receivableAwaitingReview => 'إيصال قيد المراجعة',
        'under_review' => 'إيصال قيد المراجعة',
        _ when row.receivablePartiallyPaid => 'تم سداد جزء من المستحق',
        'partially_paid' => 'تم سداد جزء من المستحق',
        'open' => 'بانتظار السداد',
        'overdue' => 'متأخر السداد',
        _ => row.automaticallyLifted ? 'تم السداد' : null,
      };

  Widget _fact(String title, String? value) => value == null
      ? const SizedBox.shrink()
      : Padding(
          padding: const EdgeInsets.only(bottom: 10),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(title, style: Theme.of(context).textTheme.labelMedium),
              Text(value),
            ],
          ),
        );

  Future<void> _apply(AccessUserSummary user, String kind) async {
    final draft = await showActorDialog<_RestrictionDraft>(
      context: context,
      ref: ref,
      builder: (_) => _ApplyRestrictionDialog(
        userId: user.id,
        kind: kind,
        canLinkPayment: kind == 'publication' ||
            (_status ?? user.accountStatus) == 'active',
      ),
    );
    if (!mounted || draft == null) return;
    await _save(() =>
        ref.read(managerAdministrationRepositoryProvider).applyRestriction(
              user.id,
              kind: draft.kind,
              reason: draft.reason,
              durationDays: draft.days,
              receivableId: draft.receivableId,
            ));
  }

  Future<void> _activateLegacyAccount(AccessUserSummary user) async {
    final confirm = await showActorDialog<bool>(
      context: context,
      ref: ref,
      builder: (dialog) => AlertDialog(
        title: const AppText('تفعيل الحساب'),
        content: AppText('تفعيل حساب ${user.name}؟', english: 'Activate account ${user.name}?'),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(dialog, false),
              child: const AppText('إلغاء')),
          FilledButton(
              onPressed: () => Navigator.pop(dialog, true),
              child: const AppText('تفعيل')),
        ],
      ),
    );
    if (!mounted || confirm != true) return;
    if (await _save(() => ref
            .read(accessControlRepositoryProvider)
            .updateStatus(user.id, 'active')) &&
        mounted) {
      setState(() => _status = 'active');
    }
  }

  void _refreshRestrictions() {
    ref.invalidate(_restrictions);
    if (widget.user case final user?) {
      ref.invalidate(_activeAccountRestrictions(user.id));
    }
  }

  Future<bool> _save(Future<void> Function() operation) async {
    if (_saving) return false;
    final scope = ref.read(accountRequestScopeProvider);
    setState(() => _saving = true);
    try {
      await operation();
      if (!mounted || !scope.isCurrent) return false;
      _refreshRestrictions();
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: AppText('تم حفظ الإجراء.')),
      );
      return true;
    } catch (error) {
      if (mounted && scope.isCurrent) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(friendlyApiError(error))),
        );
      }
      return false;
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }
}

class _RestrictionReasonDialog extends StatefulWidget {
  const _RestrictionReasonDialog();

  @override
  State<_RestrictionReasonDialog> createState() =>
      _RestrictionReasonDialogState();
}

class _RestrictionReasonDialogState extends State<_RestrictionReasonDialog> {
  final _form = GlobalKey<FormState>();
  final _controller = TextEditingController();

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
        title: const AppText('رفع القيد'),
        content: Form(
          key: _form,
          child: _reasonField(_controller, 'سبب رفع القيد'),
        ),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(context),
              child: const AppText('إلغاء')),
          FilledButton(
            onPressed: () {
              if (_form.currentState!.validate()) {
                Navigator.pop(context, _controller.text.trim());
              }
            },
            child: const AppText('رفع القيد'),
          ),
        ],
      );
}

Widget _reasonField(TextEditingController controller, String label) =>
    Builder(builder: (context) => TextFormField(
      controller: controller,
      decoration: (InputDecoration(labelText: label)).localized(context),
      maxLength: 1000,
      maxLines: 3,
      validator: (value) =>
          (value ?? '').trim().length < 3 ? context.uiText('اكتب سببًا واضحًا للإجراء') : null,
    ));

typedef _RestrictionDraft = ({
  String kind,
  String reason,
  int? days,
  int? receivableId
});

final _eligibleDues =
    FutureProvider.autoDispose.family<List<ManagerRestrictionReceivable>, int>(
  (ref, userId) => ref
      .watch(managerAdministrationRepositoryProvider)
      .eligibleReceivables(userId),
);

class _ApplyRestrictionDialog extends ConsumerStatefulWidget {
  const _ApplyRestrictionDialog({
    required this.userId,
    required this.kind,
    required this.canLinkPayment,
  });

  final int userId;
  final String kind;
  final bool canLinkPayment;

  @override
  ConsumerState<_ApplyRestrictionDialog> createState() =>
      _ApplyRestrictionDialogState();
}

class _ApplyRestrictionDialogState
    extends ConsumerState<_ApplyRestrictionDialog> {
  final _form = GlobalKey<FormState>();
  final _reason = TextEditingController();
  final _duration = TextEditingController(text: '٧');
  int? _receivable;
  var _confirmed = false;

  @override
  void dispose() {
    _reason.dispose();
    _duration.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final temporary = widget.kind == 'account_temporary';
    final permanent = widget.kind == 'permanent';
    final dues = !permanent && widget.canLinkPayment
        ? ref.watch(_eligibleDues(widget.userId))
        : null;
    return AlertDialog(
      title: Text(administrationRestrictionLabels[widget.kind]!),
      content: Form(
        key: _form,
        child: SizedBox(
          width: 420,
          child: SingleChildScrollView(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (temporary)
                  TextFormField(
                    controller: _duration,
                    keyboardType: TextInputType.number,
                    decoration:
                        (const InputDecoration(labelText: 'مدة الإيقاف بالأيام')).localized(context),
                    validator: (value) {
                      final duration = _days(value ?? '');
                      return duration == null || duration < 1 || duration > 365
                          ? 'أدخل مدة بين يوم و٣٦٥ يومًا'
                          : null;
                    },
                  ),
                if (dues != null) ...[
                  const SizedBox(height: 10),
                  dues.when(
                    loading: () => const LinearProgressIndicator(),
                    error: (_, __) => TextButton.icon(
                      onPressed: () =>
                          ref.invalidate(_eligibleDues(widget.userId)),
                      icon: const Icon(Icons.refresh),
                      label: const AppText('إعادة تحميل المستحقات'),
                    ),
                    data: (items) => items.isEmpty
                        ? const SizedBox.shrink()
                        : AdministrationFilter(
                            value: _receivable ?? 0,
                            icon: Icons.receipt_long_outlined,
                            options: {
                              0: 'ربط بمستحق (اختياري)',
                              for (final due in items)
                                due.id:
                                    '${due.reference ?? 'مستحق'} · ${moneyLabel(due.remainingAmount, due.currency)}',
                            },
                            onChanged: (value) => setState(
                                () => _receivable = value == 0 ? null : value),
                          ),
                  ),
                ],
                if (_receivable != null) ...[
                  const SizedBox(height: 8),
                  AppText(temporary
                      ? 'يستطيع صاحب الحساب السداد. يُرفع القيد عند اعتماد كامل المستحق.'
                      : 'يُرفع قيد النشر عند اعتماد كامل المستحق.'),
                ],
                const SizedBox(height: 12),
                _reasonField(_reason, 'سبب القيد'),
                if (permanent)
                  CheckboxListTile(
                    contentPadding: EdgeInsets.zero,
                    title: const AppText(
                        'أؤكد الحظر الدائم وإزالة الإعلانات من السوق'),
                    value: _confirmed,
                    onChanged: (value) =>
                        setState(() => _confirmed = value == true),
                  ),
              ],
            ),
          ),
        ),
      ),
      actions: [
        TextButton(
            onPressed: () => Navigator.pop(context),
            child: const AppText('إلغاء')),
        FilledButton(
          onPressed: permanent && !_confirmed
              ? null
              : () {
                  if (!_form.currentState!.validate()) return;
                  Navigator.pop(context, (
                    kind: temporary && _receivable != null
                        ? 'debt_payment_only'
                        : widget.kind,
                    reason: _reason.text.trim(),
                    days: temporary ? _days(_duration.text) : null,
                    receivableId: _receivable,
                  ));
                },
          child: const AppText('تطبيق القيد'),
        ),
      ],
    );
  }

  int? _days(String text) {
    final normalized =
        text.trim().replaceAllMapped(RegExp('[٠-٩۰-۹]'), (match) {
      final point = match[0]!.codeUnitAt(0);
      return (point >= 0x06f0 ? point - 0x06f0 : point - 0x0660).toString();
    });
    return int.tryParse(normalized);
  }
}
