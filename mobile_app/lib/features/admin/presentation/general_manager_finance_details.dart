part of 'general_manager_finance_screens.dart';

const _financeCanvas = Color(0xFFF0F3FD);
const _financeOutline = Color(0xFFD4DCF0);
const _financeMint = Color(0xFFD1F2E8);

bool _financeDark(BuildContext context) =>
    Theme.of(context).brightness == Brightness.dark;

Color _financeBorder(BuildContext context) => _financeDark(context)
    ? Theme.of(context).colorScheme.outlineVariant
    : _financeOutline;

Color _financeAccent(BuildContext context) => _financeDark(context)
    ? Theme.of(context).colorScheme.primary
    : const Color(0xFF008477);

Color _financeSelection(BuildContext context) => _financeDark(context)
    ? Theme.of(context).colorScheme.primaryContainer
    : _financeMint;

Map<String, dynamic> _financeMap(Object? value) =>
    value is Map ? Map<String, dynamic>.from(value) : const {};

List<Map<String, dynamic>> _financeRows(Object? value) => value is List
    ? value.whereType<Map>().map(_financeMap).toList(growable: false)
    : const [];

Map<String, dynamic> _currencyTotals(Object? value,
    [Map<String, double>? fallback]) {
  return value is Map ? _financeMap(value) : fallback ?? const {};
}

String? _financeText(Object? value) {
  if (value == null) return null;
  final text = value.toString().trim();
  return text.isEmpty ? null : text;
}

num? _financeNumber(Object? value) {
  final number = value is num ? value : num.tryParse(value.toString());
  return number?.isFinite == true ? number : null;
}

String _financeMoney(Object? amount, Object? currency) =>
    _financeNumber(amount) == null
        ? '—'
        : moneyLabel(amount!, currency?.toString() ?? 'YER');

String _financeFormattedAmount(Object? amount) =>
    _financeNumber(amount) == null ? '—' : formatMoneyAmount(amount!);

String _financeJoin(Iterable<Object?> parts) =>
    parts.map(_financeText).whereType<String>().join(' · ');

String? _financeDate(Object? value) {
  final date = DateTime.tryParse(value.toString())?.toLocal();
  if (date == null) return null;
  const months = [
    'يناير',
    'فبراير',
    'مارس',
    'أبريل',
    'مايو',
    'يونيو',
    'يوليو',
    'أغسطس',
    'سبتمبر',
    'أكتوبر',
    'نوفمبر',
    'ديسمبر',
  ];
  return '${arabicDigits(date.day.toString())} ${months[date.month - 1]}';
}

String? _financeFullDate(BuildContext context, Object? value) {
  final date = DateTime.tryParse(value.toString())?.toLocal();
  if (date == null) return null;
  final time = MaterialLocalizations.of(context)
      .formatTimeOfDay(TimeOfDay.fromDateTime(date));
  return '${_financeDate(value)} ${arabicDigits(date.year.toString())} · ${arabicDigits(time)}';
}

String _debtorLabel(Map<String, dynamic> row) => switch (row['debtor_role']) {
      'buyer' => 'مشتري',
      'renter' => 'مستأجر',
      _ => 'دلال',
    };

String _receivableState(Map<String, dynamic> row) {
  if (row['awaiting_review'] == true) return 'under_review';
  final dueAt = DateTime.tryParse(row['due_at'].toString());
  if (row['status'] == 'open' &&
      dueAt != null &&
      dueAt.isBefore(DateTime.now())) {
    return 'overdue';
  }
  return _financeText(row['status']) ?? 'open';
}

String _paymentLabel(Object? value) => switch (value) {
      'proof_submitted' || 'under_review' => _paymentStates['under_review']!,
      'confirmed' ||
      'correction_required' ||
      'rejected' =>
        _paymentStates[value]!,
      'cancelled' => 'دفعة ملغاة',
      _ => 'بانتظار إرسال الإيصال',
    };

