import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import '../../account/data/auth_controller.dart';
import '../domain/rental_condition_summary.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/platform/voice_input.dart';
import '../../../core/platform/app_permission_settings.dart';
import '../../../core/platform/voice_capture_controller.dart';
import '../../../core/widgets/dictation_microphone.dart';
import '../../../core/widgets/app_components.dart';
import '../../discovery/data/ai_repository.dart';
import '../../discovery/domain/smart_search_filters.dart';
import '../domain/property_field_options.dart';
import '../domain/arabic_price_words.dart';

class ListingAiSheet extends ConsumerStatefulWidget {
  const ListingAiSheet({required this.facts, this.propertyId, this.draftKey, this.description = false,
    this.prepareDraft = false, this.initialMessage = '', this.onMessageChanged,
    this.hasExistingDescription = false, super.key});
  final Map<String, dynamic> facts;
  final int? propertyId;
  final String? draftKey;
  final bool description, prepareDraft, hasExistingDescription;
  final String initialMessage;
  final ValueChanged<String>? onMessageChanged;
  @override
  ConsumerState<ListingAiSheet> createState() => _ListingAiSheetState();
}

class _ListingAiSheetState extends ConsumerState<ListingAiSheet> {
  Object? _openedAccount;
  int? _openedAccountId;
  bool _accountBound = false;
  bool _sessionInvalidated = false;
  bool get _sessionValid {
    final account = ref.read(authControllerProvider).asData?.value;
    if (!_accountBound && !_sessionInvalidated && account != null) {
      // A directly opened sheet can precede asynchronous session restoration.
      _openedAccount = account;
      _openedAccountId = account.id;
      _accountBound = true;
    }
    return !_sessionInvalidated &&
        _accountBound &&
        _openedAccountId == account?.id &&
        identical(_openedAccount, account);
  }
  final _message = TextEditingController(), _description = TextEditingController(), _title = TextEditingController();
  final _selected = <String>{};
  final _scroll = ScrollController();
  final _resultKey = GlobalKey();
  final _briefBoxKey = GlobalKey();
  double? _dictationFieldHeight;
  Map<String, dynamic>? _fields;
  String _proposalCurrency = 'YER';
  static const _amountKeys = {'price', 'monthly_rent', 'fixed_sai_amount'};
  bool _busy = false, _hasDescription = false, _copyReady = false;
  late final VoiceCaptureController _capture;
  String _voiceDraft = '', _lastBriefText = '';
  int _voiceTurn = 0;
  bool _restoringVoice = false;
  bool get _voiceBusy => _capture.active;
  String? _error, _notice, _source;
  static const labels = {'title': 'عنوان الإعلان', 'type': 'نوع العقار', 'purpose': 'الغرض', 'price': 'سعر البيع',
    'monthly_rent': 'الإيجار الشهري', 'area_value': 'المساحة', 'area_unit': 'وحدة المساحة',
    'bedrooms': 'غرف النوم', 'bathrooms': 'الحمامات', 'governorate': 'المحافظة', 'district': 'الحي', 'street': 'الشارع',
    'floor_number': 'الدور', 'unit_number': 'موضع الوحدة', 'has_parking': 'موقف السيارة', 'floors_count': 'عدد الأدوار', 'units_per_floor': 'الوحدات في كل دور', 'shop_openings': 'عدد الفتحات',
    'building_facade': 'واجهة البناء', 'tenure_type': 'نوع الملكية', 'broker_sai_rate_percent':'نسبة السعي', 'fixed_sai_amount':'مبلغ السعي', 'rental_conditions':'شروط الإيجار'};

  @override
  void initState() {
    super.initState();
    final account = ref.read(authControllerProvider).asData?.value;
    _openedAccount = account;
    _openedAccountId = account?.id;
    _accountBound = account != null;
    _message.text = widget.initialMessage; _lastBriefText = _message.text;
    _message.addListener(_briefChanged);
    _capture = VoiceCaptureController.withSilenceStop(ref.read(voiceInputProvider))..addListener(_voiceChanged);
  }

