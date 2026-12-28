part of 'general_manager_finance_screens.dart';

class GeneralManagerPaymentMethodsScreen extends ConsumerStatefulWidget {
  const GeneralManagerPaymentMethodsScreen({super.key});

  @override
  ConsumerState<GeneralManagerPaymentMethodsScreen> createState() =>
      _GeneralManagerPaymentMethodsScreenState();
}

class _GeneralManagerPaymentMethodsScreenState
    extends ConsumerState<GeneralManagerPaymentMethodsScreen> {
  late final AccountRequestScope _scope;
  List<FinancialPaymentMethod> _rows = const [];
  bool _loading = true;
  String? _error;
  int _revision = 0;

  @override
  void initState() {
    super.initState();
    _scope = ref.read(accountRequestScopeProvider);
    Future.microtask(_load);
  }

  Future<void> _load() async {
    if (!mounted || !_scope.isCurrent) return;
    final revision = ++_revision;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final rows =
          await ref.read(financialRepositoryProvider).adminPaymentMethods();
      if (!mounted || !_scope.isCurrent || revision != _revision) return;
      setState(() {
        _rows = rows;
        _loading = false;
      });
    } catch (error) {
      if (!mounted || !_scope.isCurrent || revision != _revision) return;
      setState(() {
        _error = friendlyApiError(error);
        _loading = false;
      });
    }
  }

  Future<void> _edit(FinancialPaymentMethod method) async {
    final saved = await _openFinancePage<bool>(
        context, 'إعداد ${method.name}', _PaymentMethodSettings(method));
    if (!mounted || !_scope.isCurrent || saved != true) return;
    ScaffoldMessenger.of(context).showSnackBar(
      const SnackBar(content: AppText('تم تحديث طريقة الدفع.')),
    );
    await _load();
  }

  @override
  Widget build(BuildContext context) {
    ref.watch(accountRequestScopeProvider);
    return _FinanceScaffold(
      title: 'طرق الدفع',
      body: !_scope.isCurrent
          ? const Center(child: AppText('أعد فتح الصفحة من حسابك الحالي.'))
          : _loading
              ? const Center(child: CircularProgressIndicator())
              : _error != null
                  ? _FinanceError(message: _error!, retry: _load)
                  : RefreshIndicator(
                      onRefresh: _load,
                      child: _FinanceList(children: [
                        if (_rows.isEmpty)
                          const _FinanceEmpty('لا توجد طرق دفع مسجّلة.'),
                        if (_rows.isNotEmpty)
                          _FinanceCard(
                              child: Column(children: [
                            for (final method in _rows) ...[
                              if (method != _rows.first)
                                const _FinanceDivider(),
                              _FinanceLink(
                                icon: _paymentMethodIcon(method.key),
                                title: method.name,
                                subtitle: method.currency == 'YER'
                                    ? 'ريال يمني'
                                    : currencyLabel(method.currency),
                                end: _FinanceBadge(
                                  method.isEnabled ? 'مفعّلة' : 'متوقفة',
                                  tone: method.isEnabled
                                      ? _FinanceTone.success
                                      : _FinanceTone.neutral,
                                ),
                                onTap: () => _edit(method),
                              ),
                            ],
                          ])),
                      ]),
                    ),
    );
  }

  IconData _paymentMethodIcon(String key) => switch (key) {
        'jeeb' => Icons.account_balance_wallet_outlined,
        'kuraimi' => Icons.account_balance_outlined,
        'jawali' => Icons.phone_android_outlined,
        _ => Icons.swap_horiz,
      };
}

class _PaymentMethodSettings extends ConsumerStatefulWidget {
  const _PaymentMethodSettings(this.method);
  final FinancialPaymentMethod method;

  @override
  ConsumerState<_PaymentMethodSettings> createState() =>
      _PaymentMethodSettingsState();
}