_FinanceTone _paymentTone(Object? value) => switch (value) {
      'confirmed' => _FinanceTone.success,
      'correction_required' ||
      'proof_submitted' ||
      'under_review' =>
        _FinanceTone.warning,
      'rejected' => _FinanceTone.danger,
      _ => _FinanceTone.neutral,
    };

String? _rentFrequency(Map<String, dynamic> row) {
  if (row['transaction_type'] != 'rent') return null;
  return switch (row['rent_frequency'] ?? row['rental_period']) {
    'yearly' || 'annual' => 'سنويًا',
    'weekly' => 'أسبوعيًا',
    'daily' => 'يوميًا',
    _ => 'شهريًا',
  };
}

String _auditAction(Object? action) => switch (action) {
      'finance.payment_created' => 'أُنشئ طلب دفع',
      'finance.payment_method_changed' ||
      'finance.payment_method_updated' =>
        'عُدّلت طريقة دفع',
      'finance.payment_proof_submitted' => 'رُفع إثبات دفع',
      'finance.payment_reviewed' => 'رُوجعت دفعة',
      'finance.receivable_followup_assigned' => 'أُسندت متابعة مستحق',
      'finance.receivable_followup_reassigned' => 'أعيد إسناد متابعة مستحق',
      'finance.receivable_conversation_opened' => 'فُتحت محادثة لمتابعة مستحق',
      'finance.direct_payment_confirm' => 'أُكّد السداد المباشر',
      'finance.direct_payment_dispute' => 'سُجّل اعتراض على السداد المباشر',
      'listing.sai_attested' => 'أُقرّت شروط السعي',
      'listing.financial_config_updated' => 'عُدّلت إعدادات سعي الإعلان',
      'support_task.payment_assigned' => 'أُسندت مراجعة سداد',
      'support_task.payment_claimed' => 'استُلمت مراجعة سداد',
      'support_task.payment_released' => 'أعيدت مراجعة السداد إلى الوارد',
      _ => 'إجراء مالي',
    };

IconData _auditIcon(Map<String, dynamic> row, _FinancialAuditTab tab) =>
    switch (row['action']) {
      'finance.payment_reviewed' => Icons.fact_check_outlined,
      'finance.payment_proof_submitted' => Icons.receipt_long_outlined,
      'finance.receivable_followup_assigned' => Icons.assignment_ind_outlined,
      _ => tab.icon,
    };

String _auditTitle(Map<String, dynamic> row, _FinancialAuditTab tab) =>
    switch (tab) {
      _FinancialAuditTab.holds =>
        row['released_at'] == null ? 'قيد مالي نشط' : 'قيد مالي مرفوع',
      _FinancialAuditTab.refunds =>
        'استرداد ${_financeMoney(row['amount'], row['currency'])}',
      _FinancialAuditTab.disputes => row['post_erasure'] == true
          ? 'اعتراض مستحق بعد حذف الحساب'
          : 'نزاع مالي',
      _FinancialAuditTab.log => _auditAction(row['action']),
    };

String? _auditActor(Map<String, dynamic> row, _FinancialAuditTab tab) =>
    switch (tab) {
      _FinancialAuditTab.holds => _financeText(row['advertiser_name']),
      _FinancialAuditTab.refunds => _financeText(row['beneficiary_name']),
      _FinancialAuditTab.disputes => _financeText(row['opened_by_name']),
      _FinancialAuditTab.log => _financeText(row['actor_name']) ?? 'النظام',
    };

String? _auditStatus(Object? status) => switch (status) {
      'open' => 'مفتوح',
      'pending' => 'قيد المراجعة',
      'completed' || 'confirmed' || 'succeeded' || 'refunded' => 'مؤكد',
      'approved' => 'مقبول',
      'rejected' => 'مرفوض',
      'cancelled' => 'ملغى',
      'resolved' || 'closed' => 'مغلق',
      _ => null,
    };

class _DealDetails extends StatelessWidget {
  const _DealDetails(this.row);

