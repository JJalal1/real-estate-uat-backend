part of 'general_manager_finance_screens.dart';

class GeneralManagerFinanceWorkspaceScreen extends StatelessWidget {
  const GeneralManagerFinanceWorkspaceScreen({
    this.receivableId,
    this.governorateId,
    super.key,
  });

  final int? receivableId;
  final int? governorateId;

  @override
  Widget build(BuildContext context) {
    final id = receivableId;
    if (id != null) return ReceivableFollowUpScreen(receivableId: id);
    return _FinanceWorkspace(
        section: _FinanceSection.home, governorateId: governorateId);
  }
}

class ManagerReceivablesScreen extends StatelessWidget {
  const ManagerReceivablesScreen({this.governorateId, super.key});

  final int? governorateId;

  @override
  Widget build(BuildContext context) => _FinanceWorkspace(
        section: _FinanceSection.receivables,
        governorateId: governorateId,
      );
}

Future<void> openManagerReceivables(BuildContext context,
        {int? governorateId}) =>
    _openFinancePage(context, 'متابعة المستحقات',
        ManagerReceivablesScreen(governorateId: governorateId));

Future<T?> _openFinancePage<T>(
    BuildContext context, String title, Widget page) {
  final scope = ProviderScope.containerOf(context, listen: false)
      .read(accountRequestScopeProvider);
  if (!scope.isCurrent) return Future.value();
  return Navigator.of(context).push<T>(MaterialPageRoute(
    builder: (_) => ActorBoundPage(
      title: title,
      requestScope: scope,
      builder: (_) => page,
    ),
  ));
}

enum _FinanceSection {
  home('المالية'),
  summary('تفاصيل الملخص'),
  receivables('متابعة المستحقات'),
  deals('الصفقات والمعاملات'),
  payments('المدفوعات الواردة'),
  audit('التدقيق المالي');

  const _FinanceSection(this.title);
  final String title;
}

const _periods = {
  'day': 'اليوم',
  '7d': 'آخر ٧ أيام',
  '30d': 'آخر ٣٠ يومًا',
  'all': 'كل الفترات',
};

const _transactionTypes = {'all': 'الكل', 'sale': 'بيع', 'rent': 'إيجار'};
const _advertiserTypes = {
  'all': 'كل أنواع المعلنين',
  'owner': 'مالك',
  'broker': 'دلال',
  'office': 'مكتب'
};
const _debtorGroups = {
  'all': 'الكل',
  'broker': 'الدلالون',
  'user': 'المستخدمون'
};

const _receivableStates = {
  'all': 'كل الحالات',
  'open': 'بانتظار السداد',
  'under_review': 'إيصال قيد المراجعة',
  'overdue': 'متأخر',
  'disputed': 'متنازع عليه',
};

const _paymentStates = {
  'all': 'كل الحالات',
  'under_review': 'إيصال قيد المراجعة',
  'confirmed': 'دفعة مؤكدة',
  'correction_required': 'إيصال يحتاج تصحيح',
  'rejected': 'إيصال مرفوض',
};

enum _FinancialAuditTab {
  holds('القيود المالية', Icons.layers_outlined),
  refunds('الاستردادات', Icons.undo),
  disputes('النزاعات', Icons.balance_outlined),
  log('سجل التدقيق', Icons.find_in_page_outlined);

  const _FinancialAuditTab(this.title, this.icon);
  final String title;
  final IconData icon;

  String get dataKey => this == log ? 'audit_log' : name;
}

class _FinanceWorkspace extends ConsumerStatefulWidget {
  const _FinanceWorkspace({
    required this.section,
    this.governorateId,
    this.period = '7d',
  });

  final _FinanceSection section;
  final int? governorateId;
  final String period;

  @override
  ConsumerState<_FinanceWorkspace> createState() => _FinanceWorkspaceState();
}

class _FinanceWorkspaceState extends ConsumerState<_FinanceWorkspace> {
  late final AccountRequestScope _scope;
  late String _period;
  late int? _governorateId;
  String _transaction = 'all';
  String _advertiser = 'all';
  String _property = 'all';
  String _paymentStatus = 'all';
  String _receivableStatus = 'all';
  String _debtor = 'all';
  String? _currency;
  _FinancialAuditTab _audit = _FinancialAuditTab.log;
  Map<String, dynamic>? _data;
  List<GovernorateModel> _governorates = const [];
  String? _error;
  bool _loading = true;
  int _revision = 0;