class _PaymentMethodSettingsState
    extends ConsumerState<_PaymentMethodSettings> {
  final _form = GlobalKey<FormState>();
  late final AccountRequestScope _scope;
  late final TextEditingController _name;
  late final TextEditingController _beneficiary;
  late final TextEditingController _destinationLabel;
  late final TextEditingController _destination;
  late final TextEditingController _currency;
  late final TextEditingController _min;
  late final TextEditingController _max;
  late final TextEditingController _instructions;
  late String _selectedCurrency;
  late bool _enabled;
  late bool _full;
  late bool _saiOnly;
  late bool _senderPhone;
  bool _saving = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _scope = ref.read(accountRequestScopeProvider);
    final method = widget.method;
    _name = TextEditingController(text: method.name);
    _beneficiary = TextEditingController(text: method.beneficiaryName);
    _destinationLabel = TextEditingController(text: method.destinationLabel);
    _destination = TextEditingController(text: method.destinationValue);
    _currency = TextEditingController(text: method.currency);
    _selectedCurrency = method.currency.toUpperCase();
    _min = TextEditingController(text: method.minAmount?.toString());
    _max = TextEditingController(text: method.maxAmount?.toString());
    _instructions = TextEditingController(text: method.instructions);
    _enabled = method.isEnabled;
    _full = method.allowsFullPayment;
    _saiOnly = method.allowsSaiOnly;
    _senderPhone = method.requiresSenderPhone;
  }

  @override
  void dispose() {
    for (final controller in [
      _name,
      _beneficiary,
      _destinationLabel,
      _destination,
      _currency,
      _min,
      _max,
      _instructions,
    ]) {
      controller.dispose();
    }
    super.dispose();
  }

  double? _amount(String text) {
    const eastern = '٠١٢٣٤٥٦٧٨٩';
    const persian = '۰۱۲۳۴۵۶۷۸۹';
    var normalized = text
        .trim()
        .replaceAll('٬', '')
        .replaceAll('٫', '.')
        .replaceAll(',', '');
    for (var index = 0; index < 10; index++) {
      normalized = normalized
          .replaceAll(eastern[index], '$index')
          .replaceAll(persian[index], '$index');
    }
    if (!RegExp(r'^\d+(\.\d+)?$').hasMatch(normalized)) return null;
    final value = double.tryParse(normalized);
    return value?.isFinite == true ? value : null;
  }

  String? _validateAmount(String? value, {bool upper = false}) {
    final text = value?.trim() ?? '';
    if (text.isEmpty) return null;
    final amount = _amount(text);
    if (amount == null) return 'أدخل مبلغًا صالحًا';
    final lower = _amount(_min.text);
    if (upper && lower != null && lower > amount) {
      return 'الحد الأعلى أقل من الحد الأدنى';
    }
    return null;
  }

  Future<void> _save() async {
    if (_saving || !_scope.isCurrent || !_form.currentState!.validate()) return;
    final method = widget.method;
    final name = _name.text.trim();
    final beneficiary = _beneficiary.text.trim();
    final destinationLabel = _destinationLabel.text.trim();
    final destination = _destination.text.trim();
    final instructions = _instructions.text.trim();
    final values = <String, dynamic>{
      'name_ar': name,
      if (beneficiary.isNotEmpty) 'beneficiary_name': beneficiary,
      if (destinationLabel.isNotEmpty) 'destination_label': destinationLabel,
      if (destination.isNotEmpty) 'destination_value': destination,
      'currency': _selectedCurrency == 'other'
          ? _currency.text.trim().toUpperCase()
          : _selectedCurrency,
      'min_amount': _amount(_min.text),
      'max_amount': _amount(_max.text),
      'instructions_ar': instructions.isEmpty ? null : instructions,
      'is_enabled': _enabled,
      'allows_full_payment': _full,
      'allows_sai_only': _saiOnly,
      'requires_sender_phone': _senderPhone,
    };
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      await ref
          .read(financialRepositoryProvider)
          .updatePaymentMethod(method.id, values);
      if (mounted && _scope.isCurrent) Navigator.pop(context, true);
    } catch (error) {
      if (mounted && _scope.isCurrent) {
        setState(() {
          _saving = false;
          _error = friendlyApiError(error);
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    ref.watch(accountRequestScopeProvider);
    final method = widget.method;
    if (!_scope.isCurrent) {
      return _FinanceScaffold(
          title: 'إعداد ${method.name}',
          body: const Center(child: AppText('أعد فتح الصفحة من حسابك الحالي.')));
    }
    return _FinanceScaffold(
      title: 'إعداد ${method.name}',
      body: Form(
        key: _form,
        child: SingleChildScrollView(
          keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
          padding: const EdgeInsets.all(16),
          child: _FinanceCard(
              child: Padding(
            padding: const EdgeInsets.all(13),
            child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  ..._group('بيانات المستفيد', [
                    _field(_beneficiary, 'اسم المستفيد',
                        limit: 160, required: _enabled),
                    _field(
                        _destination,
                        _financeText(method.destinationLabel) ??
                            'رقم الحساب أو المحفظة',
                        limit: 120,
                        required: _enabled,
                        direction: TextDirection.ltr),
                    _currencyPicker(),
                    if (_selectedCurrency == 'other')
                      _field(
                        _currency,
                        'رمز العملة',
                        limit: 7,
                        direction: TextDirection.ltr,
                        validator: (value) =>
                            RegExp(r'^(?:[A-Za-z]{3}|YER_NEW)$').hasMatch(
                                    (value ?? '').trim().toUpperCase())
                                ? null
                                : 'أدخل رمز العملة',
                      ),
                    ExpansionTile(
                      tilePadding: EdgeInsets.zero,
                      maintainState: true,
                      title: const AppText('بيانات العرض'),
                      children: [
                        _field(_name, 'اسم طريقة الدفع',
                            limit: 80, required: true),
                        const SizedBox(height: 8),
                        _field(_destinationLabel, 'وصف الحساب أو المحفظة',
                            limit: 80),
                      ],
                    ),
                  ]),
                  const _FinanceDivider(),
                  const SizedBox(height: 8),
                  ..._group('حدود الدفع', [
                    _filterRow([
                      _field(_min, 'الحد الأدنى',
                          validator: _validateAmount,
                          direction: TextDirection.ltr,
                          keyboard: const TextInputType.numberWithOptions(
                              decimal: true)),
                      _field(_max, 'الحد الأعلى',
                          validator: (value) =>
                              _validateAmount(value, upper: true),
                          direction: TextDirection.ltr,
                          keyboard: const TextInputType.numberWithOptions(
                              decimal: true)),
                    ]),
                  ]),
                  const SizedBox(height: 8),
                  ExpansionTile(
                    tilePadding: EdgeInsets.zero,
                    title: const AppText('تعليمات التحويل'),
                    children: [
                      _field(_instructions, 'التعليمات', limit: 2000, lines: 3),
                      const SizedBox(height: 8),
                    ],
                  ),
                  const _FinanceDivider(),
                  const SizedBox(height: 8),
                  ..._group('خيارات الدفع', [
                    _switch('تفعيل طريقة الدفع', _enabled,
                        (value) => _enabled = value),
                    _switch('الدفع الكامل', _full, (value) => _full = value),
                    _switch('السعي ومستحقات المنصة', _saiOnly,
                        (value) => _saiOnly = value),
                    _switch('رقم المرسل مطلوب', _senderPhone,
                        (value) => _senderPhone = value),
                  ]),
                ]),
          )),
        ),
      ),
      bottom: SafeArea(
        top: false,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 6, 16, 12),
          child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (_error case final error?)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 6),
                    child: Text(error,
                        style: TextStyle(
                            color: Theme.of(context).colorScheme.error)),
                  ),
                EbrokerFilledButton(
                  onPressed: _saving ? null : _save,
                  child: AppText(_saving ? 'جارٍ الحفظ…' : 'حفظ التغييرات'),
                ),
              ]),
        ),
      ),
    );
  }

  List<Widget> _group(String title, List<Widget> children) => [
        _FinanceHeading(title),
        for (final child in children) ...[const SizedBox(height: 7), child],
      ];

  Widget _currencyPicker() {
    final choices = <String, String>{
      'YER': 'ريال يمني',
      for (final code in ['YER_NEW', 'SAR', 'USD']) code: currencyLabel(code),
    };
    final original = widget.method.currency.toUpperCase();
    choices.putIfAbsent(original, () => currencyLabel(original));
    choices['other'] = 'عملة أخرى';
    return DropdownButtonFormField<String>(
      value: _selectedCurrency,
      isExpanded: true,
      decoration: (const InputDecoration(labelText: 'العملة')).localized(context),
      items: [
        for (final entry in choices.entries)
          DropdownMenuItem(value: entry.key, child: Text(entry.value)),
      ],
      onChanged: _saving
          ? null
          : (value) {
              if (value != null) setState(() => _selectedCurrency = value);
            },
    );
  }

  Widget _field(
    TextEditingController controller,
    String label, {
    int? limit,
    bool required = false,
    int lines = 1,
    TextInputType? keyboard,
    TextDirection? direction,
    FormFieldValidator<String>? validator,
  }) =>
      TextFormField(
        controller: controller,
        enabled: !_saving,
        textDirection: direction,
        minLines: lines,
        maxLines: lines,
        keyboardType: keyboard,
        maxLength: limit,
        decoration: (InputDecoration(labelText: label, counterText: '')).localized(context),
        validator: validator ??
            (value) {
              if (required && (value?.trim().isEmpty ?? true)) {
                return 'هذا الحقل مطلوب';
              }
              return null;
            },
      );

  Widget _switch(String label, bool value, ValueChanged<bool> update) =>
      SwitchListTile(
        title: Text(label),
        contentPadding: EdgeInsets.zero,
        value: value,
        onChanged: _saving ? null : (next) => setState(() => update(next)),
      );
}
