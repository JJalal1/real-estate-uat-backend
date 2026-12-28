import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/formatters/money.dart';
import '../../../core/localization/app_localizations.dart';
import '../../../core/network/api_error_message.dart';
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
  late final _actor = ref.read(authControllerProvider).asData?.value?.id;
  Timer? _timer;
  int _revision = 0;
  bool _saving = false, _quoting = false, _uncertain = false, _stale = false;
  String? _error;
  ListingPriceAmount? _amount;
  PropertyPriceReduction? _quote;

  bool get _sameActor =>
      mounted &&
      _actor != null &&
      _actor == ref.read(authControllerProvider).asData?.value?.id;
  double get _current => widget.listing.saiCalculationBasis ?? 0;

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  void _changed(String value) {
    _timer?.cancel();
    final revision = ++_revision;
    final amount = ListingPriceAmount.parse(value);
    final valid = amount != null && amount.value < _current;
    setState(() {
      _amount = valid ? amount : null;
      _quote = null;
      _quoting = valid;
      _error = valid || value.trim().isEmpty
          ? null
          : context.uiText(
              'أدخل مبلغًا موجبًا أقل من السعر الحالي، وبحد أقصى منزلتين عشريتين.',
            );
    });
    if (valid) {
      _timer = Timer(
        const Duration(milliseconds: 350),
        () => unawaited(_preview(amount, revision)),
      );
    }
  }

  Future<void> _preview(ListingPriceAmount amount, int revision) async {
    if (!_sameActor) return;
    try {
      final quote = await ref
          .read(propertyRepositoryProvider)
          .quotePriceReduction(widget.listing.id, amount.text);
      if (!_sameActor || revision != _revision) return;
      if (quote.currency != widget.listing.currency ||
          quote.purpose != widget.listing.purpose ||
          quote.currentPrice != _current ||
          quote.newPrice != amount.value) {
        setState(() {
          _quoting = false;
          _stale = true;
          _error = context.uiText(
            'تغيّر الإعلان. أغلق النافذة وحدّثه قبل المعاينة.',
          );
        });
        return;
      }
      setState(() {
        _quote = quote;
        _quoting = false;
      });
    } catch (error) {
      if (_sameActor && revision == _revision) {
        setState(() {
          _quoting = false;
          _error = _errorText(error);
        });
      }
    }
  }

  String _errorText(Object error) {
    final data = error is DioException ? error.response?.data : null;
    final code = data is Map ? data['code'] : null;
    final message = switch (code) {
      'PRICE_PREVIEW_STALE' => 'تغيّر السعر أو السعي. حدّث المعاينة قبل الحفظ.',
      'PRICE_PREVIEW_EXPIRED' => 'انتهت صلاحية المعاينة. اطلب معاينة جديدة.',
      'SAI_TERMS_MISSING' =>
        'لا توجد شروط سعي محفوظة. أكمل السعي عبر تحرير الإعلان والمراجعة.',
      'SAI_TERMS_INVALID' =>
        'شروط السعي المحفوظة لا تطابق الإعلان. راجع إعداد السعي.',
      _ => friendlyApiError(error),
    };
    return context.uiText(message);
  }

  Future<void> _confirm() async {
    final quote = _quote;
    if (!_sameActor || quote == null || _saving) return;
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      await ref
          .read(propertyRepositoryProvider)
          .reducePrice(widget.listing.id, quote);
      if (!mounted || !_sameActor) return;
      ref.read(propertyDataRevisionProvider.notifier).state++;
      Navigator.pop(context, true);
    } catch (error) {
      if (!_sameActor) return;
      final status = error is DioException ? error.response?.statusCode : null;
      final rejected = const [401, 403, 409, 410, 422].contains(status);
      setState(() {
        _saving = false;
        _uncertain = !rejected;
        _stale = rejected && status != 422;
        if (rejected) _quote = null;
        _error = rejected
            ? _errorText(error)
            : context.uiText(
                'تعذّر استلام إقرار الحفظ. تحقّق من العملية نفسها دون إنشاء تخفيض جديد.',
              );
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(
      authControllerProvider.select((state) => state.asData?.value?.id),
      (_, next) {
        if (_actor != next && ModalRoute.of(context)?.isCurrent == true) {
          Navigator.pop(context);
        }
      },
    );
    final strings = AqariLocalizations.of(context);
    final amount = _amount;
    final quote = _quote;
    final words = amount == null
        ? null
        : strings.isEnglish
        ? englishListingAmountInWords(
            amount.text,
            currency: widget.listing.currency,
            maxWholeAmount: 9999999999999,
          )
        : arabicRiyalAmountInWords(
            amount.text,
            currency: widget.listing.currency,
            maxWholeAmount: 9999999999999,
          );
    Widget money(double value) => Text(
      '${formatMoneyAmount(value, englishDigits: strings.isEnglish)} ${context.uiText(currencyLabel(widget.listing.currency))}',
    );
    return PopScope(
      canPop: !_saving,
      child: AppDirectionality(
        child: SingleChildScrollView(
          padding: EdgeInsetsDirectional.fromSTEB(
            20,
            18,
            20,
            20 + MediaQuery.viewInsetsOf(context).bottom,
          ),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              AppText(
                'تخفيض السعر',
                style: Theme.of(context).textTheme.titleLarge,
              ),
              const SizedBox(height: 8),
              Text(widget.listing.title),
              const SizedBox(height: 16),
              AppText(
                widget.listing.purpose == 'rent'
                    ? 'الإيجار الشهري الحالي'
                    : 'السعر الحالي',
              ),
              money(_current),
              const SizedBox(height: 12),
              TextField(
                key: const ValueKey('listing-new-price'),
                onChanged: _changed,
                enabled: !_saving && !_uncertain && !_stale,
                keyboardType: const TextInputType.numberWithOptions(
                  decimal: true,
                ),
                decoration: (InputDecoration(
                  label: const AppText('السعر الجديد'),
                  suffixText: context.uiText(
                    currencyLabel(widget.listing.currency),
                  ),
                )).localized(context),
              ),
              if (words != null)
                Padding(
                  padding: const EdgeInsets.only(top: 6),
                  child: Text(
                    words,
                    key: const ValueKey('listing-new-price-in-words'),
                  ),
                ),
              if (_quoting)
                const Padding(
                  padding: EdgeInsets.only(top: 12),
                  child: LinearProgressIndicator(),
                ),
              if (quote != null) ...[
                const SizedBox(height: 16),
                const AppText('السعي ومستحقات المنصة'),
                Table(
                  columnWidths: const {
                    0: FlexColumnWidth(1.3),
                    1: FlexColumnWidth(),
                    2: FlexColumnWidth(),
                  },
                  defaultVerticalAlignment: TableCellVerticalAlignment.middle,
                  children: [
                    const TableRow(
                      children: [
                        SizedBox.shrink(),
                        AppText('قبل التخفيض'),
                        AppText('بعد التخفيض'),
                      ],
                    ),
                    TableRow(
                      children: [
                        const AppText('سعر الإعلان'),
                        money(quote.currentPrice),
                        money(quote.newPrice),
                      ],
                    ),
                    TableRow(
                      children: [
                        const AppText('السعي'),
                        money(quote.before.sai),
                        money(quote.after.sai),
                      ],
                    ),
                    TableRow(
                      children: [
                        const AppText('مستحقات المنصة'),
                        money(quote.before.platformShare),
                        money(quote.after.platformShare),
                      ],
                    ),
                  ],
                ),
                const SizedBox(height: 8),
                const AppText(
                  'هذه معاينة عند إتمام الصفقة؛ لا ينشأ مستحق جديد بمجرد التخفيض.',
                ),
              ],
              if (_error != null)
                Padding(
                  padding: const EdgeInsets.only(top: 12),
                  child: Text(
                    _error!,
                    key: const ValueKey('price-reduction-error'),
                    style: TextStyle(
                      color: Theme.of(context).colorScheme.error,
                    ),
                  ),
                ),
              const SizedBox(height: 16),
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  FilledButton(
                    key: const ValueKey('save-listing-price-reduction'),
                    onPressed: quote == null || _saving || _stale
                        ? null
                        : _confirm,
                    child: AppText(
                      _saving
                          ? 'جارٍ الحفظ'
                          : _uncertain
                          ? 'تحقّق من نتيجة الحفظ'
                          : 'أكّد تخفيض السعر',
                    ),
                  ),
                  OutlinedButton(
                    onPressed: _saving ? null : () => Navigator.pop(context),
                    child: const AppText('إغلاق'),
                  ),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }
}