  final Map<String, dynamic> row;

  @override
  Widget build(BuildContext context) {
    final currency = _financeText(row['currency']);
    final originalCurrency = _financeText(row['listing_currency']);
    final original = _financeNumber(row['listing_price']);
    final actual = _financeNumber(row['base_amount']);
    final difference = original != null &&
            actual != null &&
            currency != null &&
            originalCurrency?.toUpperCase() == currency.toUpperCase()
        ? actual - original
        : null;
    final cadence = _rentFrequency(row);
    final id = int.tryParse(row['receivable_id'].toString());
    return _FinanceScaffold(
      title: 'تفاصيل الصفقة',
      body: _FinanceList(children: [
        _FinanceCard(
            child: Padding(
          padding: const EdgeInsets.all(14),
          child:
              Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Text(_financeText(row['property_title']) ?? 'صفقة عقارية',
                style: Theme.of(context)
                    .textTheme
                    .titleLarge
                    ?.copyWith(fontWeight: FontWeight.w800)),
            const SizedBox(height: 4),
            Text(
                _financeJoin([
                  _transactionTypes[row['transaction_type']],
                  row['governorate_name'],
                  _financeDate(row['frozen_at']),
                ]),
                style: Theme.of(context).textTheme.bodyMedium),
          ]),
        )),
        _FinanceCard(
            child: Column(children: [
          _FinanceValue(
            'سعر العرض عند تسجيل الصفقة',
            original != null && originalCurrency != null
                ? _priceCaption(row['listing_price'], originalCurrency, cadence)
                : 'غير مسجّل',
            prominent: true,
          ),
          const _FinanceDivider(),
          _FinanceValue(
            'مبلغ الصفقة الذي سجّله المعلن',
            _priceCaption(row['base_amount'], currency, cadence),
            emphasis: difference != null && difference < 0,
            prominent: true,
          ),
          if (difference != null && difference != 0)
            Padding(
              padding: const EdgeInsets.fromLTRB(12, 2, 12, 14),
              child: SizedBox(
                  width: double.infinity,
                  child: _FinanceBadge(
                    '${difference < 0 ? 'أقل' : 'أعلى'} من سعر العرض بـ '
                    '${_financeMoney(difference.abs().toStringAsFixed(2), currency)}'
                    '${cadence == null ? '' : ' $cadence'}',
                    tone: _FinanceTone.warning,
                    roomy: true,
                  )),
            ),
        ])),
        if (id != null)
          _FinanceCard(
              child: InkWell(
            onTap: () => _openFinancePage<void>(context, 'متابعة المستحق',
                ReceivableFollowUpScreen(receivableId: id)),
            child: _FinanceValue(
              'مستحق المنصة',
              '${_priceCaption(row['platform_share_amount'], currency, null)} · على ${_debtorLabel(row)}',
              prominent: true,
            ),
          )),
      ]),
    );
  }

  String _priceCaption(Object? amount, String? currency, String? cadence) {
    if (currency == null || _financeNumber(amount) == null) return '—';
    return '${_financeFormattedAmount(amount)}\n'
        '${[currencyLabel(currency), if (cadence != null) cadence].join(' ')}';
  }
}

class _PaymentDetails extends StatelessWidget {
  const _PaymentDetails(this.row);
  final Map<String, dynamic> row;