  void _briefChanged() {
    if (_lastBriefText == _message.text) return;
    _lastBriefText = _message.text;
    if (_capture.active || _restoringVoice) return;
    _commitBriefChange();
  }

  void _commitBriefChange() {
    if (!_sessionValid) return;
    widget.onMessageChanged?.call(_message.text);
    if (widget.prepareDraft && _fields != null && mounted) {
      setState(() { _fields = null; _selected.clear(); _copyReady = false; _notice = null; });
    }
  }

  void _voiceChanged() {
    if (!mounted || !_sessionValid) return;
    if (_capture.active && _capture.preview.isNotEmpty) {
      final text = appendDictation(_voiceDraft, _capture.preview);
      if (_message.text != text) _message.value = TextEditingValue(text: text, selection: TextSelection.collapsed(offset: text.length));
    }
    setState(() {});
  }

  @override
  void dispose() {
    _capture.removeListener(_voiceChanged); _capture.dispose();
    _scroll.dispose();
    _message.removeListener(_briefChanged); _message.dispose(); _description.dispose(); _title.dispose();
    super.dispose();
  }

  void _setCopy(dynamic raw) {
    if (raw is! Map || raw['title'] is! String || raw['description'] is! String ||
        (raw['title'] as String).length > 160 || (raw['description'] as String).length > 4000) {
      throw StateError('Invalid listing copy.');
    }
    _title.text = raw['title'] as String;
    _description.text = raw['description'] as String;
    _copyReady = true;
  }

  Future<void> _request() async {
    if (!_sessionValid || _busy || _voiceBusy || !widget.description && _message.text.trim().isEmpty) return;
    FocusScope.of(context).unfocus();
    setState(() { _busy = true; _error = null; });
    try {
      final api = ref.read(aiRepositoryProvider);
      final result = widget.description
        ? await api.description(widget.facts, propertyId: widget.propertyId, draftKey: widget.draftKey)
        : widget.prepareDraft
          ? await api.prepareListing(_message.text, widget.facts, propertyId: widget.propertyId, draftKey: widget.draftKey)
          : await api.listingFields(_message.text, widget.facts, propertyId: widget.propertyId, draftKey: widget.draftKey);
      if (!mounted || !_sessionValid) return;
      if (widget.description) {
        final text = result['description'];
        if (text is! String || text.trim().isEmpty) throw StateError('Empty description.');
        setState(() { _description.text = text; _hasDescription = true; });
      } else {
        final raw = result['fields'];
        if (raw is! Map) throw StateError('Invalid proposed fields.');
        final currency = (raw['currency'] ?? widget.facts['currency'] ?? 'YER').toString();
        final purpose = raw['purpose'] ?? widget.facts['purpose'];
        final unsupported = !listingCurrencyPhrases.containsKey(currency) ||
            currency != 'YER' && purpose == 'rent' && currency != widget.facts['currency'];
        final fields = <String, dynamic>{for (final entry in raw.entries)
          if (labels.containsKey(entry.key) && entry.value != null && !(unsupported && _amountKeys.contains(entry.key)))
            entry.key.toString(): entry.value};
        setState(() {
          _proposalCurrency = currency;
          _fields = fields; _selected..clear()..addAll(fields.keys);
          if (widget.prepareDraft) {
            _setCopy(result['copy']);
            _source = result['source']?.toString();
            _notice = result['message']?.toString();
          }
          if (unsupported) _error = 'اختر المبلغ المناسب لعملة الإعلان يدويًا.';
        });
      }
    } catch (error) {
      if (mounted && _sessionValid) setState(() { _error = friendlyApiError(error); _copyReady = false; });
    } finally {
      if (mounted && _sessionValid) {
        setState(() => _busy = false);
        WidgetsBinding.instance.addPostFrameCallback((_) {
          final target = _resultKey.currentContext;
          if (mounted && target != null) {
            Scrollable.ensureVisible(target, duration: const Duration(milliseconds: 220), alignment: 0);
          }
        });
      }
    }
  }

