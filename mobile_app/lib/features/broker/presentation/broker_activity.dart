import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'dart:async';

import 'package:flutter/material.dart';
import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/auth_controller.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../community/data/community_repository.dart';
import '../../financial/presentation/receivable_payment_screen.dart';
import '../../financial/data/financial_repository.dart';
import '../../messages/domain/message_models.dart';
import '../../properties/data/property_repository.dart';
import '../../properties/domain/property_details.dart';
import '../data/broker_repository.dart';
import '../domain/broker_models.dart';
import 'broker_workspaces.dart';
import 'customer_followup_sheet.dart';

String brokerMoney(dynamic amount, String currency) => '${brokerNumber(amount).toStringAsFixed(2)} ${currency == 'YER' ? 'ر.ي' : transactionCurrencyLabel(currency)}';

Future<bool> reportBrokerDeal(
  BuildContext context,
  WidgetRef ref,
  int threadId, {
  int? propertyId,
  bool openResult = true,
}) async {
  final scope = ref.read(accountRequestScopeProvider);
  final repository = ref.read(propertyRepositoryProvider);
  final broker = ref.read(brokerRepositoryProvider);
  final amount = await showActorDialog<_DealAmount>(
    context: context,
    ref: ref,
    builder: (_) => _BrokerDealAmountDialog(
      loadProperty: propertyId == null ? null : () => repository.details(propertyId),
      loadQuote: (amount) => broker.previewDeal(threadId, amount: amount),
    ),
  );
  if (amount == null || !context.mounted || !scope.isCurrent) return false;
  try {
    final deal = await _reportWithSaiConsent(context, ref, scope, threadId, amount.manual);
    if (deal == null || !context.mounted || !scope.isCurrent) return false;
    refreshBrokerData(ref);
    if (openResult) {
      await context.push('/broker/deals/${deal.id}');
    } else {
      final message = deal.status == 'pending_customer'
          ? 'أُرسل مبلغ الصفقة للعميل للتأكيد.'
          : 'تم تسجيل الصفقة.';
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(message)));
    }
    return true;
  } catch (error) {
    if (context.mounted && scope.isCurrent) {
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(friendlyApiError(error))));
    }
    return false;
  }
}

enum _DealPriceChoice { advertised, manual }

class _DealAmount {
  const _DealAmount([this.manual]);
  final double? manual;
}

class _BrokerDealAmountDialog extends StatefulWidget {
  const _BrokerDealAmountDialog({required this.loadProperty, required this.loadQuote});
  final Future<PropertyDetails> Function()? loadProperty;
  final Future<BrokerDeal> Function(double?) loadQuote;

  @override
  State<_BrokerDealAmountDialog> createState() => _BrokerDealAmountDialogState();
}

class _BrokerDealAmountDialogState extends State<_BrokerDealAmountDialog> {
  _DealPriceChoice? _choice;
  Future<PropertyDetails>? _property;
  BrokerDeal? _quote;
  Object? _quoteError;
  Timer? _quoteTimer;
  int _quoteRevision = 0;
  bool _loadingQuote = false;
  String _raw = '';

  @override
  void initState() {
    super.initState();
    _property = widget.loadProperty?.call();
  }

  @override
  void dispose() {
    _quoteTimer?.cancel();
    super.dispose();
  }

  double? get _amount {
    final amount = _brokerAmount(_raw);
    return amount != null && amount > 0 && amount <= 9999999999999 &&
            (amount * 100).round() > 0
        ? amount
        : null;
  }

  void _choose(_DealPriceChoice? choice) {
    _choice = choice;
    _refreshQuote();
  }

  void _refreshQuote({bool debounce = false}) {
    _quoteTimer?.cancel();
    final revision = ++_quoteRevision;
    final amount = _choice == _DealPriceChoice.manual ? _amount : null;
    final ready = _choice == _DealPriceChoice.advertised || amount != null;
    setState(() {
      _quote = null;
      _quoteError = null;
      _loadingQuote = ready;
    });
    if (!ready) return;
    Future<void> load() async {
      try {
        final quote = await widget.loadQuote(amount);
        if (!mounted || revision != _quoteRevision) return;
        setState(() {
          _quote = quote;
          _loadingQuote = false;
        });
      } catch (error) {
        if (!mounted || revision != _quoteRevision) return;
        setState(() {
          _quoteError = error;
          _loadingQuote = false;
        });
      }
    }
    if (debounce) {
      _quoteTimer = Timer(const Duration(milliseconds: 240), load);
    } else {
      unawaited(load());
    }
  }

  double? _advertisedPrice(PropertyDetails? property) {
    if (property == null) return null;
    final monthlyRent = property.monthlyRent;
    return property.purpose == 'rent' && monthlyRent != null && monthlyRent > 0
        ? monthlyRent
        : property.editablePrice;
  }