  @override
  Widget build(BuildContext context) {
    final id = int.tryParse(row['receivable_id'].toString());
    final fields = <String, String?>{
      'مرجع الدفعة': _financeText(row['reference']),
      'الدافع': _financeText(row['payer_name']),
      'طريقة الدفع': _financeText(row['payment_method']),
      'تاريخ إرسال الإيصال': _financeFullDate(context, row['submitted_at']),
      'تاريخ المراجعة': _financeFullDate(context, row['reviewed_at']),
      'تاريخ التأكيد': _financeFullDate(context, row['confirmed_at']),
    };
    return _FinanceScaffold(
      title: 'تفاصيل الدفعة',
      body: _FinanceList(children: [
        _FinanceRecord(
          title: _financeText(row['property_title']) ?? 'دفعة واردة',
          amount: _financeFormattedAmount(row['required_amount']),
          currency: row['currency']?.toString(),
          badge: _paymentLabel(row['status']),
          tone: _paymentTone(row['status']),
        ),
        _FinanceFields(fields),
        if (id != null)
          _FinanceCard(
              child: _FinanceLink(
            icon: Icons.assignment_outlined,
            title: 'متابعة المستحق',
            onTap: () => _openFinancePage<void>(context, 'متابعة المستحق',
                ReceivableFollowUpScreen(receivableId: id)),
          )),
      ]),
    );
  }
}

class _AuditDetails extends StatelessWidget {
  const _AuditDetails(this.row, this.tab);
  final Map<String, dynamic> row;
  final _FinancialAuditTab tab;

  @override
  Widget build(BuildContext context) => _FinanceScaffold(
        title: 'تفاصيل السجل المالي',
        body: _FinanceList(children: [
          _FinanceCard(
              child: _FinanceLink(
            icon: tab.icon,
            title: _auditTitle(row, tab),
            subtitle: _auditActor(row, tab),
          )),
          _FinanceFields({
            'المرجع': _financeText(row['reference'] ?? row['id']),
            'التاريخ': _financeFullDate(
                context, row['created_at'] ?? row['started_at']),
            'الحالة': _auditStatus(row['status']),
            'السبب': _financeText(row['reason']),
            'النتيجة': _financeText(row['resolution'] ?? row['release_reason']),
            'تاريخ الإغلاق': _financeFullDate(context,
                row['resolved_at'] ?? row['released_at'] ?? row['refunded_at']),
          }),
          if (tab == _FinancialAuditTab.disputes && row['can_resolve'] == true && row['id'] is int)
            _PostErasureResolutionForm(disputeId: row['id'] as int),
        ]),
      );
}

class _PostErasureResolutionForm extends ConsumerStatefulWidget {
  const _PostErasureResolutionForm({required this.disputeId});

  final int disputeId;

  @override
  ConsumerState<_PostErasureResolutionForm> createState() => _PostErasureResolutionFormState();
}

class _PostErasureResolutionFormState extends ConsumerState<_PostErasureResolutionForm> {
  final _form = GlobalKey<FormState>();
  final _resolution = TextEditingController();
  late final AccountRequestScope _scope = ref.read(accountRequestScopeProvider);
  String? _decision;
  String? _error;
  bool _saving = false;

  @override
  void dispose() {
    _resolution.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    if (_saving || !_scope.isCurrent || !_form.currentState!.validate()) return;
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      await ref.read(financialRepositoryProvider).resolvePostErasureDispute(
        widget.disputeId,
        decision: _decision!,
        resolution: _resolution.text.trim(),
      );
      if (mounted && _scope.isCurrent) Navigator.pop(context, true);
    } catch (error) {
      if (!mounted || !_scope.isCurrent) return;
      setState(() {
        _saving = false;
        _error = friendlyApiError(error);
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    ref.watch(accountRequestScopeProvider);
    if (!_scope.isCurrent) return const SizedBox.shrink();
    return _FinanceCard(child: Form(
      key: _form,
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        DropdownButtonFormField<String>(
          decoration: const InputDecoration(labelText: 'قرار الاعتراض'),
          items: const [
            DropdownMenuItem(value: 'resolved', child: Text('تمت المعالجة')),
            DropdownMenuItem(value: 'dismissed', child: Text('رفض الاعتراض')),
          ],
          onChanged: _saving ? null : (value) => _decision = value,
          validator: (value) => value == null ? 'اختر قرارًا' : null,
        ),
        TextFormField(
          controller: _resolution,
          enabled: !_saving,
          maxLength: 1000,
          maxLines: 3,
          decoration: const InputDecoration(labelText: 'نتيجة المراجعة'),
          validator: (value) => (value?.trim().length ?? 0) < 3 ? 'اكتب نتيجة المراجعة' : null,
        ),
        if (_error != null) Text(_error!),
        FilledButton(onPressed: _saving ? null : _save, child: const Text('سجّل قرار الاعتراض')),
      ]),
    ));
  }
}