  Future<void> _refreshCopy() async {
    if (!_sessionValid || _busy || _voiceBusy || _fields == null) return;
    FocusScope.of(context).unfocus();
    setState(() { _busy = true; _error = null; });
    try {
      final selected = _selectedFields;
      final facts = {...widget.facts};
      if (selected.containsKey('currency') && selected['currency'] != facts['currency']) {
        facts.removeWhere((key, _) => _amountKeys.contains(key));
      }
      facts.addAll(selected);
      final result = await ref.read(aiRepositoryProvider).listingCopy(facts, propertyId: widget.propertyId, draftKey: widget.draftKey);
      if (!mounted || !_sessionValid) return;
      setState(() => _setCopy(result['copy']));
    } catch (error) { if (mounted && _sessionValid) setState(() => _error = friendlyApiError(error)); }
    finally { if (mounted && _sessionValid) setState(() => _busy = false); }
  }

  // Sai's numeric value already tells the reviewer what it means. Keep its
  // backend discriminator paired with that selected value, without another card.
  Map<String, dynamic> get _selectedFields {
    final fields = <String, dynamic>{for (final key in _selected) key: _fields![key]};
    if (fields.containsKey('broker_sai_rate_percent') && !fields.containsKey('fixed_sai_amount')) {
      fields['sai_amount_type'] = 'percentage';
    } else if (fields.containsKey('fixed_sai_amount') && !fields.containsKey('broker_sai_rate_percent')) {
      fields['sai_amount_type'] = 'fixed';
    }
    if (fields.keys.any(_amountKeys.contains)) {
      final sale = (fields['purpose'] ?? widget.facts['purpose'] ?? 'sale') == 'sale';
      if (sale || _proposalCurrency == (widget.facts['currency'] ?? 'YER')) {
        fields['currency'] = _proposalCurrency;
      } else {
        fields.removeWhere((key, _) => _amountKeys.contains(key));
        if (fields['sai_amount_type'] == 'fixed') fields.remove('sai_amount_type');
      }
    }
    return fields;
  }

  void _applyDraft() {
    if (!_sessionValid || !_copyReady || _busy || _voiceBusy) return;
    if (_title.text.trim().length < 4 || _description.text.trim().isEmpty) {
      setState(() => _error = 'راجع العنوان (4 أحرف على الأقل) والوصف قبل الاستخدام.');
      return;
    }
    Navigator.of(context).pop({
      ..._selectedFields,
      'title': _title.text.trim(), 'description': _description.text.trim(),
    });
  }

  Future<void> _voice({bool retry = false}) async {
    if (!_sessionValid || _busy || _voiceBusy || (retry && !_capture.canRetry)) return;
    FocusScope.of(context).unfocus();
    _voiceDraft = _message.text;
    // Keep the microphone row stationary while a long transcript wraps inside the field.
    final fieldHeight = _briefBoxKey.currentContext?.size?.height;
    setState(() {
      _dictationFieldHeight = fieldHeight;
      _error = null;
    });
    final turn = ++_voiceTurn;
    final text = retry ? await _capture.retryTranscription() : await _capture.start();
    if (mounted && _sessionValid && turn == _voiceTurn) await _acceptVoice(text);
  }
  Future<void> _acceptVoice(String? text) async {
    if (!mounted || !_sessionValid) return;
    if (text == null) {
      if (_capture.transcript.isNotEmpty) {
        _message.text = appendDictation(_voiceDraft, _capture.transcript);
      } else if (_capture.error != null && _capture.stablePreview.isNotEmpty) {
        _message.text = appendDictation(_voiceDraft, _capture.stablePreview);
      } else if (_capture.error != null && _capture.preview.trim().isNotEmpty) {
        // Leave an unconfirmed hypothesis editable, without saving it as final speech.
        _restoringVoice = true;
        try { _message.text = appendDictation(_voiceDraft, _capture.preview); }
        finally { _restoringVoice = false; }
      } else { _restoreVoiceDraft(); }
      return;
    }
    final combined = appendDictation(_voiceDraft, text);
    _restoringVoice = true; _message.text = combined; _restoringVoice = false; _commitBriefChange();
    if (combined.length > 5000) {
      _message.text = combined;
      setState(() => _error = 'النص محفوظ هنا. اختصره إلى 5000 حرف قبل تجهيز الإعلان.');
    } else {
      _message.text = combined;
      setState(() => _notice = 'راجع النص ثم اضغط جهّز الإعلان عند الاستعداد.');
    }
  }
  void _restoreVoiceDraft() { _restoringVoice = true; _message.text = _voiceDraft; _restoringVoice = false; }
  void _cancelVoice() { if (_capture.active || _capture.canRetry) { ++_voiceTurn; _capture.cancel(); _restoreVoiceDraft(); } }