  @override
  Widget build(BuildContext context) => FutureBuilder<PropertyDetails>(
    future: _property,
    builder: (context, snapshot) {
      final enteringAmount = _choice == _DealPriceChoice.manual;
      final property = snapshot.data;
      final quote = _quote;
      final advertised = quote?.listingPrice ?? _advertisedPrice(property);
      final currency = quote?.listingCurrency ?? property?.currency;
      final propertyTitle = quote?.propertyTitle ?? property?.title;
      final purpose = quote?.transactionType ?? property?.purpose;
      final theme = Theme.of(context);
      final scheme = theme.colorScheme;

      return AlertDialog(
        title: AppText('مبلغ الصفقة', textAlign: TextAlign.center,
            style: theme.textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w800)),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              if (propertyTitle != null)
                Chip(label: Text(propertyTitle), backgroundColor: scheme.surfaceContainerHigh),
              RadioListTile<_DealPriceChoice>(
                contentPadding: EdgeInsets.zero,
                title: const AppText('بنفس السعر المعروض'),
                value: _DealPriceChoice.advertised,
                groupValue: _choice,
                onChanged: _choose,
              ),
              RadioListTile<_DealPriceChoice>(
                contentPadding: EdgeInsets.zero,
                title: const AppText('إدخال المبلغ'),
                value: _DealPriceChoice.manual,
                groupValue: _choice,
                onChanged: _choose,
              ),
              if (enteringAmount) ...[
                TextFormField(
                  initialValue: _raw,
                  onChanged: (value) {
                    _raw = value;
                    _refreshQuote(debounce: true);
                  },
                  keyboardType: const TextInputType.numberWithOptions(decimal: true),
                  decoration: InputDecoration(
                    labelText: purpose == 'rent' ? 'الإيجار الشهري' : 'مبلغ البيع',
                    errorText: _raw.trim().isNotEmpty && _amount == null
                        ? 'أدخل مبلغًا صحيحًا.'
                        : null,
                  ),
                ),
                if (advertised != null && currency != null) ...[
                  const SizedBox(height: 8),
                  AppText('السعر المعروض ${moneyLabel(advertised, currency)}',
                      style: TextStyle(color: scheme.onSurfaceVariant)),
                ],
              ],
              if (_loadingQuote) ...[
                const SizedBox(height: 12),
                const LinearProgressIndicator(),
              ],
              if (_quoteError != null) ...[
                const SizedBox(height: 10),
                Text(friendlyApiError(_quoteError!), textAlign: TextAlign.center),
                TextButton(onPressed: _refreshQuote, child: const AppText('إعادة المحاولة')),
              ],
              if (quote != null) ...[
                const Divider(height: 24),
                _QuoteAmounts(quote: quote),
              ],
            ],
          ),
        ),
        actions: [
          AppButton(label: 'إلغاء', style: AppButtonStyle.outlined, onPressed: () => Navigator.pop(context)),
          AppButton(
            label: 'تسجيل الصفقة',
            onPressed: quote != null
                ? () => Navigator.pop(context, _DealAmount(enteringAmount ? _amount : null))
                : null,
          ),
        ],
      );
    },
  );
}

class _QuoteAmounts extends StatelessWidget {
  const _QuoteAmounts({required this.quote});
  final BrokerDeal quote;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final currency = quote.saiCurrency ?? quote.currency;
    final debtor = quote.debtorLabel;
    return Column(children: [
      Container(
        decoration: BoxDecoration(
          color: scheme.primaryContainer,
          borderRadius: BorderRadius.circular(9),
        ),
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
        child: Column(children: [
          if (quote.saiRatePercent != null && quote.saiRatePercent! > 0)
            _DealResultRow('نسبة السعي', '${formatMoneyAmount(quote.saiRatePercent!)}%'),
          if (quote.saiAmount != null)
            _DealResultRow('إجمالي السعي', moneyLabel(quote.saiAmount!, currency)),
          if (quote.advertiserSaiShareAmount != null && quote.advertiserSaiShareAmount! > 0)
            _DealResultRow('حصة الدلال', moneyLabel(quote.advertiserSaiShareAmount!, currency)),
          if (quote.platformShareAmount != null)
            _DealResultRow(debtor == 'الدلال' ? 'حصة المنصة' : 'مستحق المنصة',
                moneyLabel(quote.platformShareAmount!, currency)),
        ]),
      ),
      if (debtor != null) ...[
        const SizedBox(height: 4),
        AppText('مستحق المنصة على $debtor', english: 'Due on $debtor', style: TextStyle(color: scheme.onSurfaceVariant)),
      ],
    ]);
  }
}

Future<BrokerDeal?> _reportWithSaiConsent(BuildContext context, WidgetRef ref, AccountRequestScope scope, int threadId, double? amount) async {
  final repository = ref.read(brokerRepositoryProvider);
  try { return await repository.reportDeal(threadId, amount: amount); }
  on DioException catch (error) {
    final body = error.response?.data;
    if (error.response?.statusCode != 409 || body is! Map || body['code'] != 'sai_consent_required') rethrow;
    final data = body['data'];
    if (data is! Map || data['property_id'] is! int || data['sai_term_id'] is! int || data['text'] is! String || !context.mounted || !scope.isCurrent) rethrow;
    final accepted = await showActorDialog<bool>(context: context, ref: ref, builder: (dialog) => AlertDialog(
      title: const AppText('إقرار السعي لهذه المحادثة'),
      content: SingleChildScrollView(child: Text(data['text'] as String)),
      actions: [TextButton(onPressed: () => Navigator.pop(dialog, false), child: const AppText('ليس الآن')),
        AppButton(label: 'أوافق وأتابع', onPressed: () => Navigator.pop(dialog, true))],
    ));
    if (accepted != true || !context.mounted || !scope.isCurrent) return null;
    await ref.read(financialRepositoryProvider).attestSai(data['property_id'] as int, saiTermId: data['sai_term_id'] as int);
    if (!context.mounted || !scope.isCurrent) return null;
    return repository.reportDeal(threadId, amount: amount);
  }
}