class _FinanceFields extends StatelessWidget {
  const _FinanceFields(this.fields);
  final Map<String, String?> fields;

  @override
  Widget build(BuildContext context) {
    final entries =
        fields.entries.where((entry) => entry.value != null).toList();
    if (entries.isEmpty) return const SizedBox.shrink();
    return _FinanceCard(
        child: Column(children: [
      for (final entry in entries) ...[
        if (entry != entries.first) const _FinanceDivider(),
        _FinanceValue(entry.key, entry.value!),
      ],
    ]));
  }
}

class _FinanceScaffold extends StatelessWidget {
  const _FinanceScaffold(
      {required this.title,
      required this.body,
      this.root = false,
      this.indicator = true,
      this.bottom});
  final String title;
  final Widget body;
  final bool root;
  final bool indicator;
  final Widget? bottom;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        backgroundColor: _financeDark(context)
            ? theme.scaffoldBackgroundColor
            : _financeCanvas,
        appBar: AppBar(
          centerTitle: !root,
          title: Text(title,
              style: theme.textTheme.titleLarge
                  ?.copyWith(fontWeight: FontWeight.w800)),
          bottom: !root && indicator
              ? PreferredSize(
                  preferredSize: const Size.fromHeight(9),
                  child: Padding(
                    padding: const EdgeInsets.only(bottom: 7),
                    child: _FinanceHandle(color: _financeBorder(context)),
                  ),
                )
              : null,
        ),
        body: SafeArea(top: false, child: body),
        bottomNavigationBar: bottom,
      ),
    );
  }
}

class _FinanceHandle extends StatelessWidget {
  const _FinanceHandle({required this.color});
  final Color color;

  @override
  Widget build(BuildContext context) => Container(
        width: 41,
        height: 4,
        decoration:
            BoxDecoration(color: color, borderRadius: BorderRadius.circular(2)),
      );
}

class _FinanceList extends StatelessWidget {
  const _FinanceList({required this.children});
  final List<Widget> children;

  @override
  Widget build(BuildContext context) => ListView.separated(
        keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 20),
        itemCount: children.length,
        itemBuilder: (_, index) => children[index],
        separatorBuilder: (_, __) => const SizedBox(height: 10),
      );
}

class _FinanceCard extends StatelessWidget {
  const _FinanceCard({required this.child, this.emphasis = false});
  final Widget child;
  final bool emphasis;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Material(
      color: emphasis ? _financeSelection(context) : theme.colorScheme.surface,
      clipBehavior: Clip.antiAlias,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(13),
        side: BorderSide(
            color: emphasis
                ? _financeAccent(context).withValues(alpha: .18)
                : _financeBorder(context)),
      ),
      child: child,
    );
  }
}

class _FinanceHeading extends StatelessWidget {
  const _FinanceHeading(this.title, {this.action});
  final String title;
  final Widget? action;

  @override
  Widget build(BuildContext context) => Row(children: [
        Expanded(
            child: Text(title,
                style: Theme.of(context).textTheme.titleLarge?.copyWith(
                      fontWeight: FontWeight.w800,
                    ))),
        if (action != null) ...[
          const SizedBox(width: 6),
          Flexible(child: action!),
        ],
      ]);
}

