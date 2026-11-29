import '../../../core/formatters/money.dart';
import 'package:flutter/material.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/network/api_error_message.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../financial/data/financial_repository.dart';
import '../../financial/domain/financial_models.dart';
import '../../regions/data/region_repository.dart';
import '../../regions/domain/region_models.dart';

class GeneralManagerPaymentMethodsScreen extends ConsumerStatefulWidget {
  const GeneralManagerPaymentMethodsScreen({super.key});

  @override
  ConsumerState<GeneralManagerPaymentMethodsScreen> createState() =>
      _GeneralManagerPaymentMethodsScreenState();
}

class _GeneralManagerPaymentMethodsScreenState
    extends ConsumerState<GeneralManagerPaymentMethodsScreen> {
  List<FinancialPaymentMethod> _rows = const [];
  bool _loading = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    Future.microtask(_load);
  }

  Future<void> _load() async {
    try {
      final rows = await ref.read(financialRepositoryProvider).adminPaymentMethods();
      if (!mounted) return;
      setState(() {
        _rows = rows;
        _loading = false;
        _error = null;
      });
    } catch (error) {
      if (!mounted) return;
      setState(() {
        _loading = false;
        _error = friendlyApiError(error);
      });
    }
  }

  @override
  Widget build(BuildContext context) => Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(
          appBar: AppBar(
            title: const Text('إدارة طرق الدفع'),
            actions: [IconButton(onPressed: _load, icon: const EbrokerIcon(Icons.refresh))],
          ),
          body: _loading
              ? const Center(child: CircularProgressIndicator())
              : _error != null
                  ? _FinanceError(message: _error!, retry: _load)
                  : ListView(
                      padding: const EdgeInsets.all(16),
                      children: [
                        const Card(
                          child: Padding(
                            padding: EdgeInsets.all(14),
                            child: Text(
                              'تتحكم هذه الصفحة في بيانات التحويل المعتمدة والحدود والتفعيل. لا توجد مفاتيح مزود دفع داخل التطبيق ولا يتم تحريك أموال آليًا في Financial V1.',
                            ),
                          ),
                        ),
                        const SizedBox(height: 8),
                        ..._rows.map(_tile),
                      ],
                    ),
        ),
      );

  Widget _tile(FinancialPaymentMethod method) => Card(
        child: ListTile(
          leading: _logo(method),
          title: Text(method.name, style: const TextStyle(fontWeight: FontWeight.w600)),
          subtitle: Text(
            '${method.currency} • ${method.isEnabled ? 'مفعلة' : 'متوقفة'}\n'
            'دفع كامل: ${method.allowsFullPayment ? 'نعم' : 'لا'} • سعي فقط: ${method.allowsSaiOnly ? 'نعم' : 'لا'}',
          ),
          isThreeLine: true,
          trailing: const EbrokerIcon(Icons.edit_outlined),
          onTap: () => _edit(method),
        ),
      );

  Future<void> _edit(FinancialPaymentMethod method) async {
    final name = TextEditingController(text: method.name);
    final beneficiary = TextEditingController(text: method.beneficiaryName);
    final destinationLabel = TextEditingController(text: method.destinationLabel);
    final destinationValue = TextEditingController(text: method.destinationValue);
    final currency = TextEditingController(text: method.currency);
    final minAmount = TextEditingController(text: method.minAmount?.toString() ?? '');
    final maxAmount = TextEditingController(text: method.maxAmount?.toString() ?? '');
    final instructions = TextEditingController(text: method.instructions ?? '');
    var enabled = method.isEnabled;
    var full = method.allowsFullPayment;
    var saiOnly = method.allowsSaiOnly;
    var senderPhone = method.requiresSenderPhone;
    var providerReference = method.requiresProviderReference;

    final save = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => StatefulBuilder(
        builder: (context, setLocal) => Directionality(
          textDirection: TextDirection.rtl,
          child: AlertDialog(
            title: Row(children: [
              _logo(method),
              const SizedBox(width: 8),
              Expanded(child: Text('إعداد ${method.name}')),
            ]),
            content: SizedBox(
              width: 520,
              child: SingleChildScrollView(
                child: Column(mainAxisSize: MainAxisSize.min, children: [
                  TextField(controller: name, decoration: const InputDecoration(labelText: 'اسم العرض')),
                  TextField(controller: beneficiary, decoration: const InputDecoration(labelText: 'اسم المستفيد')),
                  TextField(controller: destinationLabel, decoration: const InputDecoration(labelText: 'وصف الحساب / المحفظة')),
                  TextField(controller: destinationValue, decoration: const InputDecoration(labelText: 'رقم الحساب / المحفظة')),
                  TextField(controller: currency, maxLength: 3, decoration: const InputDecoration(labelText: 'العملة')),
                  Row(children: [
                    Expanded(child: TextField(controller: minAmount, keyboardType: TextInputType.number, decoration: const InputDecoration(labelText: 'الحد الأدنى'))),
                    const SizedBox(width: 8),
                    Expanded(child: TextField(controller: maxAmount, keyboardType: TextInputType.number, decoration: const InputDecoration(labelText: 'الحد الأعلى'))),
                  ]),
                  TextField(controller: instructions, minLines: 2, maxLines: 4, decoration: const InputDecoration(labelText: 'التعليمات')),
                  SwitchListTile(value: enabled, onChanged: (v) => setLocal(() => enabled = v), title: const Text('الوسيلة مفعلة')),
                  SwitchListTile(value: full, onChanged: (v) => setLocal(() => full = v), title: const Text('السماح بالدفع الكامل للصفقة')),
                  SwitchListTile(value: saiOnly, onChanged: (v) => setLocal(() => saiOnly = v), title: const Text('السماح بالسعي / مستحقات المنصة فقط')),
                  SwitchListTile(value: senderPhone, onChanged: (v) => setLocal(() => senderPhone = v), title: const Text('رقم المرسل مطلوب')),
                  SwitchListTile(value: providerReference, onChanged: (v) => setLocal(() => providerReference = v), title: const Text('رقم العملية مطلوب')),
                ]),
              ),
            ),
            actions: [
              TextButton(onPressed: () => Navigator.pop(dialogContext, false), child: const Text('إلغاء')),
              EbrokerFilledButton(onPressed: () => Navigator.pop(dialogContext, true), child: const Text('حفظ')),
            ],
          ),
        ),
      ),
    );

    if (save == true && mounted) {
      try {
        await ref.read(financialRepositoryProvider).updatePaymentMethod(method.id, {
          'name_ar': name.text.trim(),
          'beneficiary_name': beneficiary.text.trim(),
          'destination_label': destinationLabel.text.trim(),
          'destination_value': destinationValue.text.trim(),
          'currency': currency.text.trim().toUpperCase(),
          'min_amount': minAmount.text.trim().isEmpty ? null : double.tryParse(minAmount.text.trim()),
          'max_amount': maxAmount.text.trim().isEmpty ? null : double.tryParse(maxAmount.text.trim()),
          'instructions_ar': instructions.text.trim().isEmpty ? null : instructions.text.trim(),
          'is_enabled': enabled,
          'allows_full_payment': full,
          'allows_sai_only': saiOnly,
          'requires_sender_phone': senderPhone,
          'requires_provider_reference': providerReference,
        });
        if (mounted) {
          ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('تم تحديث طريقة الدفع.')));
        }
        await _load();
      } catch (error) {
        if (mounted) {
          ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(friendlyApiError(error))));
        }
      }
    }

    name.dispose();
    beneficiary.dispose();
    destinationLabel.dispose();
    destinationValue.dispose();
    currency.dispose();
    minAmount.dispose();
    maxAmount.dispose();
    instructions.dispose();
  }

  Widget _logo(FinancialPaymentMethod method) {
    final path = method.localAssetPath;
    if (path == null) {
      return const SizedBox(width: 42, height: 42, child: EbrokerIcon(Icons.send_to_mobile_outlined));
    }
    return Image.asset(
      path,
      width: 42,
      height: 42,
      fit: BoxFit.contain,
      errorBuilder: (_, __, ___) => const SizedBox(width: 42, height: 42, child: EbrokerIcon(Icons.account_balance_wallet_outlined)),
    );
  }
}

