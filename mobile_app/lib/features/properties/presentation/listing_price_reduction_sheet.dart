import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/formatters/money.dart';
import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/auth_controller.dart';
import '../data/property_repository.dart';
import '../domain/arabic_price_words.dart';
import '../domain/property_details.dart';
import '../domain/property_price_reduction.dart';

class ListingPriceReductionSheet extends ConsumerStatefulWidget {
  const ListingPriceReductionSheet({required this.listing, super.key});

  final PropertyDetails listing;

  @override
  ConsumerState<ListingPriceReductionSheet> createState() =>
      _ListingPriceReductionSheetState();
}

class _ListingPriceReductionSheetState
    extends ConsumerState<ListingPriceReductionSheet> {
  late final _ownerId = ref.read(authControllerProvider).asData?.value?.id;
  Timer? _timer;
  int _revision = 0;
  bool _saving = false;
  bool _quoting = false;
  String? _error;
  String? _enteredAmount;
  PropertyPriceReduction? _quote;

  bool get _sameAccount => mounted &&
      _ownerId != null &&
      _ownerId == ref.read(authControllerProvider).asData?.value?.id;

  double get _current => widget.listing.saiCalculationBasis ?? 0;

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  void _priceChanged(String input) {
    _timer?.cancel();
    final revision = ++_revision;
    final normalized = formatMoneyAmount(input.trim(), englishDigits: true)
        .replaceAll(',', '');
    final amount = double.tryParse(normalized);
    final valid = amount != null && amount > 0 && amount < _current &&
        RegExp(r'^\d{1,13}(?:\.\d{1,2})?$').hasMatch(normalized);
    setState(() {
      _enteredAmount = valid ? normalized : null;
      _quote = null;
      _quoting = valid;
      _error = valid || input.trim().isEmpty
          ? null
          : 'أدخل مبلغًا موجبًا أقل من السعر الحالي، وبحد أقصى منزلتين عشريتين.';
    });
    if (valid) {
      _timer = Timer(const Duration(milliseconds: 350),
          () => unawaited(_preview(amount, revision)));
    }
  }

  Future<void> _preview(double amount, int revision) async {
    if (!_sameAccount) return;
    try {
      final quote = await ref.read(propertyRepositoryProvider)
          .quotePriceReduction(widget.listing.id, amount);
      if (_sameAccount && revision == _revision) {
        setState(() {
          _quote = quote;
          _quoting = false;
        });
      }
    } catch (error) {
      if (_sameAccount && revision == _revision) {
        setState(() {
          _quoting = false;
          _error = friendlyApiError(error);
        });
      }
    }
  }

  Future<void> _save() async {
    final quote = _quote;
    if (!_sameAccount || quote == null || _saving) return;
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      await ref.read(propertyRepositoryProvider).reducePrice(widget.listing.id, quote);
      if (mounted && _sameAccount) Navigator.pop(context, true);
    } catch (error) {
      if (_sameAccount) {
        setState(() {
          _saving = false;
          _quote = null;
          _error = friendlyApiError(error);
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(authControllerProvider.select((state) => state.asData?.value?.id),
        (_, next) {
      if (_ownerId != next && ModalRoute.of(context)?.isCurrent == true) {
        Navigator.pop(context);
      }
    });
    final currency = widget.listing.currency;
    final theme = Theme.of(context);
    final quote = _quote;
    final entered = _enteredAmount;
    const maxWholeAmount = 9999999999999;
    final words = entered == null ? null
        : AqariLocalizations.of(context).isEnglish
            ? englishListingAmountInWords(
                entered, currency: currency, maxWholeAmount: maxWholeAmount)
            : arabicRiyalAmountInWords(
                entered, currency: currency, maxWholeAmount: maxWholeAmount);
    return PopScope(
      canPop: !_saving,
      child: SingleChildScrollView(
        padding: EdgeInsetsDirectional.fromSTEB(
          20, 18, 20, 20 + MediaQuery.viewInsetsOf(context).bottom,
        ),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            AppText('تخفيض السعر', style: theme.textTheme.titleLarge),
            const SizedBox(height: 8),
            Text(widget.listing.title),
            const SizedBox(height: 14),
            AppText('السعر الحالي · ${moneyLabel(_current, currency)}'),
            const SizedBox(height: 12),
            TextField(
              key: const ValueKey('listing-new-price'),
              enabled: !_saving,
              onChanged: _priceChanged,
              keyboardType: const TextInputType.numberWithOptions(decimal: true),
              decoration: InputDecoration(
                label: AppText('السعر الجديد'),
                suffixText: currencyLabel(currency),
                errorText: _error,
                errorMaxLines: 3,
              ),
            ),
            if (words != null)
              Padding(
                padding: const EdgeInsets.only(top: 6),
                child: Text(
                  words,
                  key: const ValueKey('listing-new-price-in-words'),
                  style: theme.textTheme.bodyMedium
                      ?.copyWith(color: theme.colorScheme.onSurfaceVariant),
                ),
              ),
            if (_quoting) const Padding(
              padding: EdgeInsets.only(top: 12),
              child: LinearProgressIndicator(),
            ),
            if (quote != null) ...[
              const SizedBox(height: 16),
              AppText('السعي ومستحقات المنصة', style: theme.textTheme.titleMedium),
              _amounts(context, quote),
              const SizedBox(height: 8),
              const AppText('يُحدّث السعر فورًا ويبقى الإعلان منشورًا.'),
            ],
            const SizedBox(height: 16),
            Row(children: [
              Expanded(child: FilledButton(
                key: const ValueKey('save-listing-price-reduction'),
                onPressed: quote == null || _saving ? null : _save,
                child: AppText(_saving ? 'جارٍ الحفظ' : 'حفظ التخفيض'),
              )),
              const SizedBox(width: 8),
              OutlinedButton(onPressed: _saving ? null : () => Navigator.pop(context),
                  child: const AppText('إلغاء')),
            ]),
          ],
        ),
      ),
    );
  }

  Widget _amounts(BuildContext context, PropertyPriceReduction quote) {
    final style = Theme.of(context).textTheme.bodyMedium;
    final currency = context.uiText(currencyLabel(quote.currency));
    Widget amount(double? value) {
      if (value == null) return Text('—', style: style);
      final formatted = formatMoneyAmount(value, englishDigits: true);
      final decimal = formatted.indexOf('.');
      final number = decimal == -1
          ? formatted
          : formatted.padRight(decimal + 3, '0');
      return Text('$number $currency', style: style);
    }
    return Table(
      columnWidths: const {0: FlexColumnWidth(1.25), 1: FlexColumnWidth(), 2: FlexColumnWidth()},
      defaultVerticalAlignment: TableCellVerticalAlignment.middle,
      children: [
        const TableRow(children: [SizedBox.shrink(), AppText('قبل التخفيض'), AppText('بعد التخفيض')]),
        TableRow(children: [const AppText('سعر الإعلان'), amount(quote.currentPrice), amount(quote.newPrice)]),
        TableRow(children: [const AppText('السعي'), amount(quote.before?.sai), amount(quote.after?.sai)]),
        TableRow(children: [const AppText('مستحقات المنصة'), amount(quote.before?.platformShare), amount(quote.after?.platformShare)]),
      ],
    );
  }
}