double? _brokerAmount(String text) {
  const arabic = '٠١٢٣٤٥٦٧٨٩';
  var value = text.trim().replaceAll(',', '').replaceAll('٬', '').replaceAll('٫', '.');
  for (var i = 0; i < 10; i++) { value = value.replaceAll(arabic[i], '$i'); }
  final parsed = double.tryParse(value);
  return parsed?.isFinite == true ? parsed : null;
}

class BrokerActivityScreen extends ConsumerWidget {
  const BrokerActivityScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final account = ref.watch(accountRequestScopeProvider);
    return BrokerScaffold(
      appBar: const AppAppBar(title: 'نشاطي'),
      body: account.isCurrent ? BrokerDealsList(key: ValueKey(account)) : const AppLoadingState(),
    );
  }
}

class BrokerDealsList extends ConsumerStatefulWidget {
  const BrokerDealsList({super.key});
  @override
  ConsumerState<BrokerDealsList> createState() => _BrokerDealsListState();
}
class _BrokerDealsListState extends ConsumerState<BrokerDealsList> {
  final List<BrokerDeal> _items = [];
  bool _loading = true, _more = false;
  int _page = 0;
  int _loadVersion = 0;
  String? _error;
  @override
  void initState() { super.initState(); Future.microtask(_load); }
  Future<void> _load({bool next = false}) async {
    if (!mounted) return;
    final version = ++_loadVersion;
    setState(() { _loading = true; _error = null; });
    AccountRequestScope? scope;
    try {
      await ref.read(authControllerProvider.future);
      if (!mounted || version != _loadVersion) return;
      final request = ref.read(accountRequestScopeProvider);
      scope = request;
      final page = await ref.read(brokerRepositoryProvider).activity(page: next ? _page + 1 : 1);
      if (!mounted || !request.isCurrent || version != _loadVersion) return;
      setState(() {
        if (!next) _items.clear();
        final currentIds = _items.map((item) => item.id).toSet();
        _items.addAll(page.items.where((item) => currentIds.add(item.id)));
        _page = page.page;
        _more = page.hasMore;
        _loading = false;
      });
    } catch (error) {
      if (mounted && scope?.isCurrent != false && version == _loadVersion) {
        setState(() { _loading = false; _error = friendlyApiError(error); });
      }
    }
  }

  Future<void> _openResult(BrokerDeal deal) async {
    final scope = ref.read(accountRequestScopeProvider);
    await showActorDialog<void>(context: context, ref: ref, builder: (_) => BrokerDealScreen._dialog(
      id: deal.id,
      onDealChanged: (updated) {
        if (!mounted || !scope.isCurrent) return;
        final index = _items.indexWhere((item) => item.id == updated.id);
        if (index >= 0) setState(() => _items[index] = updated);
      },
    ));
  }

  @override
  Widget build(BuildContext context) {
    final viewer = ref.watch(authControllerProvider.select((state) => state.asData?.value?.id));
    return RefreshIndicator(onRefresh: () => _load(), child: ListView(
      key: const ValueKey('broker-activity-deals'),
      padding: const EdgeInsets.all(16), physics: const AlwaysScrollableScrollPhysics(), children: [
        for (final deal in _items) Padding(key: ValueKey(deal.id), padding: const EdgeInsets.only(bottom: 10), child: BrokerPanel(child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(deal.propertyTitle, style: Theme.of(context).textTheme.titleMedium),
          Text('${deal.otherPartyName(viewer)} · ${deal.statusLabel}'),
          AppText(deal.transactionType == 'rent'
            ? 'الإيجار الشهري: ${brokerMoney(deal.amount, deal.currency)}'
            : brokerMoney(deal.amount, deal.currency)),
          const SizedBox(height: 8),
          AppButton(label: 'عرض النتيجة', compact: true, onPressed: () => _openResult(deal)),
        ]))),
        if (_loading) const AppLoadingState(),
        if (_error != null) AppErrorState(message: _error!, onRetry: () => _load()),
        if (!_loading && _error == null && _items.isEmpty) const Padding(padding: EdgeInsets.all(24), child: AppText('ستظهر هنا نتائج صفقاتك بعد تسجيلها من محادثة العميل.')),
        if (_more && !_loading) AppButton(label: 'عرض المزيد', onPressed: () => _load(next: true)),
      ],
    ));
  }
}

class BrokerDealScreen extends ConsumerStatefulWidget {
  const BrokerDealScreen({required this.id, super.key}) : _inDialog = false, _onDealChanged = null;
  const BrokerDealScreen._dialog({required this.id, required ValueChanged<BrokerDeal> onDealChanged})
      : _inDialog = true, _onDealChanged = onDealChanged;

  final int id;
  final bool _inDialog;
  final ValueChanged<BrokerDeal>? _onDealChanged;
  @override
  ConsumerState<BrokerDealScreen> createState() => _BrokerDealScreenState();
}
class _BrokerDealScreenState extends ConsumerState<BrokerDealScreen> {
  bool _busy = false;
  (AccountRequestScope, int, int)? _scheduledView;

