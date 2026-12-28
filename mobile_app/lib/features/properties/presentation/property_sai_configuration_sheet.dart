import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import '../../../core/widgets/public_policy_links.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/app_components.dart';
import '../data/property_repository.dart';
import '../domain/property_sai.dart';
import 'listing_sai_section.dart';

/// Returns true only when the listing has sai terms that may proceed to review.
/// A professional explicitly rejecting the server's platform condition is persisted
/// as a rejected term version and returns false, so publication stays blocked.
Future<bool> showPropertySaiConfigurationSheet(
  BuildContext context, {
  required PropertyRepository repository,
  required int propertyId,
  required String purpose,
  required double basis,
  String currency = 'YER',
}) async {
  final initial = await repository.saiForEditor(propertyId);
  if (initial.management == null) throw StateError('تعذر تحميل سياسة السعي. أعد المحاولة.');
  final policy = await repository.saiPolicy(purpose);
  if (!context.mounted) return false;

  return await AppBottomSheet.show<bool>(
        context,
        builder: (sheetContext) => _SaiConfigurationBody(
          repository: repository,
          propertyId: propertyId,
          purpose: purpose,
          basis: basis,
          initial: initial,
          policy: policy,
          currency: currency,
        ),
      ) ??
      false;
}

class _SaiConfigurationBody extends StatefulWidget {
  const _SaiConfigurationBody({
    required this.repository,
    required this.propertyId,
    required this.purpose,
    required this.initial,
    required this.policy,
    required this.basis,
    required this.currency,
  });

  final PropertyRepository repository;
  final int propertyId;
  final String purpose;
  final PropertySaiEnvelope initial;
  final PropertySaiManagement policy;
  final double basis;
  final String currency;

  @override
  State<_SaiConfigurationBody> createState() => _SaiConfigurationBodyState();
}

class _SaiConfigurationBodyState extends State<_SaiConfigurationBody> {
  late final TextEditingController _rateController;
  late final TextEditingController _amountController;
  String _amountType = 'fixed';
  String? _payer;
  bool _busy = false;
  String? _error;
  bool _preserve = false, _chosen = false;
  PropertySaiManagement get management => _preserve ? widget.initial.management! : widget.policy;

  bool get isSale => widget.purpose == 'sale';
  bool get historicalFixed => _preserve && management.hasHistoricalFixedTerms;
  double get enteredRate => parseSaiNumber(_rateController.text) ?? double.nan;
  double get enteredAmount => parseSaiNumber(_amountController.text) ?? double.nan;
  bool get fixed => !historicalFixed && _amountType == 'fixed';
  PropertySaiQuote? get quote => PropertySaiQuote.calculate(management, historicalFixed ? (management.effectiveFixedRate ?? double.nan) : enteredRate, widget.basis,
      fixedAmount: fixed ? enteredAmount : null, purpose: widget.purpose, menuSelection: true, keepConfiguredShare: _preserve);
  bool get custom => !historicalFixed && quote != null && !quote!.fallback;

  @override
  void initState() {
    super.initState();
    _preserve = widget.initial.management!.confirmedFor(widget.purpose, widget.currency, widget.basis);
    _chosen = _preserve;
    final currentRequested = _preserve ? management.requestedBrokerRatePercent : null;
    _rateController = TextEditingController(
      text: currentRequested == null ? '' : _formatRate(currentRequested),
    );
    _amountType = _preserve ? management.selectionAmountType ?? management.amountType : 'fixed';
    final amount = _preserve ? management.fixedAmount ?? (_amountType == 'fixed' && currentRequested == 0 ? 0 : null) : null;
    _amountController = TextEditingController(text: amount?.toString() ?? '');
    _payer = isSale ? 'buyer' : 'tenant';
  }