class _FinanceLink extends StatelessWidget {
  const _FinanceLink(
      {required this.icon,
      required this.title,
      this.subtitle,
      this.onTap,
      this.end});
  final IconData icon;
  final String title;
  final String? subtitle;
  final VoidCallback? onTap;
  final Widget? end;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return InkWell(
      onTap: onTap,
      child: ConstrainedBox(
        constraints: const BoxConstraints(minHeight: 54),
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 11),
          child: Row(children: [
            Icon(icon, color: _financeAccent(context), size: 25),
            const SizedBox(width: 11),
            Expanded(
                child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                  Text(title,
                      style: theme.textTheme.titleMedium
                          ?.copyWith(fontWeight: FontWeight.w700)),
                  if (subtitle?.isNotEmpty == true)
                    Text(subtitle!,
                        style: theme.textTheme.bodySmall?.copyWith(
                          color: theme.colorScheme.onSurfaceVariant,
                        )),
                ])),
            if (end != null) ...[const SizedBox(width: 8), end!],
            if (onTap != null) ...[
              const SizedBox(width: 4),
              Icon(Icons.chevron_left,
                  size: 21, color: theme.colorScheme.onSurfaceVariant),
            ],
          ]),
        ),
      ),
    );
  }
}

class _FinanceDivider extends StatelessWidget {
  const _FinanceDivider();

  @override
  Widget build(BuildContext context) => Divider(
      height: 1, indent: 14, endIndent: 14, color: _financeBorder(context));
}

class _FinanceFilter extends StatelessWidget {
  const _FinanceFilter(
      {required this.label, required this.icon, required this.onTap});
  final String label;
  final IconData icon;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) => _FinanceCard(
        child: InkWell(
          onTap: onTap,
          child: ConstrainedBox(
            constraints: const BoxConstraints(minHeight: 46),
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 11, vertical: 9),
              child: Row(
                  mainAxisAlignment: icon == Icons.expand_more
                      ? MainAxisAlignment.spaceBetween
                      : MainAxisAlignment.center,
                  children: [
                    if (icon != Icons.expand_more) ...[
                      Icon(icon, size: 20, color: _financeAccent(context)),
                      const SizedBox(width: 7),
                    ],
                    Flexible(
                        child: Text(
                      label,
                      textAlign: TextAlign.center,
                      style: Theme.of(context)
                          .textTheme
                          .bodyMedium
                          ?.copyWith(fontWeight: FontWeight.w600),
                    )),
                    if (icon == Icons.expand_more) ...[
                      const SizedBox(width: 7),
                      Icon(icon, size: 20, color: _financeAccent(context)),
                    ],
                  ]),
            ),
          ),
        ),
      );
}

Widget _filterRow(List<Widget> children) => IntrinsicHeight(
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          for (var index = 0; index < children.length; index++) ...[
            if (index != 0) const SizedBox(width: 8),
            Expanded(child: children[index]),
          ],
        ],
      ),
    );

class _BalanceTile extends StatelessWidget {
  const _BalanceTile(
      {required this.title,
      required this.balances,
      this.caption,
      this.emphasis = false,
      this.inlineCurrency = false});
  final String title;
  final Map<String, dynamic> balances;
  final String? caption;
  final bool emphasis;
  final bool inlineCurrency;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final amounts = balances.isEmpty ? const {'YER': 0} : balances;
    return _FinanceCard(
      emphasis: emphasis,
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: 12, horizontal: 8),
        child: Column(mainAxisAlignment: MainAxisAlignment.center, children: [
          Text(title,
              textAlign: TextAlign.center,
              style: theme.textTheme.titleSmall
                  ?.copyWith(fontWeight: FontWeight.w700)),
          for (final entry in amounts.entries) ...[
            const SizedBox(height: 4),
            Text(
              inlineCurrency
                  ? '${_financeFormattedAmount(entry.value)} '
                      '${entry.key == 'YER' ? 'ريال يمني' : currencyLabel(entry.key)}'
                  : _financeFormattedAmount(entry.value),
              textAlign: TextAlign.center,
              style: theme.textTheme.headlineSmall?.copyWith(
                fontWeight: FontWeight.w800,
                color: emphasis
                    ? _financeAccent(context)
                    : theme.colorScheme.onSurface,
              ),
            ),
            if (!inlineCurrency)
              Text(currencyLabel(entry.key),
                  textAlign: TextAlign.center,
                  style: theme.textTheme.bodySmall
                      ?.copyWith(color: theme.colorScheme.onSurfaceVariant)),
          ],
          if (caption != null) ...[
            const SizedBox(height: 2),
            Text(caption!,
                textAlign: TextAlign.center, style: theme.textTheme.bodySmall),
          ],
        ]),
      ),
    );
  }
}