  @override
  void initState() {
    super.initState();
    _scope = ref.read(accountRequestScopeProvider);
    _period = widget.period;
    _governorateId = widget.governorateId;
    Future.microtask(_load);
    if (widget.section == _FinanceSection.home ||
        widget.section == _FinanceSection.summary ||
        widget.section == _FinanceSection.deals ||
        (widget.section == _FinanceSection.receivables &&
            _governorateId != null)) {
      Future.microtask(_loadGovernorates);
    }
  }

  Future<void> _loadGovernorates() async {
    if (!mounted || !_scope.isCurrent) return;
    try {
      final governorates =
          await ref.read(regionRepositoryProvider).governorates();
      if (mounted && _scope.isCurrent) {
        setState(() => _governorates = governorates);
      }
    } catch (_) {
      // The finance list remains available if the region catalog is offline.
    }
  }

  Future<void> _load() async {
    if (!mounted || !_scope.isCurrent) return;
    final revision = ++_revision;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final data = await ref.read(financialRepositoryProvider).adminWorkspace(
            period:
                widget.section == _FinanceSection.receivables ? 'all' : _period,
            transactionType: _transaction == 'all' ? null : _transaction,
            advertiserType: _advertiser == 'all' ? null : _advertiser,
            governorateId: _governorateId,
            propertyType: _property == 'all' ? null : _property,
            paymentStatus: widget.section == _FinanceSection.payments
                ? _paymentStatus
                : null,
            debtorGroup: _debtor == 'all' ? null : _debtor,
            receivableStatus:
                _receivableStatus == 'all' ? null : _receivableStatus,
          );
      if (!mounted || !_scope.isCurrent || _revision != revision) return;
      setState(() {
        _data = data;
        _loading = false;
      });
    } catch (error) {
      if (!mounted || !_scope.isCurrent || _revision != revision) return;
      setState(() {
        _error = friendlyApiError(error);
        _loading = false;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    ref.watch(accountRequestScopeProvider);
    return _FinanceScaffold(
      title: widget.section.title,
      root: widget.section == _FinanceSection.home,
      indicator: widget.section != _FinanceSection.summary &&
          widget.section != _FinanceSection.receivables,
      body: !_scope.isCurrent
          ? const Center(child: AppText('أعد فتح الصفحة من حسابك الحالي.'))
          : _loading
              ? const Center(child: CircularProgressIndicator())
              : _error != null
                  ? _FinanceError(message: _error!, retry: _load)
                  : RefreshIndicator(
                      onRefresh: _load,
                      child: _FinanceList(children: _content()),
                    ),
    );
  }

  List<Widget> _content() {
    final data = _data ?? const <String, dynamic>{};
    final summary = _financeMap(data['summary']);
    final collection = _financeMap(data['collection']);
    return switch (widget.section) {
      _FinanceSection.home => _home(summary, collection),
      _FinanceSection.summary => _summary(summary),
      _FinanceSection.receivables => _receivables(collection),
      _FinanceSection.deals => _deals(_financeRows(data['deals'])),
      _FinanceSection.payments => _payments(_financeRows(data['payments'])),
      _FinanceSection.audit => _auditRows(_financeRows(data[_audit.dataKey])),
    };
  }

  Future<void> _open(_FinanceSection section) async {
    final governorateId =
        section == _FinanceSection.summary || section == _FinanceSection.deals
            ? _governorateId
            : null;
    await _openFinancePage<void>(
        context,
        section.title,
        _FinanceWorkspace(
          section: section,
          governorateId: governorateId,
          period: _period,
        ));
  }

  List<Widget> _home(
          Map<String, dynamic> summary, Map<String, dynamic> collection) =>
      [
        _filterRow([_governorateFilter(), _periodFilter()]),
        _FinanceHeading(
          'ملخص المالية',
          action: TextButton(
            onPressed: () => _open(_FinanceSection.summary),
            style: TextButton.styleFrom(
                foregroundColor: _financeAccent(context),
                padding: EdgeInsets.zero),
            child: const Row(mainAxisSize: MainAxisSize.min, children: [
              Flexible(child: AppText('تفاصيل الملخص')),
              Icon(Icons.chevron_left, size: 20),
            ]),
          ),
        ),
        _filterRow([
          _BalanceTile(
            title: 'المقبوض المؤكد',
            balances: _currencyTotals(collection['confirmed_amounts'],
                financialAmounts(summary, 'confirmed_payments_amount')),
            caption: 'خلال الفترة',
          ),
          _BalanceTile(
            title: 'المستحق القائم الآن',
            balances: _currencyTotals(collection['outstanding_amounts'],
                financialAmounts(summary, 'open_receivables_amount')),
            emphasis: true,
          ),
        ]),
        _FinanceCard(
            child: _FinanceLink(
          icon: Icons.assignment_outlined,
          title: 'متابعة المستحقات',
          subtitle: 'الدلالون والمستخدمون',
          onTap: () =>
              openManagerReceivables(context, governorateId: _governorateId),
        )),
        _FinanceCard(
            child: _FinanceLink(
          icon: Icons.account_balance_wallet_outlined,
          title: 'طرق الدفع',
          subtitle: 'التفعيل وبيانات المستفيد والحدود',
          onTap: () => _openFinancePage<void>(
              context, 'طرق الدفع', const GeneralManagerPaymentMethodsScreen()),
        )),
        const _FinanceHeading('الحركة المالية'),
        _FinanceCard(
            child: Column(children: [
          _FinanceLink(
            icon: Icons.layers_outlined,
            title: _FinanceSection.deals.title,
            onTap: () => _open(_FinanceSection.deals),
          ),
          const _FinanceDivider(),
          _FinanceLink(
            icon: Icons.download_outlined,
            title: _FinanceSection.payments.title,
            onTap: () => _open(_FinanceSection.payments),
          ),
        ])),
        _FinanceCard(
            child: _FinanceLink(
          icon: Icons.find_in_page_outlined,
          title: _FinanceSection.audit.title,
          subtitle: 'القيود والاستردادات والنزاعات',
          onTap: () => _open(_FinanceSection.audit),
        )),
      ];

  List<Widget> _summary(Map<String, dynamic> summary) {
    const titles = {
      'gross_transaction_value': 'قيمة الصفقات',
      'total_sai_amount': 'إجمالي السعي',
      'platform_entitlement_amount': 'حصة المنصة',
    };
    final amounts = {
      for (final key in titles.keys) key: financialAmounts(summary, key)
    };
    final grouped = _financeMap(summary['amounts_by_currency']);
    final currencies = {
      for (final key in titles.keys) ..._financeMap(grouped[key]).keys,
      for (final item in amounts.values)
        for (final entry in item.entries)
          if (entry.value != 0) entry.key,
    };
    final currency = currencies.contains(_currency)
        ? _currency!
        : currencies.firstOrNull ?? 'YER';
    return [
      _filterRow([_governorateFilter(), _periodFilter()]),
      _filterRow([
        _choiceFilter('نوع الصفقة', Icons.swap_horiz, _transaction, {
          ..._transactionTypes,
          'all': 'نوع الصفقة',
        }, (value) {
          _transaction = value;
          _load();
        }),
        _choiceFilter('نوع المعلن', Icons.person_outline, _advertiser, {
          ..._advertiserTypes,
          'all': 'نوع المعلن',
        }, (value) {
          _advertiser = value;
          _load();
        }),
      ]),
      _FinanceHeading(
        'ملخص الفترة',
        action: InkWell(
          borderRadius: BorderRadius.circular(12),
          onTap: currencies.length < 2
              ? null
              : () => _select(
                  'العملة',
                  currency,
                  {for (final item in currencies) item: currencyLabel(item)},
                  (value) => setState(() => _currency = value)),
          child: _FinanceBadge(
              currency == 'YER' ? 'ريال يمني' : currencyLabel(currency),
              tone: _FinanceTone.success),
        ),
      ),
      _FinanceCard(
          child: Column(children: [
        for (final entry in titles.entries) ...[
          if (entry.key != titles.keys.first) const _FinanceDivider(),
          _FinanceValue(entry.value,
              formatMoneyAmount(amounts[entry.key]?[currency] ?? 0),
              prominent: true),
        ],
      ])),
      _FinanceCard(
          child: _FinanceValue(
        'إيصالات قيد المراجعة',
        arabicDigits((summary['payments_waiting_review'] ?? 0).toString()),
        icon: Icons.receipt_long_outlined,
        prominent: true,
      )),
    ];
  }

  List<Widget> _receivables(Map<String, dynamic> collection) {
    final rows = _financeRows(collection['receivables']);
    return [
      _BalanceTile(
        title: 'المستحق القائم الآن',
        balances: _currencyTotals(collection['outstanding_amounts']),
        emphasis: true,
        inlineCurrency: true,
      ),
      _filterRow([
        _BalanceTile(
            title: 'على الدلالين',
            balances:
                _currencyTotals(collection['outstanding_broker_amounts'])),
        _BalanceTile(
            title: 'على المستخدمين',
            balances: _currencyTotals(collection['outstanding_user_amounts'])),
      ]),
      _FinanceSegments(
        options: _debtorGroups,
        selected: _debtor,
        detached: true,
        onSelect: (value) {
          _debtor = value;
          _load();
        },
      ),
      if (_governorateId != null) _governorateFilter(),
      _choiceFilter(
        'حالة المستحق',
        Icons.expand_more,
        _receivableStatus,
        _receivableStates,
        (value) {
          _receivableStatus = value;
          _load();
        },
      ),
      if (rows.isEmpty)
        const _FinanceEmpty('لا توجد مستحقات قائمة ضمن هذه الفلاتر.'),
      for (final row in rows)
        _FinanceRecord(
          title: _financeText(row['property_title']) ??
              _financeText(row['reference']) ??
              'مستحق المنصة',
          subtitle: _financeJoin([row['debtor_name'], _debtorLabel(row)]),
          amount: _financeMoney(row['remaining_amount'], row['currency']),
          badge: _receivableStates[_receivableState(row)],
          tone: _receivableState(row) == 'under_review'
              ? _FinanceTone.success
              : _FinanceTone.warning,
          onTap: () => _followUp(row['id']),
        ),
    ];
  }

  Future<void> _followUp(Object? value) async {
    final id = int.tryParse(value.toString());
    if (id == null) return;
    await _openFinancePage<void>(
        context, 'متابعة المستحق', ReceivableFollowUpScreen(receivableId: id));
    if (mounted && _scope.isCurrent) await _load();
  }

  List<Widget> _deals(List<Map<String, dynamic>> rows) => [
        _filterRow([_periodFilter(), const SizedBox.shrink()]),
        _filterRow([
          _governorateFilter(),
          _choiceFilter('نوع العقار', Icons.apartment_outlined, _property, {
            'all': 'كل أنواع العقار',
            ...propertyTypeLabels,
            'floor': 'دور',
          }, (value) {
            _property = value;
            _load();
          }),
        ]),
        _FinanceSegments(
            options: _transactionTypes,
            selected: _transaction,
            onSelect: (value) {
              _transaction = value;
              _load();
            }),
        if (rows.isEmpty) const _FinanceEmpty('لا توجد صفقات ضمن هذه الفلاتر.'),
        for (final row in rows)
          _FinanceRecord(
            title: _financeText(row['property_title']) ?? 'صفقة عقارية',
            subtitle: _financeJoin([
              _transactionTypes[row['transaction_type']],
              _financeDate(row['frozen_at']),
              row['governorate_name'],
            ]),
            amount: _financeFormattedAmount(row['base_amount']),
            currency: row['currency']?.toString(),
            badge: _rentFrequency(row),
            onTap: () => _openFinancePage<void>(
                context, 'تفاصيل الصفقة', _DealDetails(row)),
          ),
      ];

  List<Widget> _payments(List<Map<String, dynamic>> rows) => [
        _filterRow([
          _choiceFilter(
              'حالة الدفعة', Icons.expand_more, _paymentStatus, _paymentStates,
              (value) {
            _paymentStatus = value;
            _load();
          }),
          _periodFilter(),
        ]),
        if (rows.isEmpty)
          const _FinanceEmpty('لا توجد إيصالات ضمن هذه الفلاتر.'),
        for (final row in rows)
          _FinanceRecord(
            title: _financeText(row['property_title']) ?? 'دفعة واردة',
            subtitle: _financeJoin([
              row['payer_name'],
              row['payment_method'],
              _financeDate(row['submitted_at'] ?? row['created_at']),
            ]),
            amount: _financeFormattedAmount(row['required_amount']),
            currency: row['currency']?.toString(),
            badge: _paymentLabel(row['status']),
            tone: _paymentTone(row['status']),
            onTap: () => _openFinancePage<void>(
                context, 'تفاصيل الدفعة', _PaymentDetails(row)),
          ),
      ];

  List<Widget> _auditRows(List<Map<String, dynamic>> rows) => [
        _filterRow([
          _auditTile(_FinancialAuditTab.holds),
          _auditTile(_FinancialAuditTab.refunds),
        ]),
        _filterRow([
          _auditTile(_FinancialAuditTab.disputes),
          _auditTile(_FinancialAuditTab.log),
        ]),
        _periodFilter(),
        if (rows.isEmpty)
          const _FinanceEmpty('لا توجد سجلات مالية خلال هذه الفترة.'),
        if (rows.isNotEmpty)
          _FinanceCard(
              child: Column(children: [
            for (final row in rows) ...[
              if (!identical(row, rows.first)) const _FinanceDivider(),
              _FinanceLink(
                icon: _auditIcon(row, _audit),
                title: _auditTitle(row, _audit),
                subtitle: _financeJoin([
                  _auditActor(row, _audit),
                  _financeDate(row['created_at'] ?? row['started_at']),
                ]),
                onTap: () async {
                  final saved = await _openFinancePage<bool>(
                    context, 'تفاصيل السجل المالي', _AuditDetails(row, _audit),
                  );
                  if (saved == true && mounted && _scope.isCurrent) await _load();
                },
              ),
            ],
          ])),
      ];

  Widget _auditTile(_FinancialAuditTab tab) => _FinanceCard(
        emphasis: _audit == tab,
        child: Semantics(
          selected: _audit == tab,
          button: true,
          child: InkWell(
            onTap: () => setState(() => _audit = tab),
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 15),
              child: Column(
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    Icon(tab.icon, size: 29, color: _financeAccent(context)),
                    const SizedBox(height: 5),
                    Text(tab.title,
                        textAlign: TextAlign.center,
                        style: TextStyle(
                          fontWeight: FontWeight.w700,
                          color: _audit == tab ? _financeAccent(context) : null,
                        )),
                  ]),
            ),
          ),
        ),
      );

  Widget _periodFilter() => _choiceFilter(
        'الفترة',
        Icons.calendar_today_outlined,
        _period,
        _periods,
        (value) {
          _period = value;
          _load();
        },
      );

  Widget _governorateFilter() {
    final items = {
      0: 'كل المحافظات',
      for (final governorate in _governorates)
        governorate.id: governorate.nameAr,
    };
    final value = _governorateId ?? 0;
    return _FinanceFilter(
      label: items[value] ?? 'المحافظة المحددة',
      icon: Icons.location_on_outlined,
      onTap: () async {
        if (_governorates.isEmpty) await _loadGovernorates();
        if (!mounted || !_scope.isCurrent) return;
        final options = {
          ...items,
          for (final governorate in _governorates)
            governorate.id: governorate.nameAr,
        };
        final selection = await showActorModalBottomSheet<int>(
          context: context,
          ref: ref,
          useSafeArea: true,
          isScrollControlled: true,
          builder: (sheet) => GovernoratePickerSheet<int>(
            options: options,
            value: value,
            onApply: (selection) => Navigator.of(sheet).pop(selection),
          ),
        );
        if (!mounted || !_scope.isCurrent || selection == null || selection == value) return;
        _governorateId = selection == 0 ? null : selection;
        _load();
      },
    );
  }

  Widget _choiceFilter<T extends Object>(String title, IconData icon, T value,
          Map<T, String> choices, ValueChanged<T> onChange) =>
      _FinanceFilter(
        label: choices[value] ?? title,
        icon: icon,
        onTap: () => _select(title, value, choices, onChange),
      );

  Future<void> _select<T extends Object>(String title, T current,
      Map<T, String> choices, ValueChanged<T> onChange) async {
    final selection = await showActorModalBottomSheet<T>(
      context: context,
      ref: ref,
      useSafeArea: true,
      isScrollControlled: true,
      builder: (sheet) => _FinanceChoices<T>(
        title: title,
        current: current,
        choices: choices,
      ),
    );
    if (mounted &&
        _scope.isCurrent &&
        selection != null &&
        selection != current) {
      onChange(selection);
    }
  }
}