  @override
  void dispose() {
    _rateController.dispose();
    _amountController.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AppDirectionality(

      child: Padding(
        padding: EdgeInsetsDirectional.fromSTEB(
          AppLayout.compactPageGutter,
          AppSpacing.s16,
          AppLayout.compactPageGutter,
          MediaQuery.viewInsetsOf(context).bottom + AppSpacing.s24,
        ),
        child: SingleChildScrollView(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              AppSectionHeader(
                title: 'تحديد السعي قبل إرسال الإعلان',
                subtitle: historicalFixed
                    ? 'يمكنك المتابعة بالسعي المسجّل أو اختيار سعي جديد.'
                    : 'حدد السعي ضمن الحد المسموح.',
              ),
              ListingSaiSection(
                purpose: widget.purpose, policy: management, basis: widget.basis,
                rateController: _rateController, amountController: _amountController, amountType: _amountType,
                currency: widget.currency, choiceConfirmed: _chosen, keepConfiguredShare: _preserve,
                onEditHistoricalTerms: _editHistoricalTerms,
                accepted: false, enabled: !_busy, onChanged: () => setState(() { _chosen = true; _error = null; }),
                onAcceptanceChanged: (_) {}, onRetry: () {},
                onAmountTypeChanged: (value) => setState(() {
                  if (_amountType == value) return;
                  _amountType = value; _error = null; _chosen = false; _preserve = false;
                  _rateController.clear(); _amountController.clear();
                }),
              ),
              const SizedBox(height: AppSpacing.s16),
              if (_error != null) ...[
                const SizedBox(height: AppSpacing.s8),
                AppInlineMessage(message: _error!, tone: AppStatusTone.error),
              ],
              const SizedBox(height: AppSpacing.s20),
              if (custom)
                Row(
                  children: [
                    Expanded(
                      child: AppButton(
                        label: 'رفض',
                        style: AppButtonStyle.outlined,
                        loading: _busy,
                        onPressed: _busy ? null : () => _save('reject'),
                        expand: true,
                      ),
                    ),
                    const SizedBox(width: AppSpacing.s8),
                    Expanded(
                      child: AppButton(
                        label: 'قبول',
                        loading: _busy,
                        onPressed: _busy ? null : () => _save('accept'),
                        expand: true,
                      ),
                    ),
                  ],
                )
              else
                AppButton(
                  label: 'تأكيد السعي والمتابعة',
                  loading: _busy,
                  onPressed: _busy ? null : () => _save(null),
                  expand: true,
                ),
              const FinancialDisclosureLink(),
              const SizedBox(height: AppSpacing.s8),
              AppButton(
                label: 'العودة بدون إرسال',
                style: AppButtonStyle.text,
                onPressed: _busy ? null : () => Navigator.pop(context, false),
                expand: true,
              ),
            ],
          ),
        ),
      ),
    );
  }

  void _editHistoricalTerms() {
    setState(() {
      _preserve = false; _chosen = false; _error = null;
      _amountController.clear(); _rateController.clear();
    });
  }

  Future<void> _save(String? decision) async {
    final payer = _payer;
    if (payer == null) {
      setState(() => _error = 'يجب تحديد الطرف الذي يتحمل السعي.');
      return;
    }

    final rate = enteredRate;
    final selected = fixed ? enteredAmount : rate;
    if (!_chosen || (!_preserve && !listingSaiChoices(widget.purpose, fixed, widget.basis, management.brokerMaxRatePercent).contains(selected))) {
      setState(() => _error = 'اختر السعي من القائمة.');
      return;
    }
    final validation = validatePropertySaiInput(
      purpose: widget.purpose,
      fixed: fixed,
      value: historicalFixed ? (management.effectiveFixedRate?.toString() ?? '') :
          fixed ? _amountController.text : _rateController.text,
      basis: widget.basis,
      policyMaximumPercent: management.brokerMaxRatePercent,
      currency: widget.currency,
      zeroFallbackRate: _preserve ? management.effectiveFixedRate : listingSaiFallbackRate(widget.purpose),
    );
    if (validation != null || quote == null) {
      setState(() => _error = validation ?? 'تعذر حساب السعي، راجع سياسة الإعلان.');
      return;
    }

    if (_preserve && (historicalFixed || management.platformTermsStatus == 'accepted' && decision != 'reject')) {
      Navigator.pop(context, true);
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final result = await widget.repository.configureSai(
        widget.propertyId,
        payer: payer,
        choiceBasis: listingSaiBasis(widget.purpose, widget.currency, widget.basis),
        brokerRatePercent: fixed ? null : rate,
        amountType: fixed ? 'fixed' : 'percentage',
        fixedAmount: fixed ? enteredAmount : null,
        platformTermsDecision: decision,
      );
      if (!mounted) return;
      final rejected = result.management?.platformTermsStatus == 'rejected';
      Navigator.pop(context, !rejected);
    } catch (error) {
      if (!mounted) return;
      setState(() => _error = propertySaiErrorMessage(error));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  String _formatRate(double rate) {
    if (rate == rate.roundToDouble()) return rate.toInt().toString();
    return rate.toStringAsFixed(2).replaceFirst(RegExp(r'0+$'), '').replaceFirst(RegExp(r'\.$'), '');
  }
}