class _FinanceValue extends StatelessWidget {
  const _FinanceValue(this.title, this.value,
      {this.icon, this.emphasis = false, this.prominent = false});
  final String title;
  final String value;
  final IconData? icon;
  final bool emphasis;
  final bool prominent;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 13),
        child: Row(children: [
          if (icon != null) ...[
            Icon(icon, color: _financeAccent(context), size: 22),
            const SizedBox(width: 7),
          ],
          Expanded(
              flex: 3,
              child:
                  Text(title, style: Theme.of(context).textTheme.titleSmall)),
          const SizedBox(width: 8),
          Expanded(
              flex: 2,
              child: Text(
                value,
                textAlign: TextAlign.end,
                style: (prominent
                        ? Theme.of(context).textTheme.titleMedium
                        : Theme.of(context).textTheme.bodyMedium)
                    ?.copyWith(
                        fontWeight: FontWeight.w700,
                        color: emphasis ? _financeAccent(context) : null),
              )),
        ]),
      );
}

enum _FinanceTone { neutral, success, warning, danger }

class _FinanceBadge extends StatelessWidget {
  const _FinanceBadge(this.label,
      {this.tone = _FinanceTone.neutral, this.roomy = false});
  final String label;
  final _FinanceTone tone;
  final bool roomy;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final colors = switch (tone) {
      _FinanceTone.neutral => (
          scheme.surfaceContainerHighest,
          scheme.onSurfaceVariant
        ),
      _FinanceTone.success => (
          _financeSelection(context),
          _financeAccent(context)
        ),
      _FinanceTone.warning => _financeDark(context)
          ? (const Color(0xFF503705), const Color(0xFFFFDA9A))
          : (const Color(0xFFFFEDCC), const Color(0xFF834900)),
      _FinanceTone.danger => (scheme.errorContainer, scheme.onErrorContainer),
    };
    return DecoratedBox(
      decoration: BoxDecoration(
          color: colors.$1, borderRadius: BorderRadius.circular(9)),
      child: Padding(
        padding: EdgeInsets.symmetric(horizontal: 8, vertical: roomy ? 8 : 3),
        child: Text(
          label,
          textAlign: TextAlign.center,
          style: Theme.of(context).textTheme.labelSmall?.copyWith(
                color: colors.$2,
                fontWeight: FontWeight.w700,
              ),
        ),
      ),
    );
  }
}

class _FinanceRecord extends StatelessWidget {
  const _FinanceRecord(
      {required this.title,
      required this.amount,
      this.subtitle,
      this.currency,
      this.badge,
      this.tone = _FinanceTone.neutral,
      this.onTap});
  final String title;
  final String amount;
  final String? currency;
  final String? subtitle;
  final String? badge;
  final _FinanceTone tone;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return _FinanceCard(
        child: InkWell(
      onTap: onTap,
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 13),
        child: Row(children: [
          Expanded(
              flex: 3,
              child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(title,
                        style: theme.textTheme.titleMedium
                            ?.copyWith(fontWeight: FontWeight.w800)),
                    if (subtitle?.isNotEmpty == true) ...[
                      const SizedBox(height: 4),
                      Text(subtitle!,
                          style: theme.textTheme.bodySmall?.copyWith(
                            color: theme.colorScheme.onSurfaceVariant,
                          )),
                    ],
                  ])),
          const SizedBox(width: 10),
          Expanded(
              flex: 2,
              child: Column(children: [
                Text(amount,
                    textAlign: TextAlign.center,
                    style: theme.textTheme.titleLarge
                        ?.copyWith(fontWeight: FontWeight.w800)),
                if (currency != null)
                  Text(currencyLabel(currency!),
                      textAlign: TextAlign.center,
                      style: theme.textTheme.bodySmall?.copyWith(
                          color: theme.colorScheme.onSurfaceVariant)),
                if (badge != null) ...[
                  const SizedBox(height: 5),
                  _FinanceBadge(badge!, tone: tone),
                ],
              ])),
          if (onTap != null) ...[
            const SizedBox(width: 3),
            Icon(Icons.chevron_left,
                size: 19, color: theme.colorScheme.onSurfaceVariant),
          ],
        ]),
      ),
    ));
  }
}