  void _recordDisplayedDeal(BrokerDeal deal) {
    final revision = deal.advertiserViewRevision;
    if (revision == null || revision <= 0) return;
    final scope = ref.read(accountRequestScopeProvider);
    final view = (scope, deal.id, revision);
    if (_scheduledView == view) return;
    _scheduledView = view;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted || widget.id != deal.id || !scope.isCurrent ||
          ModalRoute.of(context)?.isCurrent == false) {
        if (_scheduledView == view) _scheduledView = null;
        return;
      }
      unawaited(_markDealSeen(scope, deal.id, revision));
    });
  }

  Future<void> _markDealSeen(AccountRequestScope scope, int id, int revision) async {
    try {
      await ref.read(brokerRepositoryProvider).markDealSeen(id, revision);
      if (mounted && scope.isCurrent) ref.invalidate(brokerWorkspaceProvider);
    } catch (_) {
      // An unrecorded view can be retried when the deal is opened again.
    }
  }

  Future<void> _decide(BrokerDeal deal, bool yes) async {
    final scope = ref.read(accountRequestScopeProvider);
    final amount = brokerMoney(deal.amount, deal.currency);
    final confirmingAmount = deal.priceConfirmationRequired;
    final ok = await showActorDialog<bool>(
      context: context,
      ref: ref,
      builder: (dialog) => AlertDialog(
        title: AppText(confirmingAmount
            ? (yes ? 'تأكيد المبلغ' : 'رفض المبلغ')
            : (yes ? 'هل تمت الصفقة؟' : 'لم تتم الصفقة؟')),
        content: AppText(confirmingAmount
            ? (yes ? 'هل تؤكد المبلغ $amount؟' : 'سيُحال اختلاف المبلغ إلى الدعم للمراجعة.')
            : (yes
                ? 'أكد فقط إن تم البيع أو التأجير بالفعل. سيُحسب الإنجاز ويُفتح التقييم وفق شروط السعي المحفوظة.'
                : 'سيسجل رفضك ويحيل النتيجة للدعم للمراجعة، دون احتساب صفقة أو مستحق جديد.')),
        actions: [
          TextButton(onPressed: () => Navigator.pop(dialog, false), child: const AppText('رجوع')),
          AppButton(
            label: confirmingAmount
                ? (yes ? 'أؤكد المبلغ' : 'أرفض المبلغ')
                : (yes ? 'نعم، تمت' : 'لم تتم'),
            onPressed: () => Navigator.pop(dialog, true),
          ),
        ],
      ),
    );
    if (ok != true || !mounted || !scope.isCurrent) return;
    setState(() => _busy = true);
    try {
      final deal = await ref.read(brokerRepositoryProvider).decide(widget.id, yes);
      if (!mounted || !scope.isCurrent) return;
      widget._onDealChanged?.call(deal);
      refreshBrokerData(ref);
      ref.invalidate(brokerDealProvider(widget.id));
    } catch (e) {
      if (mounted && scope.isCurrent) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(friendlyApiError(e))));
    } finally {
      if (mounted && scope.isCurrent) setState(() => _busy = false);
    }
  }
  Future<void> _rate(BrokerDeal deal) async {
    int stars = 0;
    String note = '';
    final scope = ref.read(accountRequestScopeProvider);
    final chosen = await showActorDialog<int>(context: context, ref: ref, builder: (c) => StatefulBuilder(builder: (c, change) => AlertDialog(
      title: const AppText('قيّم تجربتك مع المعلن'),
      content: SingleChildScrollView(child: Column(mainAxisSize: MainAxisSize.min, children: [
        Wrap(children: [for (var i = 1; i <= 5; i++) IconButton(tooltip: '$i نجوم', onPressed: () => change(() => stars = i), icon: Icon(i <= stars ? Icons.star : Icons.star_border, color: Colors.amber, size: 28))]),
        TextField(onChanged: (value) => note = value, maxLength: 1000, maxLines: 3, decoration: const InputDecoration(label: AppText('تعليق اختياري'))),
      ])), actions: [TextButton(onPressed: () => Navigator.pop(c), child: const AppText('إلغاء')),
        AppButton(label: 'حفظ التقييم', onPressed: stars == 0 ? null : () => Navigator.pop(c, stars))],
    )));
    final comment = note;
    if (chosen == null || !mounted || !scope.isCurrent) return;
    setState(() => _busy = true);
    try { await ref.read(communityRepositoryProvider).rateAdvertiser(advertiserId: deal.advertiserId, rating: chosen, propertyId: deal.propertyId, comment: comment);
      if (!mounted || !scope.isCurrent) return;
      ref.invalidate(brokerProfileProvider(deal.advertiserId)); ref.invalidate(brokerDirectoryProvider);
      ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: AppText('تم حفظ تقييمك.')));
    } catch (e) { if (mounted && scope.isCurrent) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(friendlyApiError(e)))); }
    finally { if (mounted && scope.isCurrent) setState(() => _busy = false); }
  }

  void _openSupport(BrokerDeal deal) {
    final router = GoRouter.of(context);
    if (widget._inDialog) Navigator.pop(context);
    router.push(deal.canViewSupportCase ? '/support?case=${deal.supportCaseId}' : '/support');
  }

  List<Widget> _actions(BrokerDeal deal) => [
    if (deal.canConfirm) ...[
      AppText(deal.priceConfirmationRequired
          ? 'هل توافق على ${deal.transactionType == 'rent' ? 'الإيجار الشهري' : 'مبلغ البيع'} ${brokerMoney(deal.amount, deal.currency)}؟'
          : 'هل تم البيع أو التأجير فعلًا مع هذا المعلن؟'),
      const SizedBox(height: 12),
      AppButton(
        label: deal.priceConfirmationRequired ? 'أوافق على المبلغ' : 'نعم، تمت الصفقة',
        loading: _busy,
        expand: true,
        onPressed: _busy ? null : () => _decide(deal, true),
      ),
      const SizedBox(height: 10),
      AppButton(
        label: deal.priceConfirmationRequired ? 'لا أوافق على المبلغ' : 'لم تتم الصفقة',
        expand: true,
        style: deal.priceConfirmationRequired ? AppButtonStyle.outlined : AppButtonStyle.filled,
        onPressed: _busy ? null : () => _decide(deal, false),
      ),
    ],
    if (deal.canRate) AppButton(label: 'تقييم المعلن', icon: Icons.star_outline, expand: true, onPressed: _busy ? null : () => _rate(deal)),
    if (!widget._inDialog && deal.status == 'pending_customer' && !deal.canConfirm)
      AppText(deal.priceConfirmationRequired
          ? 'أُرسل مبلغ الصفقة للعميل للتأكيد.'
          : 'تم إرسال طلب تأكيد النتيجة للعميل. لن تُحتسب حتى يؤكدها.'),
    if (deal.supportCaseId != null)
      AppButton(label: 'متابعة مراجعة الدعم', onPressed: () => _openSupport(deal)),
  ];

  void _openReceivable(int id) {
    final router = GoRouter.of(context);
    if (widget._inDialog) Navigator.of(context).pop();
    router.push('/finance/receivables/$id');
  }

  Widget _platformDue(BrokerDeal deal) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final debtor = deal.debtorLabel;
    final id = deal.receivableId;
    final dueStatus = switch (deal.platformDueStatus) {
      'paid' || 'settled' => 'تم سداد المستحق',
      'pending_review' => 'إثبات السداد قيد التحقق',
      'pending_payment' => 'بانتظار السداد',
      _ => null,
    };
    return BrokerPanel(child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      AppText('مستحق المنصة',
          style: theme.textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w800)),
      const Divider(),
      _DealResultRow(
        debtor == null ? 'المبلغ' : 'على $debtor',
        moneyLabel(deal.platformShareAmount!, deal.saiCurrency ?? deal.currency),
      ),
      if (dueStatus != null)
        Align(
          alignment: AlignmentDirectional.centerStart,
          child: Chip(
            label: Text(dueStatus),
            backgroundColor: deal.platformDueStatus == 'pending_payment' &&
                    theme.brightness == Brightness.light
                ? const Color(0xFFFFEDD5)
                : scheme.primaryContainer,
          ),
        ),
      if (id != null && deal.platformDueStatus == 'pending_payment')
        AppButton(
          label: 'الانتقال للسداد',
          expand: true,
          onPressed: () => _openReceivable(id),
        ),
    ]));
  }

  Widget _resultDetails(BrokerDeal deal) {
    final viewer = ref.watch(authControllerProvider.select((state) => state.asData?.value?.id));
    final scheme = Theme.of(context).colorScheme;
    final localizations = MaterialLocalizations.of(context);
    final rate = deal.saiRatePercent;
    final confirmedAt = deal.confirmedAt;
    final resultStatus = switch ((deal.status, deal.transactionType)) {
      ('confirmed', 'rent') => 'صفقة إيجار مؤكدة',
      ('confirmed', 'sale') => 'صفقة بيع مؤكدة',
      _ => deal.statusLabel,
    };
    final payment = switch (deal.saiPaymentStatus) {
      'confirmed' => 'تم تأكيد الدفع',
      'waiting_payment' => 'بانتظار الدفع',
      'proof_submitted' || 'under_review' => 'إثبات الدفع قيد المراجعة',
      'correction_required' => 'إثبات الدفع يحتاج تصحيحًا',
      'rejected' => 'رُفض إثبات الدفع',
      _ => null,
    };

    return Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Text(deal.propertyTitle,
          style: Theme.of(context).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w800)),
      const SizedBox(height: 4),
      Text(deal.otherPartyName(viewer)),
      const SizedBox(height: 8),
      Align(alignment: AlignmentDirectional.centerStart, child: DecoratedBox(
        decoration: BoxDecoration(color: scheme.primaryContainer, borderRadius: BorderRadius.circular(8)),
        child: Padding(padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
          child: Text(resultStatus,
            style: TextStyle(color: scheme.onPrimaryContainer, fontWeight: FontWeight.w700))),
      )),
      const SizedBox(height: 12),
      const Divider(height: 1),
      _DealResultRow('سعر الإعلان', _resultMoney(deal.listingPrice, deal.listingCurrency, localizations)),
      _DealResultRow(deal.transactionType == 'rent' ? 'الإيجار الشهري المسجل' : 'السعر المتفق عليه',
          _resultMoney(deal.amount > 0 ? deal.amount : null, deal.currency, localizations)),
      if (deal.saiAmount != null && deal.saiCurrency?.isNotEmpty == true)
        _DealResultRow('مبلغ السعي', _resultMoney(deal.saiAmount, deal.saiCurrency, localizations)),
      if (rate != null) _DealResultRow('نسبة السعي', '${_resultNumber(rate, localizations)}%'),
      if (payment != null) _DealResultRow('حالة دفع السعي', payment),
      if (deal.status == 'confirmed' && confirmedAt != null)
        _DealResultRow('تاريخ التأكيد', localizations.formatCompactDate(confirmedAt.toLocal())),
    ]);
  }

  String _resultMoney(double? amount, String? currency, MaterialLocalizations localizations) =>
      amount == null || currency == null || currency.isEmpty
      ? 'غير مسجل'
      : '${_resultNumber(amount, localizations)} ${currency == 'YER' ? 'ر.ي' : transactionCurrencyLabel(currency)}';

  String _resultNumber(double number, MaterialLocalizations localizations) {
    final parts = number.toStringAsFixed(2).split('.');
    final integer = int.tryParse(parts.first);
    if (integer == null) return number.toString();
    final whole = localizations.formatDecimal(integer);
    final decimals = parts.last;
    return decimals == '00' ? whole : '$whole.$decimals';
  }

  @override
  Widget build(BuildContext context) {
    final content = ref.watch(brokerDealProvider(widget.id)).when(
      loading: () => widget._inDialog
          ? const SizedBox(height: 72, child: Center(child: CircularProgressIndicator()))
          : const AppLoadingState(),
      error: (error, _) {
        final message = friendlyApiError(error);
        void retry() => ref.invalidate(brokerDealProvider(widget.id));
        if (!widget._inDialog) return AppErrorState(message: message, onRetry: retry);
        return Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text(message),
          const SizedBox(height: 8),
          AppButton(label: 'إعادة المحاولة', onPressed: retry),
        ]);
      },
      data: (deal) {
        _recordDisplayedDeal(deal);
        if (widget._inDialog) {
          return Column(mainAxisSize: MainAxisSize.min, children: [
            _resultDetails(deal),
            if ((deal.platformShareAmount ?? 0) > 0) ...[
              const SizedBox(height: 12),
              _platformDue(deal),
            ],
            ..._actions(deal),
          ]);
        }

        return ListView(padding: const EdgeInsets.all(16), children: [
          BrokerPanel(child: _resultDetails(deal)),
          if ((deal.platformShareAmount ?? 0) > 0) ...[
            const SizedBox(height: 12),
            _platformDue(deal),
          ],
          const SizedBox(height: 16),
          ..._actions(deal),
          const SizedBox(height: 12),
          AppButton(label: 'فتح المحادثة', icon: Icons.chat_bubble_outline, style: AppButtonStyle.outlined,
              onPressed: () => context.push('/messages/${deal.threadId}')),
        ]);
      },
    );
    if (!widget._inDialog) return BrokerScaffold(appBar: const AppAppBar(title: 'نتيجة الصفقة'), body: content);

    return AppDirectionality( child: AlertDialog(
      key: const ValueKey('broker-deal-result-dialog'),
      backgroundColor: Theme.of(context).colorScheme.surface,
      scrollable: true,
      title: const AppText('نتيجة الصفقة'),
      content: SizedBox(width: 392, child: content),
      actionsAlignment: MainAxisAlignment.center,
      actions: [AppButton(label: 'إغلاق', onPressed: () => Navigator.pop(context))],
    ));
  }
}

