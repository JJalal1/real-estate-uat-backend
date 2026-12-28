import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';

import '../../../core/widgets/app_components.dart';
import '../domain/property_sai.dart';

class ListingSaiSection extends StatelessWidget {
  const ListingSaiSection({
    required this.purpose,
    required this.policy,
    required this.rateController,
    required this.basis,
    required this.accepted,
    required this.onChanged,
    required this.onAcceptanceChanged,
    required this.onRetry,
    this.amountController,
    this.amountType = 'fixed',
    this.onAmountTypeChanged,
    this.onEditHistoricalTerms,
    this.currency = 'YER',
    this.keepConfiguredShare = false,
    this.choiceConfirmed = false,
    this.error,
    this.enabled = true,
    super.key,
  });

  final String purpose, amountType;
  final PropertySaiManagement? policy;
  final TextEditingController rateController;
  final TextEditingController? amountController;
  final double? basis;
  final bool accepted, enabled;
  final String currency;
  final bool keepConfiguredShare, choiceConfirmed;
  final VoidCallback onChanged, onRetry;
  final VoidCallback? onEditHistoricalTerms;
  final ValueChanged<bool> onAcceptanceChanged;
  final ValueChanged<String>? onAmountTypeChanged;
  final String? error;

  @override
  Widget build(BuildContext context) {
    final current = policy;
    final theme = Theme.of(context);
    final historicalFixed = keepConfiguredShare && current?.hasHistoricalFixedTerms == true;
    final fixed = amountType == 'fixed' && !historicalFixed;
    final rate = historicalFixed ? current?.effectiveFixedRate
        : parseSaiNumber(rateController.text);
    final enteredAmount = fixed ? parseSaiNumber(amountController?.text ?? '') : null;
    final input = historicalFixed ? rate?.toString() ?? ''
        : fixed ? amountController?.text ?? '' : rateController.text;
    final choices = listingSaiChoices(purpose, fixed, basis, current?.brokerMaxRatePercent);
    final selected = parseSaiNumber(input);
    final preserved = keepConfiguredShare || historicalFixed;
    final hasChoice = preserved || (choiceConfirmed && choices.contains(selected));
    final zeroSelection = hasChoice && !historicalFixed &&
        (fixed ? enteredAmount == 0 : rate == 0);
    final currentZeroPolicy = zeroSelection && !preserved;
    final customer = purpose == 'rent' ? 'المستأجر' : 'المشتري';
    final quote = current == null || basis == null || !hasChoice ||
        (fixed ? enteredAmount == null : rate == null)
        ? null : PropertySaiQuote.calculate(current, rate ?? 0, basis!, fixedAmount: enteredAmount,
            purpose: purpose, keepConfiguredShare: preserved, menuSelection: true);
    String percent(double value) => formatMoneyAmount(value, englishDigits: true);
    String amount(double value) => '${formatMoneyAmount(value, englishDigits: true)} ${currencyLabel(currency)}';
    final fixedRate = preserved ? current?.effectiveFixedRate : listingSaiFallbackRate(purpose);
    final fixedRateText = fixedRate == null ? '—' : percent(fixedRate);
    final zeroText = fixed ? '0' : '0%';
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      const Divider(height: 32),
      AppText('السعي', style: theme.textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w600)),
      const SizedBox(height: 6),
      const SizedBox(height: 14),
      if (current == null)
        error == null ? const AppSkeleton(height: 52, radius: 6)
          : Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(error!, style: TextStyle(color: theme.colorScheme.error)),
              TextButton(onPressed: enabled ? onRetry : null,
                  child: const AppText('إعادة تحميل سياسة السعي')),
            ])
      else ...[
        if (preserved) ...[
          AppText(historicalFixed ? 'النسبة الثابتة المسجّلة $fixedRateText%' : fixed && enteredAmount != null
              ? 'السعي المسجّل ${amount(enteredAmount)}' : 'نسبة السعي المسجّلة ${rate == null ? '—' : percent(rate)}%'),
          if (onEditHistoricalTerms != null)
            TextButton(key: const ValueKey('listing-sai-edit-historical'),
              onPressed: enabled ? onEditHistoricalTerms : null,
              child: const AppText('تغيير السعي')),
        ] else ...[
          Wrap(spacing: 8, runSpacing: 6, children: [
            ChoiceChip(key: const ValueKey('listing-sai-percentage'),
              label: const AppText('نسبة مئوية %'), selected: !fixed,
              onSelected: !enabled ? null : (_) => onAmountTypeChanged?.call('percentage')),
            ChoiceChip(key: const ValueKey('listing-sai-fixed'),
              label: const AppText('مبلغ ثابت'), selected: fixed,
              onSelected: !enabled ? null : (_) => onAmountTypeChanged?.call('fixed')),
          ]),
          const SizedBox(height: 12),
          DropdownButtonFormField<double>(
            key: ValueKey(fixed ? 'listing-sai-amount' : 'listing-sai-rate'),
            value: hasChoice && choices.contains(selected) ? selected : null,
            hint: const AppText('اختر السعي'),
            isExpanded: true,
            decoration: (InputDecoration(labelText: fixed ? 'مبلغ السعي' : 'نسبة السعي')).localized(context),
            items: [for (final value in choices)
              DropdownMenuItem(value: value, child: Text(fixed ? amount(value) : '${percent(value)}%'))],
            onChanged: !enabled || choices.isEmpty ? null : (value) {
              if (value == null) return;
              (fixed ? amountController : rateController)?.text = percent(value).replaceAll(',', '');
              onChanged();
            },
          ),
        ],
        if (!historicalFixed && !currentZeroPolicy) Padding(padding: const EdgeInsets.only(top: 8),
          child: AppText('حصة المنصة تحسب على ناشر الإعلان',
            style: theme.textTheme.bodySmall)),
        if (quote != null) ...[
          const SizedBox(height: 12),
          Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Icon(Icons.info_outline, size: 16, color: theme.colorScheme.primary), const SizedBox(width: 6),
            Expanded(child: AppText(currentZeroPolicy
              ? 'مستحق المنصة ${amount(quote.platform)} على $customer'
              : 'حصة المنصة ${percent(quote.platformPercent)}% وهي ${amount(quote.platform)} من سعي المعلن الذي هو ${amount(quote.total)}',
              key: const ValueKey('listing-sai-total'), style: theme.textTheme.bodySmall)),
          ]),
        ],
        if (zeroSelection) ...[
          const SizedBox(height: 8),
          AppText('عند اختيار $zeroText تحتسب المنصة $fixedRateText% من ${purpose == 'rent' ? 'إيجار الشهر الأول' : 'سعر البيع'}، وتستحق المبلغ كاملًا.',
              style: theme.textTheme.bodySmall),
        ],
      ],
    ]);
  }
}