  String _value(String key, dynamic value, String currency) => switch (key) {
    'type' => SmartSearchFilters.types[value] ?? '$value', 'purpose' => value == 'rent' ? 'للإيجار' : 'للبيع',
    'building_facade' => SmartSearchFilters.facades[value] ?? '$value', 'area_unit' => propertyAreaUnitLabel(value.toString()),
    'rental_conditions' => (value as List).map((c) => rentalConditionSummary(Map<String,dynamic>.from(c as Map))).join('، '),
    'tenure_type' => value == 'waqf' ? 'وقف' : 'حر',
    'units_per_floor' => (value as List).asMap().entries.map((e) => 'الدور ${arabicDigits('${e.key+1}')}: ${arabicDigits('${e.value}')}').join('، '),
    'has_parking' || 'unit_occupies_entire_floor' => value == true || value == 1 ? 'نعم' : 'لا',
    'price' || 'monthly_rent' || 'fixed_sai_amount' => '${formatMoneyAmount(value, englishDigits: true)} ${currencyLabel(currency)}',
    'broker_sai_rate_percent' => '${formatMoneyAmount(value, englishDigits: true)}%',
    _ => arabicDigits('$value'),
  };

  String _proposalValue(String key, dynamic value) {
    final old = widget.facts[key];
    final previousCurrency = widget.facts['currency']?.toString() ?? 'YER';
    final proposed = _value(key, value, _proposalCurrency);
    final currencyChanged = _amountKeys.contains(key) && previousCurrency != _proposalCurrency;
    return widget.prepareDraft && old != null && (old != value || currencyChanged)
      ? 'الحالي: ${_value(key, old, previousCurrency)}\nالمقترح: $proposed' : proposed;
  }

