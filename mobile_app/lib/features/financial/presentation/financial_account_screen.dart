import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../data/financial_repository.dart';
import '../domain/financial_models.dart';
import 'deal_financial_screen.dart';
import 'receivable_payment_screen.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/auth_controller.dart';

class FinancialAccountScreen extends StatelessWidget {
  const FinancialAccountScreen({
    this.showAccountSummary = true,
    this.platformDuesOnly = false,
    this.showDuesEntry = false,
    super.key,
  });
  final bool showAccountSummary;
  final bool platformDuesOnly;
  final bool showDuesEntry;
  @override
  Widget build(BuildContext context) => ActorBoundPage(
    title: platformDuesOnly ? 'مستحقات المنصة' : 'الحساب المالي',
    builder: (_) => _FinancialAccountPage(
      showAccountSummary: showAccountSummary,
      platformDuesOnly: platformDuesOnly,
      showDuesEntry: showDuesEntry,
    ),
  );
}

class _FinancialAccountPage extends ConsumerStatefulWidget {
  const _FinancialAccountPage({
    required this.showAccountSummary,
    required this.platformDuesOnly,
    required this.showDuesEntry,
  });
  final bool showAccountSummary;
  final bool platformDuesOnly;
  final bool showDuesEntry;
  @override
  ConsumerState<_FinancialAccountPage> createState() =>
      _FinancialAccountScreenState();
}