class _DealResultRow extends StatelessWidget {
  const _DealResultRow(this.label, this.value);
  final String label;
  final String value;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 5),
    child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
      Expanded(child: Text(label)),
      const SizedBox(width: 12),
      Expanded(child: Text(value, textAlign: TextAlign.end, style: const TextStyle(fontWeight: FontWeight.w600))),
    ]),
  );
}

class BrokerConversationTools extends ConsumerWidget {
  const BrokerConversationTools({required this.thread, this.compact = false, super.key});
  final MessageThreadSummary thread;
  final bool compact;

  Future<void> _openClassification(BuildContext context, WidgetRef ref, String stage) async {
    final selected = await showActorModalBottomSheet<String>(
      context: context,
      ref: ref,
      useSafeArea: true,
      isScrollControlled: true,
      builder: (sheet) => SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(20),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              AppText('تصنيف العميل', style: Theme.of(sheet).textTheme.titleMedium),
              const SizedBox(height: 10),
              CustomerStageChoices(
                stage: stage,
                supportsClassification: thread.customerStageClassificationV2,
                onSelected: (value) => Navigator.pop(sheet, value),
              ),
            ],
          ),
        ),
      ),
    );
    if (selected != null && context.mounted) {
      await saveCustomerStage(context, ref, thread.operationalId, selected);
    }
  }

  Widget _compactMenu(BuildContext context, WidgetRef ref, String stage, BrokerDeal? deal, bool dealsLoaded) {
    final scope = ref.read(accountRequestScopeProvider);
    final manage = thread.canManageCustomer && thread.propertyId != null;
    return PopupMenuButton<String>(
      key: const ValueKey('conversation-actions'), tooltip: 'خيارات المحادثة',
      icon: const Icon(Icons.more_vert),
      itemBuilder: (_) => [
        PopupMenuItem(value: 'deal', enabled: deal != null || (manage && dealsLoaded && stage != 'completed'),
          child: const AppText('تسجيل نتيجة الصفقة')),
        PopupMenuItem(value: 'classify', enabled: manage && stage != 'completed',
          child: const AppText('تصنيف العميل', key: ValueKey('conversation-classification'))),
        PopupMenuItem(value: 'note', enabled: manage,
          child: const AppText('ملاحظة', key: ValueKey('conversation-note'))),
        PopupMenuItem(value: 'reminder', enabled: manage,
          child: const AppText('تذكير', key: ValueKey('conversation-reminder'))),
      ],
      onSelected: (value) {
        if (!context.mounted || !scope.isCurrent) return;
        if (value == 'deal' && deal != null) {
          context.push('/broker/deals/${deal.id}');
        } else if (manage) {
          switch (value) {
            case 'deal':
              if (dealsLoaded && stage != 'completed') {
                reportBrokerDeal(context, ref, thread.operationalId, propertyId: thread.propertyId);
              }
            case 'classify':
              if (stage != 'completed') _openClassification(context, ref, stage);
            case 'note':
              editCustomerFollowup(context, ref, thread.operationalId, part: FollowupPart.note);
            case 'reminder':
              editCustomerFollowup(context, ref, thread.operationalId, part: FollowupPart.reminder);
          }
        }
      },
    );
  }

  Future<void> _openManagement(BuildContext context, WidgetRef ref, BrokerDeal? deal,
      String stage, {required bool dealsLoaded}) async {
    final scope = ref.read(accountRequestScopeProvider);
    final selected = await AppBottomSheet.show<String>(context, builder: (sheet) => SafeArea(
      child: SingleChildScrollView(
        padding: const EdgeInsets.all(20),
        child: Column(mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            AppText(thread.canManageCustomer ? 'إدارة العميل' : 'نتيجة الصفقة',
              style: Theme.of(sheet).textTheme.titleMedium),
            const SizedBox(height: 12),
            if (thread.canManageCustomer && stage != 'completed') ...[
              AppText('تصنيف العميل', style: Theme.of(sheet).textTheme.titleSmall),
              const SizedBox(height: 6),
              CustomerStageChoices(
                stage: stage,
                supportsClassification: thread.customerStageClassificationV2,
                onSelected: (stage) => Navigator.pop(sheet, stage),
              ),
              const Divider(),
            ],
            if (deal != null) ListTile(
              contentPadding: EdgeInsets.zero,
              leading: const Icon(Icons.handshake_outlined),
              title: Text(deal.resultActionLabel),
              subtitle: Text(deal.statusLabel),
              onTap: () {
                Navigator.pop(sheet);
                if (context.mounted && scope.isCurrent) context.push('/broker/deals/${deal.id}');
              },
            ),
            if (thread.canManageCustomer) ...[
              if (dealsLoaded && deal == null && stage != 'completed') ListTile(
                contentPadding: EdgeInsets.zero,
                leading: const Icon(Icons.check_circle_outline),
                title: const AppText('تسجيل نتيجة الصفقة'),
                onTap: () {
                  Navigator.pop(sheet);
                  if (context.mounted && scope.isCurrent) {
                    reportBrokerDeal(context, ref, thread.operationalId, propertyId: thread.propertyId);
                  }
                },
              ),
              ListTile(
                contentPadding: EdgeInsets.zero,
                leading: const Icon(Icons.event_note_outlined),
                title: const AppText('ملاحظة وتذكير'),
                onTap: () {
                  Navigator.pop(sheet);
                  if (context.mounted && scope.isCurrent) editCustomerFollowup(context, ref, thread.operationalId);
                },
              ),
              ListTile(
                contentPadding: EdgeInsets.zero,
                leading: const Icon(Icons.person_outline),
                title: const AppText('متابعة العميل'),
                onTap: () {
                  Navigator.pop(sheet);
                  if (context.mounted && scope.isCurrent) context.push('/broker/customers?property=${thread.propertyId}');
                },
              ),
            ],
          ]),
      ),
    ));
    if (selected != null && context.mounted && scope.isCurrent) {
      await saveCustomerStage(context, ref, thread.operationalId, selected);
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (thread.propertyId == null && !compact) {
      return const SizedBox.shrink();
    }
    final dealData = thread.propertyId == null ? null : ref.watch(brokerThreadDealProvider(thread.operationalId)).asData;
    final deal = dealData?.value;
    final stage = deal?.status == 'confirmed' ? 'completed' : thread.leadStage;
    if (compact) return _compactMenu(context, ref, stage, deal, dealData != null);
    if (!thread.canManageCustomer && deal == null) return const SizedBox.shrink();

    final stageLabel = brokerLeadLabels[stage];
    return Align(alignment: AlignmentDirectional.centerStart, child: Wrap(
      spacing: 8,
      crossAxisAlignment: WrapCrossAlignment.center,
      children: [
        TextButton.icon(
          key: const ValueKey('conversation-manage-customer'),
          icon: const Icon(Icons.tune, size: 18),
          label: AppText(thread.canManageCustomer ? 'إدارة العميل' : 'نتيجة الصفقة'),
          onPressed: () => _openManagement(context, ref, deal, stage, dealsLoaded: dealData != null),
        ),
        if (thread.canManageCustomer && stageLabel != null)
          AppStatusBadge(label: stageLabel,
            tone: stage == 'completed' ? AppStatusTone.success : AppStatusTone.info),
      ],
    ));
  }
}