  @override
  Widget build(BuildContext context) {
    ref.watch(authControllerProvider);
    ref.listen(authControllerProvider, (previous, next) {
      if (_sessionValid) return;
      _sessionInvalidated = true;
      _cancelVoice();
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (!mounted) return;
        if (ModalRoute.of(context)?.isCurrent == true) Navigator.of(context).pop();
      });
    });
    return AppDirectionality( child: Padding(
    padding: EdgeInsets.only(bottom: MediaQuery.viewInsetsOf(context).bottom), child: SizedBox(
      height: (MediaQuery.sizeOf(context).height - MediaQuery.viewInsetsOf(context).bottom) * .9,
      child: Column(children: [Expanded(child: ListView(controller: _scroll, key: const ValueKey('listing-ai-scroll'), padding: const EdgeInsets.all(18), children: [
        AppText(widget.description ? 'وصف من مواصفاتك' : widget.prepareDraft ? 'جهّز إعلانك بسرعة' : 'مساعد إضافة العقار',
          style: Theme.of(context).textTheme.titleLarge),
        const SizedBox(height: 8),
        AppText(widget.prepareDraft ? 'اكتب التفاصيل أو الصق نص إعلانك أو سجّل وصفًا، ثم راجع الحقول والعنوان والوصف معًا.'
          : 'راجع الاقتراح قبل تطبيقه. يبقى الإعلان مسودة حتى تكمل مراجعته وإرساله.'),
        const SizedBox(height: 16),
        if (!widget.description) ...[
          AppText('صف العقار', style: Theme.of(context).textTheme.titleSmall),
          const SizedBox(height: 8),
          SizedBox(key: _briefBoxKey, height: _dictationFieldHeight,
            child: TextField(
              key: const ValueKey('listing-ai-brief'), controller: _message,
              maxLength: 5000, minLines: 2, maxLines: 5,
              enabled: _sessionValid && !_busy, readOnly: _voiceBusy,
              onChanged: (_) {
                if (_dictationFieldHeight != null) setState(() => _dictationFieldHeight = null);
              },
              decoration: (InputDecoration(labelText: _voiceBusy ? null : 'صف العقار', floatingLabelBehavior: FloatingLabelBehavior.never,
                hintText: _voiceBusy ? null : 'النوع، الموقع، الغرف، الدور، الإيجار أو السعر…')).localized(context),
            ),
          ),
          Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
            DictationMicrophone(
              capture: _capture,
              buttonKey: const ValueKey('listing-ai-voice'),
              ringKey: const ValueKey('listing-ai-voice-ring'),
              idleLabel: 'أمْلِ تفاصيل العقار',
              enabled: _sessionValid && !_busy,
              onStart: _voice,
              onCancelPreparing: _cancelVoice,
            ),
            // Large text can make this label taller than the mic. Keep its space
            // while recording so the scroll position stays valid near the end.
            Flexible(child: Visibility(
              visible: !_voiceBusy,
              maintainSize: true,
              maintainAnimation: true,
              maintainState: true,
              child: ExcludeSemantics(child: TextButton(
                onPressed: _sessionValid && !_busy && !_voiceBusy ? _voice : null,
                child: AppText(_capture.error == null ? 'أمْلِ تفاصيل العقار' : 'إعادة الإملاء'),
              )),
            )),
          ]),
          DictationFeedback(
            capture: _capture,
            retryKey: const ValueKey('listing-ai-retry-transcription'),
            onRetry: _sessionValid && !_busy ? () => _voice(retry: true) : null,
          ),
        ],
        SizedBox(key: _resultKey),
        if (_busy) const Padding(padding: EdgeInsets.only(top: 10), child: LinearProgressIndicator()),
        if (_error != null || _capture.error != null) Padding(padding: const EdgeInsets.only(top: 12),
          child: AppInlineMessage(message: _error ?? _capture.error!, tone: AppStatusTone.warning)),
        if (_capture.permissionDenied) TextButton.icon(onPressed: !_sessionValid ? null : ()=>ref.read(appPermissionSettingsProvider)(),
          icon:const Icon(Icons.settings_outlined),label:const AppText('فتح إعدادات الميكروفون')),
        if (widget.prepareDraft && _notice != null) Padding(padding: const EdgeInsets.only(top: 12),
          child: AppInlineMessage(key: const ValueKey('listing-ai-source'), message: _notice!,
            tone: _source == 'text' ? AppStatusTone.warning : AppStatusTone.info)),
        if (widget.prepareDraft && _fields != null) ...[
          const SizedBox(height: 16),
          if (!_copyReady) ...[
            const AppText('حدّث النص ليطابق التفاصيل المحددة، ثم راجعه.'),
            const SizedBox(height: 8),
          ] else ...[
            if (widget.hasExistingDescription) const AppInlineMessage(
              message: 'اعتماد هذه المسودة يستبدل الوصف الحالي بالنص الذي تراجعه هنا.', tone: AppStatusTone.info),
            AppText('عنوان الإعلان', style: Theme.of(context).textTheme.titleSmall),
            const SizedBox(height: 8),
            TextField(key: const ValueKey('listing-ai-title'), controller: _title, maxLength: 160, enabled: _sessionValid && !_busy && !_voiceBusy,
              decoration: (const InputDecoration(labelText: 'عنوان الإعلان', floatingLabelBehavior: FloatingLabelBehavior.never)).localized(context)),
            const SizedBox(height: 8),
            AppText('نص الإعلان', style: Theme.of(context).textTheme.titleSmall),
            const SizedBox(height: 8),
            TextField(key: const ValueKey('listing-ai-copy'), controller: _description, minLines: 3, maxLines: 7,
              maxLength: 4000, enabled: _sessionValid && !_busy && !_voiceBusy,
              decoration: (const InputDecoration(labelText: 'نص الإعلان', floatingLabelBehavior: FloatingLabelBehavior.never)).localized(context)),
            const SizedBox(height: 12),
            const AppText('راجع النص والتفاصيل. بعد المتابعة تحدد نقطة الخريطة وتضيف الصور والناقص فقط.'),
          ],
        ],
        if (_fields != null) ...[
          const SizedBox(height: 16),
          AppText(_fields!.isEmpty ? 'لم نجد مواصفات واضحة في النص. أكمل التفاصيل يدويًا.' : 'راجع ما سيتغير',
            style: Theme.of(context).textTheme.titleMedium),
          const SizedBox(height: 12),
          LayoutBuilder(builder: (context, constraints) {
            final columns = MediaQuery.textScalerOf(context).scale(14) > 20 || constraints.maxWidth < 300 ? 1 : 2;
            final width = (constraints.maxWidth - (columns - 1) * 10) / columns;
            return Wrap(spacing: 10, runSpacing: 10, children: [for (final entry in _fields!.entries)
              SizedBox(width: width, child: Material(color: _selected.contains(entry.key)
                ? Theme.of(context).colorScheme.primaryContainer.withValues(alpha: .6) : Theme.of(context).colorScheme.surfaceContainerLow,
                borderRadius: BorderRadius.circular(16), child: InkWell(key: ValueKey('listing-ai-field-${entry.key}'),
                borderRadius: BorderRadius.circular(16), onTap: !_sessionValid || _busy || _voiceBusy ? null : () {
                  if (!_sessionValid) return;
                  setState(() {
                    if (!_selected.remove(entry.key)) _selected.add(entry.key);
                    if (widget.prepareDraft) _copyReady = false;
                  });
                }, child: Padding(padding: const EdgeInsets.all(12), child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Expanded(child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Text(labels[entry.key]!, style: Theme.of(context).textTheme.bodySmall), const SizedBox(height: 5),
                      Text(_proposalValue(entry.key, entry.value), style: Theme.of(context).textTheme.labelMedium),
                    ])), const SizedBox(width: 6), Icon(_selected.contains(entry.key) ? Icons.check_circle_rounded : Icons.radio_button_unchecked,
                      size: 19, color: Theme.of(context).colorScheme.primary),
                  ]))))),
            ]);
          }),
          if (!widget.prepareDraft) ...[
            const SizedBox(height: 12), AppButton(label: 'تطبيق المواصفات المحددة', expand: true,
              onPressed: !_sessionValid || _busy || _selected.isEmpty ? null : () {
                if (_sessionValid) Navigator.of(context).pop(_selectedFields);
              }),
          ],
        ],
        if (_hasDescription) ...[
          const SizedBox(height: 16), TextField(controller: _description, maxLines: 7, maxLength: 4000, enabled: _sessionValid && !_busy,
            decoration: (const InputDecoration(labelText: 'راجع الوصف وعدّله إن احتجت')).localized(context)),
          const SizedBox(height: 12), AppButton(label: 'استخدام الوصف بعد المراجعة', expand: true,
            onPressed: !_sessionValid || _busy ? null : () {
              if (_sessionValid) Navigator.of(context).pop({'description': _description.text.trim()});
            }),
        ],
      ])),
      if (!widget.prepareDraft || _fields == null) SafeArea(top: false, child: Padding(
        padding: const EdgeInsets.fromLTRB(18, 10, 18, 12), child: AppButton(key: const ValueKey('listing-ai-prepare'),
          label: _busy ? widget.prepareDraft ? 'جارٍ فهم تفاصيل العقار…' : 'جار تجهيز الاقتراح…' : widget.description ? 'إنشاء وصف' : widget.prepareDraft ? 'جهّز الإعلان' : 'اقتراح الحقول',
          onPressed: !_sessionValid || _busy || _voiceBusy ? null : _request, expand: true))),
      if (widget.prepareDraft && _fields != null) SafeArea(top: false, child: Padding(
        padding: const EdgeInsets.fromLTRB(18, 10, 18, 12),
        child: AppButton(key: ValueKey(_copyReady ? 'listing-ai-apply-draft' : 'listing-ai-refresh-copy'),
          label: _copyReady ? 'استخدام البيانات والمتابعة' : 'تجهيز النص من اختياري', expand: true,
          onPressed: !_sessionValid || _busy || _voiceBusy ? null : _copyReady ? _applyDraft : _refreshCopy))),
      ]))));
  }
}