class _FinanceSegments extends StatelessWidget {
  const _FinanceSegments(
      {required this.options,
      required this.selected,
      required this.onSelect,
      this.detached = false});
  final Map<String, String> options;
  final String selected;
  final ValueChanged<String> onSelect;
  final bool detached;

  @override
  Widget build(BuildContext context) {
    if (detached) {
      return _filterRow([
        for (final entry in options.entries)
          _FinanceCard(child: _segment(context, entry)),
      ]);
    }
    return _FinanceCard(
        child: Padding(
      padding: const EdgeInsets.all(4),
      child: Row(children: [
        for (final entry in options.entries)
          Expanded(child: _segment(context, entry)),
      ]),
    ));
  }

  Widget _segment(BuildContext context, MapEntry<String, String> entry) {
    final active = entry.key == selected;
    final strong = detached && !_financeDark(context);
    return Semantics(
      selected: active,
      button: true,
      child: InkWell(
        borderRadius: BorderRadius.circular(9),
        onTap: active ? null : () => onSelect(entry.key),
        child: Ink(
          decoration: BoxDecoration(
            color: active
                ? (strong
                    ? _financeAccent(context)
                    : _financeSelection(context))
                : null,
            borderRadius: BorderRadius.circular(9),
          ),
          child: ConstrainedBox(
            constraints: const BoxConstraints(minHeight: 40),
            child: Center(
                child: Text(
              entry.value,
              textAlign: TextAlign.center,
              style: TextStyle(
                fontWeight: FontWeight.w700,
                color: active
                    ? (strong ? Colors.white : _financeAccent(context))
                    : null,
              ),
            )),
          ),
        ),
      ),
    );
  }
}

class _FinanceChoices<T extends Object> extends StatelessWidget {
  const _FinanceChoices(
      {required this.title, required this.current, required this.choices});
  final String title;
  final T current;
  final Map<T, String> choices;

  @override
  Widget build(BuildContext context) => Directionality(
        textDirection: TextDirection.rtl,
        child: SafeArea(
          child: ListView(
            shrinkWrap: true,
            padding: const EdgeInsets.fromLTRB(12, 0, 12, 8),
            children: [
              Padding(
                padding:
                    const EdgeInsets.symmetric(horizontal: 12, vertical: 12),
                child: _FinanceHeading(title),
              ),
              _FinanceCard(
                  child: Column(children: [
                for (final entry in choices.entries) ...[
                  if (entry.key != choices.keys.first) const _FinanceDivider(),
                  ListTile(
                    title: Text(entry.value),
                    selected: entry.key == current,
                    trailing: entry.key == current
                        ? Icon(Icons.check_circle,
                            color: _financeAccent(context))
                        : const Icon(Icons.radio_button_unchecked),
                    onTap: () => Navigator.pop(context, entry.key),
                  ),
                ],
              ])),
            ],
          ),
        ),
      );
}

class _FinanceEmpty extends StatelessWidget {
  const _FinanceEmpty(this.text);
  final String text;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.symmetric(vertical: 34, horizontal: 12),
        child: Column(children: [
          Icon(Icons.inbox_outlined,
              size: 34, color: Theme.of(context).colorScheme.onSurfaceVariant),
          const SizedBox(height: 10),
          Text(text, textAlign: TextAlign.center),
        ]),
      );
}