class GeneralManagerFinanceWorkspaceScreen extends ConsumerStatefulWidget {
  const GeneralManagerFinanceWorkspaceScreen({
    this.receivableId,
    this.governorateId,
    super.key,
  });

  final int? receivableId;
  final int? governorateId;

  @override
  ConsumerState<GeneralManagerFinanceWorkspaceScreen> createState() =>
      _GeneralManagerFinanceWorkspaceScreenState();
}

class _GeneralManagerFinanceWorkspaceScreenState
    extends ConsumerState<GeneralManagerFinanceWorkspaceScreen> {
  Map<String, dynamic>? _data;
  List<GovernorateModel> _governorates = const [];
  bool _loading = true;
  String? _error;
  String _period = '30d';
  String? _transactionType;
  String? _advertiserType;
  int? _governorateId;
  int _loadRevision = 0;

  @override
  void initState() {
    super.initState();
    _governorateId = widget.governorateId;
    if (widget.receivableId == null) Future.microtask(_load);
  }

  Future<void> _load() async {
    if (!mounted) return;
    final scope = ref.read(accountRequestScopeProvider);
    final revision = ++_loadRevision;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final workspace = await ref.read(financialRepositoryProvider).adminWorkspace(
            period: _period,
            transactionType: _transactionType,
            advertiserType: _advertiserType,
            governorateId: _governorateId,
          );
      List<GovernorateModel> governorates = _governorates;
      if (governorates.isEmpty) {
        try {
          governorates = await ref.read(regionRepositoryProvider).governorates();
        } catch (_) {
          governorates = const [];
        }
      }
      if (!mounted || !scope.isCurrent || revision != _loadRevision) return;
      setState(() {
        _data = workspace;
        _governorates = governorates;
        _loading = false;
      });
    } catch (error) {
      if (!mounted || !scope.isCurrent || revision != _loadRevision) return;
      setState(() {
        _loading = false;
        _error = friendlyApiError(error);
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final receivableId = widget.receivableId;
    if (receivableId != null) {
      return ReceivableFollowUpScreen(receivableId: receivableId);
    }
    return Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(
          appBar: AppBar(
            title: const Text('المالية'),
            actions: [IconButton(onPressed: _load, icon: const EbrokerIcon(Icons.refresh))],
          ),
          body: _loading
              ? const Center(child: CircularProgressIndicator())
              : _error != null
                  ? _FinanceError(message: _error!, retry: _load)
                  : RefreshIndicator(onRefresh: _load, child: _body()),
        ),
    );
  }

  Widget _body() {
    final data = _data ?? const <String, dynamic>{};
    final summary = Map<String, dynamic>.from(data['summary'] as Map? ?? const {});
    final collection = Map<String, dynamic>.from(data['collection'] as Map? ?? const {});
    final collectionRows = _maps(collection['receivables']);
    return ListView(
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.all(16),
      children: [
        _filters(),
        const SizedBox(height: 12),
        _metrics(summary, collection),
        if (collection.isNotEmpty) ...[
          const SizedBox(height: 18),
          Text('متابعة المستحقات', style: Theme.of(context).textTheme.titleLarge),
          const Text('المبالغ المتبقية وقت العرض'),
          if (collectionRows.isEmpty)
            const Padding(
              padding: EdgeInsets.symmetric(vertical: 12),
              child: Text('لا توجد مستحقات قائمة ضمن الفلاتر.'),
            ),
          for (final row in collectionRows)
            Card(
              child: ListTile(
                leading: const EbrokerIcon(Icons.receipt_long_outlined),
                title: Text('${row['debtor_name'] ?? 'معلن'} · ${row['reference']}'),
                subtitle: Text(
                  '${_money(row['remaining_amount'], row['currency'])} · '
                  '${row['assignee_name'] ?? 'بلا مسؤول'}',
                ),
                trailing: const Icon(Icons.chevron_left),
                onTap: () => _openFollowUp(row['id'] as int),
              ),
            ),
        ],
        const SizedBox(height: 18),
        _section('الصفقات والمعاملات', 'deals', Icons.handshake_outlined),
        _section('المدفوعات الواردة', 'payments', Icons.payments_outlined),
        _section('التحويلات للمعلنين', 'payouts', Icons.account_balance_wallet_outlined),
        _section('مستحقات المنصة', 'receivables', Icons.receipt_long_outlined),
        _section('المتأخر بعد 24 ساعة', 'overdue', Icons.timer_off_outlined),
        _section('القيود المالية', 'holds', Icons.visibility_off_outlined),
        _section('الاستردادات', 'refunds', Icons.undo_outlined),
        _section('النزاعات', 'disputes', Icons.gavel_outlined),
        _section('سجل التدقيق المالي', 'audit_log', Icons.history_outlined),
      ],
    );
  }

  Widget _filters() => Card(
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Wrap(spacing: 10, runSpacing: 8, children: [
            SizedBox(
              width: 150,
              child: DropdownButtonFormField<String>(
                value: _period,
                decoration: const InputDecoration(labelText: 'الفترة'),
                items: const [
                  DropdownMenuItem(value: 'day', child: Text('اليوم')),
                  DropdownMenuItem(value: '7d', child: Text('7 أيام')),
                  DropdownMenuItem(value: '30d', child: Text('30 يومًا')),
                  DropdownMenuItem(value: 'all', child: Text('كل الفترات')),
                ],
                onChanged: (value) {
                  if (value != null) {
                    _period = value;
                    _load();
                  }
                },
              ),
            ),
            SizedBox(
              width: 150,
              child: DropdownButtonFormField<String?>(
                value: _transactionType,
                decoration: const InputDecoration(labelText: 'نوع الصفقة'),
                items: const [
                  DropdownMenuItem<String?>(value: null, child: Text('الكل')),
                  DropdownMenuItem<String?>(value: 'sale', child: Text('بيع')),
                  DropdownMenuItem<String?>(value: 'rent', child: Text('إيجار')),
                ],
                onChanged: (value) {
                  _transactionType = value;
                  _load();
                },
              ),
            ),
            SizedBox(
              width: 160,
              child: DropdownButtonFormField<String?>(
                value: _advertiserType,
                decoration: const InputDecoration(labelText: 'نوع المعلن'),
                items: const [
                  DropdownMenuItem<String?>(value: null, child: Text('الكل')),
                  DropdownMenuItem<String?>(value: 'owner', child: Text('مالك')),
                  DropdownMenuItem<String?>(value: 'broker', child: Text('دلال')),
                  DropdownMenuItem<String?>(value: 'office', child: Text('مكتب')),
                ],
                onChanged: (value) {
                  _advertiserType = value;
                  _load();
                },
              ),
            ),
            SizedBox(
              width: 190,
              child: DropdownButtonFormField<int?>(
                value: _governorates.any((g) => g.id == _governorateId)
                    ? _governorateId
                    : null,
                decoration: const InputDecoration(labelText: 'المحافظة'),
                items: [
                  const DropdownMenuItem<int?>(value: null, child: Text('كل المحافظات')),
                  ..._governorates.map((g) => DropdownMenuItem<int?>(value: g.id, child: Text(g.nameAr))),
                ],
                onChanged: (value) {
                  _governorateId = value;
                  _load();
                },
              ),
            ),
          ]),
        ),
      );

  Widget _metrics(Map<String, dynamic> summary, Map<String, dynamic> collection) => GridView.count(
        shrinkWrap: true,
        physics: const NeverScrollableScrollPhysics(),
        crossAxisCount: 2,
        mainAxisSpacing: 8,
        crossAxisSpacing: 8,
        childAspectRatio: 1.75,
        children: [
          for (final balance in (collection['confirmed_amounts'] as Map? ??
              financialAmounts(summary, 'confirmed_payments_amount')).entries)
            _metric('المقبوض المؤكّد', _money(balance.value, balance.key), Icons.payments_outlined),
          for (final balance in (collection['outstanding_amounts'] as Map? ?? const {}).entries)
            _metric('المتبقي عند العملاء', _money(balance.value, balance.key), Icons.pending_actions_outlined),
          for (final balance in financialAmounts(summary, 'gross_transaction_value').entries)
            _metric('قيمة الصفقات', _money(balance.value, balance.key), Icons.monetization_on_outlined),
          for (final balance in financialAmounts(summary, 'total_sai_amount').entries)
            _metric('إجمالي السعي', _money(balance.value, balance.key), Icons.receipt_long_outlined),
          for (final balance in financialAmounts(summary, 'platform_entitlement_amount').entries)
            _metric('مستحق المنصة', _money(balance.value, balance.key), Icons.account_balance_outlined),
          _metric('بانتظار التحقق', '${summary['payments_waiting_review'] ?? 0}', Icons.fact_check_outlined),
          if (collection.isEmpty)
            for (final balance in financialAmounts(summary, 'open_receivables_amount').entries)
              _metric('غير محصل', _money(balance.value, balance.key), Icons.pending_actions_outlined),
          for (final balance in financialAmounts(summary, 'overdue_receivables_amount').entries)
            _metric('متأخر >24 ساعة', _money(balance.value, balance.key), Icons.timer_off_outlined),
          for (final balance in financialAmounts(summary, 'pending_payouts_amount').entries)
            _metric('مستحق للمعلنين', _money(balance.value, balance.key), Icons.account_balance_wallet_outlined),
          _metric('قيود مالية نشطة', '${summary['active_financial_holds'] ?? 0}', Icons.visibility_off_outlined),
        ],
      );

  Widget _metric(String title, String value, IconData icon) => Card(
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              EbrokerIcon(icon, size: 20),
              const SizedBox(height: 5),
              Text(value, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w600)),
              Text(title, maxLines: 1, overflow: TextOverflow.ellipsis),
            ],
          ),
        ),
      );

  Widget _section(String title, String key, IconData icon) {
    final rows = _maps(_data?[key]);
    return Card(
      child: ExpansionTile(
        leading: EbrokerIcon(icon),
        title: Text(title, style: const TextStyle(fontWeight: FontWeight.w600)),
        subtitle: Text('${rows.length} سجل'),
        children: rows.isEmpty
            ? const [Padding(padding: EdgeInsets.all(16), child: Text('لا توجد بيانات ضمن الفلاتر الحالية.'))]
            : rows.map((row) => ListTile(
                  dense: true,
                  title: Text(_rowTitle(row, key)),
                  subtitle: Text(_rowSubtitle(row, key), maxLines: 4, overflow: TextOverflow.ellipsis),
                  trailing: const Icon(Icons.chevron_left),
                  onTap: () => _openRecord(row, key),
                )).toList(growable: false),
      ),
    );
  }

  Future<void> _openFollowUp(int id) async {
    final scope = ref.read(accountRequestScopeProvider);
    await Navigator.of(context).push<void>(MaterialPageRoute(
      builder: (_) => ActorBoundPage(
        title: 'متابعة المستحق',
        requestScope: scope,
        builder: (_) => ReceivableFollowUpScreen(receivableId: id),
      ),
    ));
    if (mounted && scope.isCurrent) await _load();
  }

  void _openRecord(Map<String, dynamic> row, String key) {
    final pageTitle = key == 'audit_log' ? 'تفاصيل إجراء مالي' : 'تفاصيل المعاملة';
    final scope = ref.read(accountRequestScopeProvider);
    Navigator.of(context).push<void>(MaterialPageRoute(builder: (_) => ActorBoundPage(
      title: pageTitle,
      requestScope: scope,
      builder: (_) => Scaffold(
        appBar: AppBar(title: Text(pageTitle)),
        body: ListView(padding: const EdgeInsets.all(16), children: [
          Card(child: ListTile(
            leading: const Icon(Icons.receipt_long_outlined),
            title: Text(_rowTitle(row, key), style: const TextStyle(fontWeight: FontWeight.w700)),
            subtitle: Text(_rowSubtitle(row, key)),
          )),
          if (row['created_at'] != null && key != 'audit_log')
            ListTile(title: const Text('تاريخ التسجيل'), subtitle: Text(row['created_at'].toString())),
          if (row['confirmed_at'] != null)
            ListTile(title: const Text('تاريخ التأكيد'), subtitle: Text(row['confirmed_at'].toString())),
        ]),
      ),
    )));
  }

  String _status(Object? value) => switch (value) {
    'confirmed' || 'paid' || 'succeeded' => 'مؤكدة',
    'pending' || 'proof_submitted' || 'under_review' => 'بانتظار التحقق',
    'approved' => 'مقبولة',
    'rejected' => 'مرفوضة',
    'failed' => 'تعذرت',
    'cancelled' => 'ملغاة',
    'open' => 'مفتوحة',
    'resolved' || 'closed' => 'مغلقة',
    _ => 'حالة المعاملة',
  };

  String _auditAction(Object? action) => switch (action) {
    'finance.payment_created' => 'أُنشئ طلب الدفع',
    'finance.payment_method_changed' => 'عُدّلت طريقة الدفع',
    'finance.payment_proof_submitted' => 'رُفع إثبات الدفع',
    'finance.payment_reviewed' => 'رُوجعت الدفعة',
    'finance.receivable_followup_assigned' => 'أُسندت متابعة مستحق',
    'listing.sai_attested' => 'أُقرّت شروط السعي',
    'support_task.payment_assigned' => 'أُسندت مراجعة السداد',
    'support_task.payment_claimed' => 'استُلمت مراجعة السداد',
    'support_task.payment_released' => 'عادت مراجعة السداد للوارد',
    _ => 'إجراء مالي',
  };

  String _rowTitle(Map<String, dynamic> row, String key) {
    if (key == 'deals') return '${row['property_title'] ?? 'صفقة'} • ${row['transaction_type'] == 'rent' ? 'إيجار' : 'بيع'}';
    if (key == 'payments') return '${row['reference'] ?? 'دفعة'} • ${_status(row['status'])}';
    if (key == 'payouts') return '${row['reference'] ?? 'تحويل'} • ${row['advertiser_name'] ?? ''}';
    if (key == 'receivables' || key == 'overdue') return '${row['reference'] ?? 'مستحق'} • ${row['advertiser_name'] ?? ''}';
    if (key == 'holds') return '${row['advertiser_name'] ?? 'معلن'} • ${row['released_at'] == null ? 'قيد نشط' : 'مرفوع'}';
    if (key == 'refunds') return '${row['reference'] ?? 'استرداد'} • ${_status(row['status'])}';
    if (key == 'disputes') return '${row['reference'] ?? 'نزاع'} • ${_status(row['status'])}';
    if (key == 'audit_log') return _auditAction(row['action']);
    return '${row['reference'] ?? row['id'] ?? 'سجل'}';
  }

  String _rowSubtitle(Map<String, dynamic> row, String key) {
    if (key == 'deals') {
      return 'القيمة: ${_money(row['base_amount'], row['currency'])} • السعي: ${_money(row['sai_total_amount'], row['currency'])}\nالمعلن: ${row['advertiser_name'] ?? '-'} • المحافظة: ${row['governorate_name'] ?? '-'}';
    }
    if (key == 'payments') {
      return 'المبلغ: ${_money(row['required_amount'], row['currency'])} • الطريقة: ${row['payment_method'] ?? '-'}\n${row['property_title'] ?? ''}';
    }
    if (key == 'payouts') return 'المبلغ: ${_money(row['amount'], row['currency'])} • الحالة: ${row['status'] ?? ''}';
    if (key == 'receivables' || key == 'overdue') return 'المتبقي: ${_money(row['remaining_amount'], row['currency'])} • الاستحقاق: ${row['due_at'] ?? '-'}\n${row['property_title'] ?? ''}';
    if (key == 'holds') return 'السبب: ${row['reason'] ?? '-'} • بدأ: ${row['started_at'] ?? '-'}';
    if (key == 'refunds') return 'المبلغ: ${_money(row['amount'], row['currency'])} • ${row['reason'] ?? ''}';
    if (key == 'disputes') return '${row['reason'] ?? ''}${row['resolution'] == null ? '' : '\nالحل: ${row['resolution']}'}';
    if (key == 'audit_log') return 'بواسطة: ${row['actor_name'] ?? 'النظام'} • ${row['created_at'] ?? ''}';
    return row.toString();
  }

  List<Map<String, dynamic>> _maps(dynamic value) => value is List
      ? value.whereType<Map>().map((e) => Map<String, dynamic>.from(e)).toList(growable: false)
      : const <Map<String, dynamic>>[];

  String _money(dynamic value, [dynamic currency = 'YER']) {
    final number = value is num ? value.toDouble() : double.tryParse('${value ?? 0}') ?? 0;
    return '${number.toStringAsFixed(number == number.roundToDouble() ? 0 : 2)} ${transactionCurrencyLabel('${currency ?? 'YER'}')}';
  }
}