class BrokerFinanceScreen extends ConsumerWidget {
  const BrokerFinanceScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);
    return BrokerScaffold(
      appBar: const AppAppBar(title: 'مستحقات المنصة'),
      body: ref.watch(brokerFinanceProvider).when(
        loading: () => const AppLoadingState(),
        error: (error, _) => AppErrorState(
          message: friendlyApiError(error),
          onRetry: () => ref.invalidate(brokerFinanceProvider),
        ),
        data: (data) {
          final dues = brokerRows(data['receivables']).where((due) =>
            brokerNumber(due['remaining_amount']) > 0 && due['status'] != 'paid');
          return RefreshIndicator(
            onRefresh: () async {
              ref.invalidate(brokerFinanceProvider);
              try {
                await ref.read(brokerFinanceProvider.future);
              } catch (_) {
                // The page renders the error and offers retry.
              }
            },
            child: ListView(
              physics: const AlwaysScrollableScrollPhysics(),
              padding: const EdgeInsets.all(16),
              children: [
                for (final balance in brokerRows(data['balances']))
                  Padding(
                    padding: const EdgeInsets.only(bottom: 12),
                    child: BrokerPanel(child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        AppText('المستحق: ${brokerMoney(balance['open'], '${balance['currency']}')}',
                          style: theme.textTheme.titleMedium),
                        AppText('المدفوع: ${brokerMoney(balance['paid'], '${balance['currency']}')}'),
                      ],
                    )),
                  ),
                if (dues.isNotEmpty)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 12),
                    child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Icon(Icons.info_outline, size: 16, color: theme.colorScheme.error),
                      const SizedBox(width: 6),
                      Expanded(child: AppText(
                        'يصلك تذكير كل ٢٤ ساعة حتى تأكيد سداد المستحق.',
                        style: theme.textTheme.bodySmall?.copyWith(color: theme.colorScheme.error),
                      )),
                    ]),
                  ),
                for (final due in dues)
                  _BrokerReceivableCard(due: due),
                if (dues.isEmpty)
                  const Padding(
                    padding: EdgeInsets.all(24),
                    child: AppText('لا توجد مستحقات متبقية حاليًا.'),
                  ),
              ],
            ),
          );
        },
      ),
    );
  }
}