class _FinancialAccountScreenState extends ConsumerState<_FinancialAccountPage> {
  late final AccountRequestScope _scope;
  bool get _valid => mounted && _scope.isCurrent;
  FinancialAdvertiserAccount? _account;
  List<FinancialPayment> _payments = const [];
  bool _loading = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    _scope = ref.read(accountRequestScopeProvider);
    Future.microtask(_load);
  }

  Future<void> _load() async {
    if (!_valid) return;
    if (_valid) {
      setState(() {
        _loading = true;
        _error = null;
      });
    }
    try {
      final repo = ref.read(financialRepositoryProvider);
      final payments = widget.platformDuesOnly
          ? const <FinancialPayment>[]
          : await repo.paymentsMine();
      if (!_valid) return;
      final account =
          widget.showAccountSummary || widget.platformDuesOnly
              ? await repo.advertiserAccount()
              : null;
      if (!_valid) return;
      setState(() {
        _payments = payments;
        _account = account;
        _loading = false;
      });
    } catch (error) {
      if (!_valid) return;
      setState(() {
        _error = friendlyApiError(error);
        _loading = false;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    return AppDirectionality(

      child: Scaffold(
        backgroundColor: widget.platformDuesOnly && Theme.of(context).brightness == Brightness.light
            ? const Color(0xFFF0F3F9)
            : null,
        appBar: AppAppBar(
          title: widget.platformDuesOnly ? 'مستحقات المنصة'
              : widget.showAccountSummary ? 'الحساب المالي' : 'مدفوعاتي',
          actions: [
            IconButton(
                onPressed: _loading ? null : _load,
                icon: const EbrokerIcon(Icons.refresh))
          ],
        ),
        body: _loading
            ? const Center(child: CircularProgressIndicator())
            : _error != null
                ? _Error(message: _error!, retry: _load)
                : RefreshIndicator(onRefresh: _load,
                    child: widget.platformDuesOnly ? _platformDues() : _body()),
      ),
    );
  }

  Widget _platformDues() {
    final items = _account?.receivables ?? const [];
    final restricted = ref.watch(authControllerProvider).asData?.value?.hasAutomaticSuspension == true;
    final lastOpenDeal = restricted ? null : items.where((row) =>
        _int(row['broker_deal_outcome_id']) > 0 &&
        const {'buyer', 'renter'}.contains(row['debtor_role']) &&
        !const {'paid', 'waived', 'cancelled'}.contains(row['status'])).firstOrNull;
    return ListView(
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.all(16),
      children: [
        if (lastOpenDeal != null) ...[
          AppSurface(
            selected: true,
            child: Row(children: [
              Icon(Icons.notifications_none_outlined,
                  color: Theme.of(context).colorScheme.primary),
              const SizedBox(width: 8),
              const Expanded(child: AppText('سجّل المعلن صفقة مرتبطة بك')),
              TextButton(onPressed: () => context.push(
                  '/broker/deals/${lastOpenDeal['broker_deal_outcome_id']}'),
                  child: const AppText('عرض الصفقة')),
            ]),
          ),
          const SizedBox(height: 12),
        ],
        if (items.isEmpty) _empty('لا توجد مستحقات منصة مفتوحة أو سابقة.'),
        for (final item in items) ...[
          _platformDueCard(item),
          const SizedBox(height: 12),
        ],
      ],
    );
  }

  Widget _platformDueCard(Map<String, dynamic> row) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final id = _int(row['id']);
    final currency = '${row['currency'] ?? 'YER'}';
    final amount = _number(row['remaining_amount'] ??
        (_number(row['amount_total']) - _number(row['amount_paid'])));
    final purpose = row['transaction_type'];
    final underReview = row['status'] == 'under_review';
    final payable = id > 0 && amount > 0 && !underReview &&
        !const {'paid', 'waived', 'cancelled'}.contains(row['status']);
    return AppSurface(child: Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        AppText('${row['property_title'] ?? 'مستحق المنصة'}',
            style: theme.textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w800)),
        if (purpose == 'sale' || purpose == 'rent') ...[
          AppText(purpose == 'rent' ? 'إيجار' : 'شراء',
              style: TextStyle(color: scheme.onSurfaceVariant)),
          if (row['basis_amount'] != null)
            AppText('${purpose == 'rent' ? 'الإيجار الشهري' : 'مبلغ البيع'} '
                '${moneyLabel(row['basis_amount'], currency)}'),
        ],
        const Divider(),
        Row(children: [
          const Expanded(child: AppText('عليك للمنصة',
              style: TextStyle(fontWeight: FontWeight.w800))),
          Expanded(child: Text(moneyLabel(amount, currency), textAlign: TextAlign.end,
              style: theme.textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w800))),
        ]),
        Align(
          alignment: AlignmentDirectional.centerStart,
          child: Chip(
            label: AppText(underReview ? 'قيد المراجعة'
                : row['status'] == 'waived' ? 'تم الإعفاء'
                : row['status'] == 'cancelled' ? 'ملغى'
                : payable ? 'بانتظار السداد' : 'تم السداد'),
            backgroundColor: payable && theme.brightness == Brightness.light
                ? const Color(0xFFFFEDD5)
                : scheme.primaryContainer,
          ),
        ),
        if (payable)
          AppButton(label: 'سداد المستحق', expand: true, onPressed: () async {
            await context.push('/finance/receivables/$id');
            if (_valid) await _load();
          }),
      ],
    ));
  }

  Widget _body() {
    final account = _account;
    return ListView(
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.all(16),
      children: [
        if (widget.showDuesEntry) ...[
          AppSurface(
            onTap: () => Navigator.of(context).push<void>(MaterialPageRoute(
              builder: (_) => const FinancialAccountScreen(platformDuesOnly: true),
            )),
            child: const AppListRow(
              title: 'مستحقات المنصة',
              leading: Icon(Icons.receipt_long_outlined),
            ),
          ),
          const SizedBox(height: 12),
        ],
        if (account != null) ...[
          _statusCard(account.summary),
          const SizedBox(height: 16),
          _title('ملخص الحساب'),
          const SizedBox(height: 8),
          GridView.count(
            shrinkWrap: true,
            physics: const NeverScrollableScrollPhysics(),
            crossAxisCount: 2,
            mainAxisSpacing: 8,
            crossAxisSpacing: 8,
            childAspectRatio: 1.65,
            children: [
              for (final balance in account.summary.openPlatformDue.entries)
                _metric('مستحقات المنصة عليّ', _money(balance.value, balance.key), Icons.receipt_long_outlined),
              for (final balance in account.summary.overduePlatformDue.entries)
                _metric('متأخر', _money(balance.value, balance.key), Icons.schedule_outlined),
              for (final balance in account.summary.pendingPayouts.entries)
                _metric('مستحق لي', _money(balance.value, balance.key), Icons.account_balance_wallet_outlined),
              for (final balance in account.summary.paidPayouts.entries)
                _metric('تم تحويله لي', _money(balance.value, balance.key), Icons.check_circle_outline),
            ],
          ),
          const SizedBox(height: 20),
          _title('مستحقات المنصة عليّ'),
          const SizedBox(height: 8),
          if (account.receivables.isEmpty)
            _empty('لا توجد مستحقات منصة مفتوحة أو سابقة.')
          else
            ...account.receivables.map(_receivableCard),
          const SizedBox(height: 20),
          _title('مستحق لي / التحويلات'),
          const SizedBox(height: 8),
          if (account.payouts.isEmpty)
            _empty('لا توجد تحويلات للمعلن حتى الآن.')
          else
            ...account.payouts.map(_payoutCard),
          const SizedBox(height: 20),
          _title('صفقاتي'),
          const SizedBox(height: 8),
          if (account.deals.isEmpty)
            _empty('لا توجد صفقات مالية مجمدة لهذا الحساب بعد.')
          else
            ...account.deals.map(_dealCard),
          const SizedBox(height: 20),
        ],
        _title('مدفوعاتي'),
        const SizedBox(height: 8),
        if (_payments.isEmpty)
          _empty('لا توجد عمليات دفع عقارية حتى الآن.')
        else
          ..._payments.map(_paymentCard),
      ],
    );
  }

  Widget _receivableCard(Map<String, dynamic> row) {
    final total = _number(row['amount_total']);
    final paid = _number(row['amount_paid']);
    final remaining = (total - paid).clamp(0, double.infinity).toDouble();
    final currency = '${row['currency'] ?? 'YER'}';
    final status = '${row['status'] ?? ''}';
    final dealId = _int(row['deal_financial_term_id']);
    final deal = _account?.deals.cast<Map<String, dynamic>?>().firstWhere(
          (item) => item != null && _int(item['id']) == dealId,
          orElse: () => null,
        );
    final agreementId = deal == null ? 0 : _int(deal['property_agreement_id']);
    final overdue = _isPast(row['due_at']) && remaining > 0;
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [
            EbrokerIcon(overdue ? Icons.warning_amber_outlined : Icons.receipt_long),
            const SizedBox(width: 8),
            Expanded(
                child: AppText('${row['reference'] ?? 'مستحق منصة'}',
                    style: const TextStyle(fontWeight: FontWeight.w600))),
          ]),
          const SizedBox(height: 8),
          _line('المبلغ الأصلي', _money(total, currency)),
          _line('المسدد', _money(paid, currency)),
          _line('المتبقي', _money(remaining, currency)),
          if (row['due_at'] != null) _line('موعد الاستحقاق', '${row['due_at']}'),
          _line('الحالة', overdue ? 'متأخر' : status),
          if (remaining > 0 && agreementId > 0) ...[
            const SizedBox(height: 10),
            SizedBox(
              width: double.infinity,
              child: EbrokerFilledButton.icon(
                onPressed: () async {
                  final changed = await Navigator.of(context).push<bool>(
                    MaterialPageRoute(
                      builder: (_) => ReceivablePaymentScreen(
                        receivableId: _int(row['id']),
                        agreementId: agreementId,
                        remainingAmount: remaining,
                        currency: currency,
                        propertyTitle: '${row['property_title'] ?? ''}',
                      ),
                    ),
                  );
                  if (changed == true) await _load();
                },
                icon: const EbrokerIcon(Icons.payments_outlined),
                label: const AppText('سداد مستحق المنصة'),
              ),
            ),
          ],
        ]),
      ),
    );
  }

  Widget _payoutCard(Map<String, dynamic> row) => Card(
        child: ListTile(
          leading: EbrokerIcon(row['status'] == 'paid'
              ? Icons.check_circle_outline
              : Icons.account_balance_wallet_outlined),
          title: Text(_money(_number(row['amount']), '${row['currency'] ?? 'YER'}'),
              style: const TextStyle(fontWeight: FontWeight.w600)),
          subtitle: AppText(
              '${row['status'] == 'paid' ? 'تم التحويل' : 'بانتظار التحويل'} • ${row['reference'] ?? ''}${row['paid_at'] == null ? '' : '\n${row['paid_at']}'}'),
          isThreeLine: row['paid_at'] != null,
        ),
      );

  Widget _dealCard(Map<String, dynamic> row) {
    final agreementId = _int(row['property_agreement_id']);
    return Card(
      child: ListTile(
        leading: const EbrokerIcon(Icons.handshake_outlined),
        title: AppText('${row['property_title'] ?? 'صفقة عقارية'}'),
        subtitle: AppText(
            '${row['transaction_type'] == 'rent' ? 'إيجار' : 'بيع'} • ${_money(_number(row['base_amount']), '${row['currency'] ?? 'YER'}')}\nالسعي: ${_money(_number(row['sai_total_amount']), '${row['currency'] ?? 'YER'}')}'),
        isThreeLine: true,
        trailing: agreementId > 0 ? const EbrokerIcon(Icons.chevron_left) : null,
        onTap: agreementId <= 0
            ? null
            : () async {
                await Navigator.of(context).push(MaterialPageRoute(
                    builder: (_) =>
                        DealFinancialScreen(agreementId: agreementId)));
                await _load();
              },
      ),
    );
  }

  Widget _statusCard(FinancialAccountSummary summary) {
    if (!summary.openPlatformDue.values.any((amount) => amount > 0) &&
        !summary.overduePlatformDue.values.any((amount) => amount > 0)) {
      return const Card(
        child: ListTile(
          leading: EbrokerIcon(Icons.verified_outlined),
          title: AppText('الحساب المالي سليم',
              style: TextStyle(fontWeight: FontWeight.w700)),
          subtitle: AppText('لا توجد مستحقات مفتوحة للمنصة.'),
        ),
      );
    }
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          const Row(children: [
            EbrokerIcon(Icons.info_outline),
            SizedBox(width: 8),
            Expanded(
                child: AppText('يوجد مستحق للمنصة',
                    style: TextStyle(fontWeight: FontWeight.w600)))
          ]),
          const SizedBox(height: 8),
          const AppText('يصلك تذكير كل ٢٤ ساعة حتى تأكيد السداد.'),
        ]),
      ),
    );
  }

  Widget _metric(String title, String value, IconData icon) => Card(
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisAlignment: MainAxisAlignment.center,
              children: [
                EbrokerIcon(icon, size: 20),
                const SizedBox(height: 6),
                Text(value,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(fontWeight: FontWeight.w600)),
                Text(title, maxLines: 1, overflow: TextOverflow.ellipsis),
              ]),
        ),
      );

  Widget _paymentCard(FinancialPayment payment) => Card(
        child: ListTile(
          leading: EbrokerIcon(payment.status == 'confirmed'
              ? Icons.check_circle_outline
              : Icons.payments_outlined),
          title: Text(payment.propertyTitle ?? payment.reference,
              maxLines: 1, overflow: TextOverflow.ellipsis),
          subtitle: Text(
              '${payment.statusLabel} • ${_money(payment.amount, payment.currency)}${payment.reviewNote == null ? '' : '\n${payment.reviewNote}'}'),
          isThreeLine: payment.reviewNote != null,
          trailing:
              payment.agreementId == null ? null : const EbrokerIcon(Icons.chevron_left),
          onTap: payment.agreementId == null
              ? null
              : () async {
                  await Navigator.of(context).push(MaterialPageRoute(
                      builder: (_) => DealFinancialScreen(
                          agreementId: payment.agreementId!)));
                  await _load();
                },
        ),
      );

  Widget _title(String value) => Text(value,
      style: Theme.of(context)
          .textTheme
          .titleMedium
          ?.copyWith(fontWeight: FontWeight.w700));
  Widget _empty(String value) =>
      Card(child: Padding(padding: const EdgeInsets.all(18), child: Text(value)));
  Widget _line(String label, String value) => Padding(
        padding: const EdgeInsets.only(bottom: 5),
        child: Row(children: [
          SizedBox(width: 120, child: Text(label)),
          Expanded(
              child: Text(value,
                  style: const TextStyle(fontWeight: FontWeight.w700))),
        ]),
      );

  int _int(dynamic value) =>
      value is num ? value.toInt() : int.tryParse('$value') ?? 0;
  double _number(dynamic value) => value is num
      ? value.toDouble()
      : double.tryParse('${value ?? 0}') ?? 0;
  bool _isPast(dynamic value) {
    final time = value == null ? null : DateTime.tryParse('$value');
    return time != null && time.isBefore(DateTime.now());
  }

  String _money(double value, [String currency = 'YER']) {
    final amount =
        value.toStringAsFixed(value == value.roundToDouble() ? 0 : 2);
    return '$amount ${transactionCurrencyLabel(currency)}';
  }
}

class _Error extends StatelessWidget {
  const _Error({required this.message, required this.retry});
  final String message;
  final VoidCallback retry;
  @override
  Widget build(BuildContext context) => Center(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            Text(message, textAlign: TextAlign.center),
            const SizedBox(height: 12),
            EbrokerFilledButton.icon(
                onPressed: retry,
                icon: const EbrokerIcon(Icons.refresh),
                label: const AppText('إعادة المحاولة')),
          ]),
        ),
      );
}