class ReceivableFollowUpScreen extends ConsumerStatefulWidget {
  const ReceivableFollowUpScreen({required this.receivableId, super.key});

  final int receivableId;

  @override
  ConsumerState<ReceivableFollowUpScreen> createState() =>
      _ReceivableFollowUpScreenState();
}

class _ReceivableFollowUpScreenState
    extends ConsumerState<ReceivableFollowUpScreen> {
  Map<String, dynamic>? _details;
  late final AccountRequestScope _scope;
  String? _error;
  bool _loading = true;
  bool _working = false;

  @override
  void initState() {
    super.initState();
    _scope = ref.read(accountRequestScopeProvider);
    Future.microtask(_load);
  }

  Future<void> _load() async {
    if (!mounted || !_scope.isCurrent) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final details = await ref
          .read(financialRepositoryProvider)
          .adminReceivableFollowUp(widget.receivableId);
      if (!mounted || !_scope.isCurrent) return;
      setState(() {
        _details = details;
        _loading = false;
      });
    } catch (error) {
      if (!mounted || !_scope.isCurrent) return;
      setState(() {
        _details = null;
        _loading = false;
        _error = friendlyApiError(error);
      });
    }
  }

  Future<void> _assign() async {
    if (_working || !_scope.isCurrent) return;
    final candidates =
        (_details?['candidates'] as List? ?? const []).whereType<Map>();
    final repository = ref.read(financialRepositoryProvider);
    setState(() => _working = true);
    try {
      final employeeId = await showActorDialog<int>(
        context: context,
        ref: ref,
        builder: (dialog) => SimpleDialog(
          title: const Text('إسناد المتابعة'),
          children: [
            for (final employee in candidates)
              SimpleDialogOption(
                onPressed: () => Navigator.pop(dialog, employee['id'] as int),
                child: Text(employee['name'].toString()),
              ),
          ],
        ),
      );
      if (employeeId == null || !mounted || !_scope.isCurrent) return;
      final details = await repository.assignReceivableFollowUp(
          widget.receivableId, employeeId);
      if (!mounted || !_scope.isCurrent) return;
      setState(() => _details = details);
    } catch (error) {
      if (!mounted || !_scope.isCurrent) return;
      _showError(error);
      await _load();
    } finally {
      if (mounted) setState(() => _working = false);
    }
  }

  Future<void> _messageEmployee(int taskId) async {
    if (_working || !_scope.isCurrent) return;
    setState(() => _working = true);
    try {
      final threadId = await ref
          .read(financialRepositoryProvider)
          .openReceivableFollowUpConversation(widget.receivableId);
      if (!mounted || !_scope.isCurrent) return;
      await context.push<void>('/support/internal/$threadId?task=$taskId');
    } catch (error) {
      if (!mounted || !_scope.isCurrent) return;
      _showError(error);
      await _load();
    } finally {
      if (mounted) setState(() => _working = false);
    }
  }

  void _showError(Object error) {
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(friendlyApiError(error))));
  }

  @override
  Widget build(BuildContext context) {
    ref.watch(accountRequestScopeProvider);
    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        appBar: AppBar(title: const Text('متابعة المستحق')),
        body: _scope.isCurrent
            ? _body()
            : const Center(child: Text('أعد فتح الصفحة من حسابك الحالي.')),
      ),
    );
  }

  Widget _body() {
    if (_loading) return const Center(child: CircularProgressIndicator());
    if (_error case final error?) {
      return _FinanceError(message: error, retry: _load);
    }
    final details = _details;
    if (details == null) return const SizedBox.shrink();
    final taskId = details['task_id'];
    return RefreshIndicator(
      onRefresh: _working ? () async {} : _load,
      child: ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.all(16),
        children: [
          Card(
            child: Column(children: [
              ListTile(
                title: Text(details['reference'].toString()),
                subtitle: Text([
                  details['debtor_name'],
                  details['property_title'],
                ].whereType<String>().join(' · ')),
              ),
              ListTile(
                  title: const Text('إجمالي المستحق'),
                  trailing: Text(_amount(details, 'amount_total'))),
              ListTile(
                  title: const Text('المقبوض المؤكّد'),
                  trailing: Text(_amount(details, 'amount_paid'))),
              ListTile(
                  title: const Text('المبلغ المتبقي'),
                  trailing: Text(_amount(details, 'remaining_amount'))),
              if (details['awaiting_review'] == true)
                const ListTile(
                    leading: EbrokerIcon(Icons.hourglass_empty),
                    title: Text('دفعة بانتظار الاعتماد')),
              ListTile(
                title: const Text('مسؤول المتابعة'),
                subtitle:
                    Text(details['assignee_name'] as String? ?? 'بلا مسؤول'),
              ),
              if (details['status'] == 'paid')
                const ListTile(
                    leading: EbrokerIcon(Icons.check_circle_outline),
                    title: Text('مسدّد بالكامل')),
              if (taskId != null)
                ListTile(
                    title: const Text('مهمة المتابعة'),
                    subtitle: Text('#$taskId')),
            ]),
          ),
          if (_working) const LinearProgressIndicator(),
          if (details['can_assign'] == true)
            EbrokerFilledButton.icon(
              onPressed: _working ? null : _assign,
              icon: const EbrokerIcon(Icons.assignment_ind_outlined),
              label: const Text('إسناد لموظف'),
            )
          else if (details['can_message'] == true && taskId is int)
            EbrokerFilledButton.icon(
              onPressed: _working ? null : () => _messageEmployee(taskId),
              icon: const EbrokerIcon(Icons.chat_bubble_outline),
              label: const Text('مراسلة المسؤول'),
            )
          else if (details['assignment_unavailable'] == true)
            const ListTile(
                title: Text('لا يوجد موظف مخوّل متاح للإسناد في الفريق.')),
        ],
      ),
    );
  }

  String _amount(Map<String, dynamic> details, String field) {
    final value = double.tryParse('${details[field]}') ?? 0;
    final amount =
        value.toStringAsFixed(value == value.roundToDouble() ? 0 : 2);
    return '$amount ${transactionCurrencyLabel(details['currency'].toString())}';
  }
}

class _FinanceError extends StatelessWidget {
  const _FinanceError({required this.message, required this.retry});
  final String message;
  final VoidCallback retry;

  @override
  Widget build(BuildContext context) => Center(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            Text(message, textAlign: TextAlign.center),
            const SizedBox(height: 12),
            EbrokerFilledButton.icon(onPressed: retry, icon: const EbrokerIcon(Icons.refresh), label: const Text('إعادة المحاولة')),
          ]),
        ),
      );
}