class _BrokerReceivableCard extends ConsumerWidget {
  const _BrokerReceivableCard({required this.due});
  final Map<String, dynamic> due;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final status = due['status'];
    final isRent = due['transaction_type'] == 'rent';
    final amountLabel = switch (due['transaction_type']) {
      'sale' => 'إجمالي سعر العقار',
      'rent' => 'الإيجار الشهري',
      _ => 'المبلغ المعتمد للصفقة',
    };
    final basis = isRent ? due['monthly_basis_amount'] ?? due['basis_amount'] : due['basis_amount'];
    final deadline = DateTime.tryParse('${due['due_at'] ?? ''}')?.toLocal();
    final currency = '${due['currency'] ?? 'YER'}';
    final title = '${due['property_title'] ?? 'العقار'}';
    final localizations = MaterialLocalizations.of(context);
    final remaining = brokerNumber(due['remaining_amount']);
    return Padding(
      padding: const EdgeInsets.only(bottom: 12),
      child: BrokerPanel(child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text(title, style: Theme.of(context).textTheme.titleMedium),
        AppText('المرجع: ${due['reference']}'),
        Text('$amountLabel: ${brokerMoney(basis, currency)}'),
        AppText('إجمالي السعي: ${brokerMoney(due['sai_amount'], currency)}'),
        AppText('حصة المنصة: ${brokerMoney(due['amount_total'], currency)}'),
        AppText('المتبقي: ${brokerMoney(remaining, currency)}'),
        if (status == 'under_review') const AppText('إثبات السداد قيد التحقق'),
        if (status == 'disputed') const AppText('قيد مراجعة الدعم'),
        if (deadline != null)
          AppText('موعد السداد: ${localizations.formatCompactDate(deadline)} · '
              '${localizations.formatTimeOfDay(TimeOfDay.fromDateTime(deadline))}'),
        if (status == 'open' || status == 'overdue') ...[
          const SizedBox(height: 8),
          AppButton(label: 'سداد مستحقات المنصة', compact: true, onPressed: () async {
            final scope = ref.read(accountRequestScopeProvider);
            if (!scope.isCurrent) return;
            await Navigator.of(context).push(MaterialPageRoute<bool>(
              builder: (_) => ReceivablePaymentScreen(
                receivableId: brokerInt(due['id']),
                remainingAmount: remaining,
                currency: currency,
                propertyTitle: title,
                requestScope: scope,
              ),
            ));
            if (context.mounted && scope.isCurrent) refreshBrokerData(ref);
          }),
        ],
      ])),
    );
  }
}
