import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import '../../../core/offline/offline_connection.dart';
import '../../../core/formatters/latin_number_input.dart';
import '../domain/listing_contact_policy.dart';
import '../domain/rental_condition_summary.dart';
import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'package:dio/dio.dart';
import '../data/listing_account_draft_repository.dart';
import '../data/listing_video_repository.dart';
import '../data/resumable_listing_upload.dart';
import '../domain/listing_account_draft.dart';
import '../domain/listing_photo_check.dart';
import '../domain/listing_validation_error.dart';
import '../domain/property_schema.dart';
import 'listing_draft_photo.dart';
import 'listing_video_draft_panel.dart';
import 'adaptive_property_photo.dart';

import 'package:flutter/material.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/network/ugc_policy.dart';
import '../../../core/local/listing_recovery_store.dart';
import '../../../core/platform/stage5_media_picker.dart';
import '../../../core/platform/voice_capture_controller.dart';
import '../../../core/platform/voice_input.dart';
import '../../../core/platform/app_permission_settings.dart';
import '../../../core/widgets/inline_voice_capture.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/ebroker_design.dart';
import '../../../core/widgets/app_components.dart';
import '../../../core/widgets/content_moderation_notice.dart' show showUgcPolicyDialog;
import '../../../core/widgets/ebroker_step_button.dart';
import '../../account/data/auth_controller.dart';
import '../data/property_repository.dart';
import '../domain/arabic_price_words.dart';
import '../domain/category_property_facts.dart';
import '../domain/property_details.dart';
import '../domain/property_field_options.dart';
import '../domain/property_location_address.dart';
import '../domain/property_sai.dart';
import 'property_land_boundary_picker_screen.dart';
import 'property_location_picker_screen.dart';
import 'property_location_preview.dart';
import 'location_landmark_review_sheet.dart';
import '../domain/property_coordinates.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import 'listing_sai_section.dart';
import 'publish_listing.dart';
import 'listing_ai_sheet.dart';
import 'rental_conditions_editor.dart';

class ListingEditorScreen extends ConsumerStatefulWidget {
  const ListingEditorScreen({super.key, this.existingProperty, this.accountDraft, this.localRecovery,
    this.startFresh = false, this.startWithAssistant = false, this.resumeSavedProgress = false});

  final ListingAccountDraft? accountDraft;
  final Map<String, dynamic>? localRecovery;
  final bool startFresh;
  final bool startWithAssistant;
  final bool resumeSavedProgress;

  final PropertyDetails? existingProperty;

  @override
  ConsumerState<ListingEditorScreen> createState() =>
      _ListingEditorScreenState();
}

class _ListingEditorScreenState extends ConsumerState<ListingEditorScreen> with WidgetsBindingObserver {
  static const _typeLabels = <String, String>{
    'apartment': 'شقة',
    'building': 'عمارة',
    'house': 'منزل',
    'villa': 'فيلا',
    'land': 'أرض',
    'shop': 'محل',
    'office': 'مكتب',
    'farm': 'مزرعة',
  };
  final _mediaPicker = const Stage5MediaPicker();
  final _photoCheck = const ListingPhotoCheck();
  final _checkedPhotoTypes = <String, String>{};
  final _title = TextEditingController();
  final _description = TextEditingController();
  final _assistantBrief = TextEditingController();
  final _price = TextEditingController();
  final _monthlyRent = TextEditingController();
  final _rentalTermMonths = TextEditingController();
  final _advanceMonths = TextEditingController();
  final _area = TextEditingController();
  final _floorsCount = TextEditingController();
  final _shopOpenings = TextEditingController();
  List<String> _unitsPerFloor = [];
  bool _sameFloorUnits = false;
  int _unitsGeneration = 0;
  final _bedrooms = TextEditingController();
  final _bathrooms = TextEditingController();
  final _governorate = TextEditingController();
  final _city = TextEditingController();
  final _district = TextEditingController();
  final _neighborhood = TextEditingController();
  final _street = TextEditingController();
  final _buildingReference = TextEditingController();
  final _unitNumber = TextEditingController();
  final _floorNumber = TextEditingController();
  final _categoryNumbers = {
    'parking_spaces': TextEditingController(),
    'street_width_m': TextEditingController(),
    'office_rooms': TextEditingController(),
  };
  final _categoryChoices = <String, String>{};
  final _editedCategoryFields = <String>{};
  ListingContactPolicy _contactPolicy = const ListingContactPolicy();
  bool _validateContacts = false, _showSaiError = false;
  final _phone = TextEditingController();
  final _whatsapp = TextEditingController();
  final _editorScroll = ScrollController();

  int _step = 0;
  String _purpose = 'sale';
  String _currency = 'YER';
  String _type = 'apartment';
  String _areaUnit = 'sqm';

  String get _areaInputLabel => switch (_areaUnit) {
    'libna_sanaani' || 'libna_dhamari' => 'عدد اللبن',
    'qasaba_taizi_ashari' || 'qasaba_taizi_hadawi' || 'qasaba_ibbi' => 'عدد القصبات',
    _ => 'المساحة بالمتر المربع',
  };
  String? _tenureType;
  String? _parkingChoice;
  String? _elevatorChoice;
  String? _facade;
  double? _latitude;
  double? _longitude;
  bool get _hasLocation => hasValidPropertyCoordinates(_latitude, _longitude);
  Map<String, dynamic>? _landBoundaryGeoJson;
  bool _savingListing = false;
  Map<String, dynamic>? _videoLimits, _draftVideo, _localVideo;
  bool _checkingPhotos = false;
  bool get _busy => _savingListing || _checkingPhotos;
  bool _resolvingLocation = false, _landmarksBusy = false;
  double? _locationAccuracyMetres;
  bool? _locationReducedAccuracy;
  String _locationMethod = 'unknown';
  PropertyLocationAddress _addressContext = const PropertyLocationAddress();
  bool _replaceImages = false;
  List<String> _imagePaths = <String>[];
  PropertyDetails? _workingDraft;
  final _saiRate = TextEditingController();
  final _saiAmount = TextEditingController();
  String _saiAmountType = 'fixed';
  String? _confirmedSaiBasis;
  PropertySaiManagement? _saiPolicy;
  PropertySaiManagement? _historicalSai;
  String? _saiPolicyError;
  bool _saiServerNeedsUpdate = false;
  bool _saiAccepted = false, _saiTouched = false, _hasRecoveredSai = false;
  bool _wholeFloor = false; // Read-only identity for existing legacy whole-floor listings.
  String? _pendingWholeFloorType; // Recovery input awaiting the linked owner's details.
  List<Map<String, dynamic>> _rentalConditions = [];
  bool _existingSaiLoaded = false;
  int _saiPolicyRequest = 0;
  String _priceDisplayMode = 'excludes_sai';

  Timer? _recoveryTimer;
  late ListingRecoveryStore _recoveryStore;
  int? _recoveryUserId, _recoveredServerId;
  bool _recoveryReady = false, _recoveryFinished = false, _recoverySaved = false, _recoveryFailed = false;
  bool _initialAssistantPending = false;
  bool _recoveryLoadError = false, _recoveryLoading = false;
  BuildContext? _assistantSheetContext;
  String? _lastRecoverySignature;
  late ListingAccountDraftRepository _accountRepository;
  late String _draftKey;
  int _draftRevision = 0;
  String? _firstSavedAt;
  bool _draftSavedExplicitly = false, _offlinePrepared = false;
  // Both a lost route and unavailable service require local preparation.
  // This does not change the application's distinct connectivity banners.
  bool _offlineState = false;
  bool get _offline => _offlineState;
  bool get _localOnly => _offline || _saiServerNeedsUpdate || (_offlinePrepared && !_persistStarting);
  bool _accountSaved = false, _accountSyncing = false, _accountConflict = false;
  bool _accountNeedsAction = false, _reviewingDraftPolicy = false;
  UgcPolicyPrompt? _draftPolicy;
  String? _accountError, _descriptionError;
  String? _stepError, _locationError;
  List<ListingValidationError> _serverValidation = [];
  Map<String, String> _validationValues = {};
  final _validationAnchors = <String, GlobalKey>{};
  int _categoryRevealGeneration = 0;
  bool _selectingLocation = false;
  late final VoiceCaptureController _descriptionCapture;
  String _descriptionVoiceBase = '';
  String? _unconfirmedVoiceDescription;
  String? _lastDescriptionVoiceBase, _lastDescriptionVoiceText;
  int _descriptionVoiceTurn = 0;
  bool _typeConfirmed = false, _purposeConfirmed = false, _completionOnly = false, _reviewingCompleted = false;
  Set<String> _completionFields = {};
  final _remotePhotos = <String, String>{}, _localPhotoKeys = <String, String>{};
  final _removedPhotoKeys = <String>{};
  List<String> _photoOrder = [];
  (Map<String, dynamic>, Map<String, String>, bool)? _pendingAccount;
  Future<void> _accountTail = Future<void>.value();
  final _photoStates = <String,String>{}, _photoErrors = <String,String>{};
  final _photoProgress = <String,double>{};
  Map<String, Map<String, dynamic>> _uploadStates = const {};
  final _photoCancels = <String,CancelToken>{};
  final _retryPhotoKeys = <String>{};
  bool _needsReconcile = false;
  String? _checkpointKey, _checkpointSignature, _confirmedEditSignature, _initialEditSignature;
  bool _allowExit = false, _exitDialogOpen = false, _disposed = false, _sessionValid = true, _persistStarting = false;
  bool _previewOpen = false;
  static const _previewNavigation = MethodChannel('real_estate/listing_preview_navigation');

  Map<String, String> _currentValidationValues() {
    final values = <String, dynamic>{
      for (final entry in _recoveryFields.entries)
        ListingValidationError.fieldFor(entry.key): entry.value.text,
      ..._categoryChoices,
      'type': _type, 'purpose': _purpose, 'tenure_type': _tenureType,
      'currency': _currency, 'area_unit': _areaUnit,
      'has_parking': _parkingChoice, 'has_elevator': _elevatorChoice,
      'building_facade': _facade, 'address': _composedAddress,
      'location': [_latitude, _longitude],
      'land_boundary_geojson': _landBoundaryGeoJson,
      'units_per_floor': _unitsPerFloor,
      'rental_conditions': _rentalConditions,
      'images': [for (final key in _photoKeys) [key, _localPath(key)]],
      'sai': [_saiAmountType, _saiAmount.text, _saiRate.text,
        _saiAccepted, _confirmedSaiBasis, _price.text, _monthlyRent.text, _currency],
    };
    return {for (final entry in values.entries)
      entry.key: jsonEncode([_type, _purpose, entry.value])};
  }

  bool _clearChangedValidation() {
    if (_serverValidation.isEmpty) return false;
    final values = _currentValidationValues();
    final before = _serverValidation.length;
    _serverValidation.removeWhere((error) =>
      _validationValues[error.field] != values[error.field]);
    return before != _serverValidation.length;
  }

  bool _showServerValidation(Object error) {
    if (!mounted || _disposed || !_sessionValid) return false;
    final errors = ListingValidationError.fromError(error);
    if (errors.isEmpty) return false;
    errors.sort((a, b) => (a.step ?? 4).compareTo(b.step ?? 4));
    super.setState(() {
      _serverValidation = errors;
      _validationValues = _currentValidationValues();
      _stepError = null;
    });
    _revealValidation(errors.first);
    return true;
  }

  String get _validationView => '$_step:${_completionOnly ? 'completion' : 'full'}';

  void _revealValidation(ListingValidationError error) {
    if (!_sessionValid) return;
    FocusScope.of(context).unfocus();
    super.setState(() {
      if (error.step != null) {
        _completionOnly = false;
        _step = error.step!;
      }
      if (CategoryPropertyFacts.keys.contains(error.field)) _categoryRevealGeneration++;
    });
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted || !_sessionValid) return;
      final target = _validationAnchors['$_validationView:${error.field}']?.currentContext;
      if (target != null) {
        unawaited(Scrollable.ensureVisible(target,
          alignment: .1, duration: AppMotion.fast));
      } else if (_editorScroll.hasClients) {
        _editorScroll.jumpTo(0);
      }
    });
  }

  Widget _validationSummary() => Padding(
    key: const ValueKey('listing-server-validation'),
    padding: const EdgeInsets.only(bottom: AppSpacing.s16),
    child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Semantics(liveRegion: true, child: AppText('راجع الحقول المحددة؛ مدخلاتك وصورك باقية.',
        style: TextStyle(color: Theme.of(context).colorScheme.error))),
      for (final field in _serverValidation.map((error) => error.field).toSet())
        TextButton(
          key: ValueKey('listing-server-jump-$field'),
          onPressed: _busy ? null : () => _revealValidation(
            _serverValidation.firstWhere((error) => error.field == field)),
          child: Align(alignment: AlignmentDirectional.centerStart,
            child: Text(_serverValidation.where((error) => error.field == field)
              .map((error) => '${error.label}: ${error.messages.join(' ')}').join('\n')))),
    ]),
  );

  Widget _validationField(String field, Widget child) {
    final messages = _serverValidation.where((error) => error.field == field)
      .expand((error) => error.messages.map((message) =>
        error.index == null ? message : '${error.label}: $message')).toSet();
    return KeyedSubtree(
      key: _validationAnchors.putIfAbsent('$_validationView:$field', GlobalKey.new),
      // Keep the control mounted when its message clears, including its
      // focus/keyboard and selection while the user corrects the value.
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [child, if (messages.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 6),
          child: Semantics(liveRegion: true, child: Text(messages.join('\n'),
            key: ValueKey('listing-server-error-$field'),
            style: Theme.of(context).textTheme.bodySmall?.copyWith(
              color: Theme.of(context).colorScheme.error))))]),
    );
  }

  Widget _editorTextField({Key? key, TextEditingController? controller,
    String? label, String? hint, String? helperText,
    TextInputType? keyboardType, List<TextInputFormatter>? inputFormatters,
    ValueChanged<String>? onChanged, bool enabled = true, int maxLines = 1}) {
    final child = AppTextField(key: key, controller: controller, label: label,
      hint: hint, helperText: helperText, keyboardType: keyboardType,
      inputFormatters: inputFormatters, onChanged: onChanged,
      enabled: enabled, maxLines: maxLines);
    for (final entry in _recoveryFields.entries) {
      if (identical(entry.value, controller)) {
        return _validationField(ListingValidationError.fieldFor(entry.key), child);
      }
    }
    return child;
  }

  Widget _editorSelectField<T>({required String field, Key? key, T? value,
    required List<DropdownMenuItem<T>> items, required ValueChanged<T?>? onChanged,
    InputDecoration decoration = const InputDecoration(), bool isExpanded = true}) =>
      _validationField(field, AppSelectField<T>(key: key, value: value,
        items: items, onChanged: onChanged, decoration: decoration, isExpanded: isExpanded));

  String get _editSignature {
    final data = _serverSnapshot(_recoverySnapshot())..remove('step')..remove('server_property_id')..remove('first_saved_at');
    if (!_saiTouched) {
      final fields=Map<String,dynamic>.from(data['fields'] as Map);
      fields.remove('broker_sai_rate_percent');fields.remove('fixed_sai_amount');data['fields']=fields;
    }
    return jsonEncode([data, _localVideo?['key']]);
  }
  bool get _hasUnsavedChanges => _recoveryReady && _sessionValid &&
    (_recoveryFailed || _editSignature != (_confirmedEditSignature ?? _initialEditSignature));

  List<String> get _photoKeys {
    final active = <String>{if (!_replaceImages) ...?_existing?.images.map((i)=>'property-${i.id}').where((k)=>!_removedPhotoKeys.contains(k)),
      ..._remotePhotos.keys.where((k) => !_removedPhotoKeys.contains(k)),
      for (final path in _imagePaths) _localPhotoKeys.putIfAbsent(path, newListingDraftKey),
      ..._photoOrder.where((key)=>!_removedPhotoKeys.contains(key) && !(_replaceImages && key.startsWith('property-')))};
    return [..._photoOrder.where(active.remove), ...active];
  }
  int get _effectiveImageCount => _photoKeys.length;

  void _adoptAccountDraft(ListingAccountDraft draft) {
    _draftRevision = draft.revision;
    _videoLimits = draft.videoLimits;
    _draftVideo = draft.video;
    _uploadStates = draft.uploads;
    for (final entry in draft.uploads.entries) {
      if (_removedPhotoKeys.contains(entry.key) || draft.images.containsKey(entry.key)) continue;
      final status = entry.value['status'];
      if (const ['failed','expired','cancelled'].contains(status)) {
        _photoStates[entry.key] = 'failed';
        _photoErrors[entry.key] = 'تعذّر اعتماد الصورة. استبدلها أو أزلها.';
      }
    }
    _firstSavedAt = draft.firstSavedAt?.toUtc().toIso8601String() ?? _firstSavedAt;
    if (!draft.isRecovery) _draftSavedExplicitly = true;
    _remotePhotos..clear()..addAll(draft.images);
    for (final key in draft.images.keys) { if (!_removedPhotoKeys.contains(key)) { _photoStates[key]='complete';_photoErrors.remove(key); } }
    _recoveredServerId = draft.propertyId ?? _recoveredServerId;
    final promoted=draft.payload['promoted_image_keys'];
    if (draft.propertyId!=null && promoted is Map && promoted.isNotEmpty) {
      final aliases=Map<String,String>.from(promoted);
      _photoOrder=_photoKeys.map((key)=>aliases[key] ?? key).toList();
      final removed=_removedPhotoKeys.map((key)=>aliases[key] ?? key).toSet();
      _removedPhotoKeys..clear()..addAll(removed);
      _imagePaths.removeWhere((path)=>aliases.containsKey(_localPhotoKeys[path]));
      _localPhotoKeys.removeWhere((path,key)=>aliases.containsKey(key));
      for (final key in aliases.keys) { _photoStates.remove(key);_photoErrors.remove(key); }
    }
  }

  Map<String, dynamic> _serverSnapshot(Map<String, dynamic> snapshot) {
    final data = Map<String, dynamic>.from(jsonDecode(jsonEncode(snapshot)) as Map);
    data.remove('draft_key'); data.remove('server_revision'); data.remove('image_tokens');
    for (final key in ['remote_images','removed_image_keys','photo_states','ownership_proof_path','account_checkpoint_key','account_checkpoint_signature','promoted_image_keys']) { data.remove(key); }
    final fields = Map<String, dynamic>.from(data['fields'] as Map);
    const aliases = {'area':'area_value','parking':'has_parking','elevator':'has_elevator','facade':'building_facade','land_boundary':'land_boundary_geojson'};
    for (final key in fields.keys.toList()) { if (!DynamicPropertySchema.applies(aliases[key] ?? key, data)) fields.remove(key); }
    for (final key in data.keys.toList()) { if (!DynamicPropertySchema.applies(aliases[key] ?? key, data)) data.remove(key); }
    if (!DynamicPropertySchema.applies('area_value', data)) data.remove('area_unit');
    if (data['purpose'] == 'rent') fields.remove('price');
    data['fields'] = fields;
    data.remove('offline_prepared');
    data.remove('video_recovery');
    return data;
  }

  Future<void> _saveAccount(Map<String, dynamic> snapshot, Map<String, String> photos, {bool manual = false}) {
    if (_draftPolicy != null || (_accountNeedsAction && !manual)) return _accountTail;
    if (_localOnly || (_pendingWholeFloorType != null && _ownedIdentitySource == null)) {
      _pendingAccount = null;
      return _accountTail;
    }
    if (_accountConflict || !_sessionValid || _disposed || (!(manual && _draftSavedExplicitly) && !_autoSaveEligible())) return _accountTail;
    if (_accountSyncing && !manual && _pendingAccount?.$3 == true) return _accountTail;
    _pendingAccount = (_serverSnapshot(snapshot), Map.of(photos), manual);
    _accountSaved = false;
    if (_accountSyncing) return _accountTail;
    _accountNeedsAction = false;
    _accountSyncing = true;
    _accountTail = () async {
      try {
        await _accountRepository.syncRestart(_recoveryUserId!, _recoveryStore);
        accountLoop: while (_pendingAccount != null) {
          var pending = _pendingAccount!; _pendingAccount = null;
          if (_localOnly) return;
          if (!pending.$3 && !_autoSaveEligible()) continue accountLoop;
          if (_needsReconcile) {
            try {
              final latest=await _accountRepository.get(_draftKey).timeout(const Duration(seconds:30));
              if (_disposed || !_sessionValid || _recoveryFinished) return;
              // An offline request may never reach the server. Its unchanged
              // acknowledged revision is safe to retry, as is our own write
              // whose response was lost. A newer foreign checkpoint still conflicts.
              final unchanged = latest.revision == _draftRevision;
              final ownCheckpoint = _checkpointKey != null &&
                  latest.payload['checkpoint_key'] == _checkpointKey;
              if (!unchanged && !ownCheckpoint) {
                final request = RequestOptions();
                throw DioException(requestOptions: request,
                  response: Response(requestOptions: request, statusCode: 409,
                    data: const {'code': 'draft_revision_conflict'}),
                  type: DioExceptionType.badResponse);
              }
              _adoptAccountDraft(latest);
              if (latest.payload['promoted_image_keys'] is Map && (latest.payload['promoted_image_keys'] as Map).isNotEmpty) {
                if (!await _resolveRecoveredDraft()) throw StateError('تعذر استعادة الإعلان المحفوظ. أعد المحاولة.');
                if (_disposed || !_sessionValid || _recoveryFinished) return;
                pending=(_serverSnapshot(_recoverySnapshot()),{for (final path in List<String>.of(_imagePaths)) _localPhotoKeys[path]!:path},pending.$3);
              }
            } on DioException catch (error) { if (error.response?.statusCode != 404 || _draftRevision != 0) rethrow; }
            _needsReconcile=false;
          }
          if (_localOnly || !pending.$3 && !_autoSaveEligible()) continue accountLoop;
          final signature=jsonEncode(pending.$1);
          if (_checkpointSignature != signature) { _checkpointSignature=signature;_checkpointKey=newListingDraftKey(); }
          final payload={...pending.$1,'checkpoint_key':_checkpointKey};
          var draft = await _accountRepository.save(_draftKey, payload, _draftRevision,
            propertyId: _existing?.id ?? _recoveredServerId).timeout(const Duration(seconds:90));
          if (_disposed || !_sessionValid || _recoveryFinished) return;
          _adoptAccountDraft(draft);
          final order = (pending.$1['image_order'] as List? ?? const []).whereType<String>().toSet();
          for (final key in _remotePhotos.keys.toList()) {
            if (order.contains(key)) continue;
            if (!pending.$3 && !_autoSaveEligible()) continue accountLoop;
            final removed = await _draftOperation(
              () => _accountRepository.removeImage(_draftKey, key, _draftRevision), manual: pending.$3);
            if (removed == null) continue accountLoop;
            draft = removed;
            if (_disposed || !_sessionValid || _recoveryFinished) return;
            _adoptAccountDraft(draft);
          }
          for (final photo in pending.$2.entries) {
            if (!pending.$3 && !_autoSaveEligible()) continue accountLoop;
            if (_remotePhotos.containsKey(photo.key) || !order.contains(photo.key) || _removedPhotoKeys.contains(photo.key)) continue;
            if (_photoStates[photo.key]=='failed' && !_retryPhotoKeys.remove(photo.key)) continue;
            // Recovered paths and photos selected under another property type
            // must pass the same check before any photo bytes leave the device.
            final type = pending.$1['type'] as String;
            if (type != _type) continue accountLoop;
            final issue = await _checkListingPhoto(photo.value, type);
            if (_disposed || !_sessionValid || _recoveryFinished) return;
            if (type != _type || (!pending.$3 && !_autoSaveEligible())) continue accountLoop;
            if (_removedPhotoKeys.contains(photo.key)) continue;
            if (issue != null) {
              _photoStates[photo.key] = 'failed';
              _photoErrors[photo.key] = issue.message;
              if (mounted) super.setState(() {});
              continue;
            }
            var connectionLost=false;
            final token=CancelToken();_photoCancels[photo.key]=token;_photoStates[photo.key]='uploading';_photoErrors.remove(photo.key);
            if (mounted) super.setState(() {});
            try {
              final uploaded = await _draftOperation(() => _accountRepository.upload(_draftKey, photo.key, photo.value, _draftRevision,
                cancelToken:token,onSendProgress:(sent,total) {
                  if (_disposed || !_sessionValid || _removedPhotoKeys.contains(photo.key)) return;
                  _photoProgress[photo.key]=total>0 ? sent/total : 0;
                  _photoStates[photo.key]=total>0 && sent>=total ? 'processing' : 'uploading';
                  if (mounted) super.setState(() {});
                }), manual: pending.$3);
              if (uploaded == null) {
                _photoStates[photo.key]='queued';
                _photoProgress.remove(photo.key);
                if (mounted) super.setState(() {});
                continue accountLoop;
              }
              draft = uploaded;
              if (_disposed || !_sessionValid || _recoveryFinished) return;
              _adoptAccountDraft(draft);
            } catch (error) {
              if (_disposed || !_sessionValid || _recoveryFinished) return;
              if (!_removedPhotoKeys.contains(photo.key)) {
                _photoStates[photo.key]='failed';
                _photoErrors[photo.key]=error is ListingUploadIssue ? error.message : friendlyApiError(error);
              }
              _needsReconcile=true;
              connectionLost=error is TimeoutException || error is DioException && const [DioExceptionType.connectionError,DioExceptionType.connectionTimeout,DioExceptionType.sendTimeout,DioExceptionType.receiveTimeout].contains(error.type);
              if (error is DioException &&
                  (const [401, 403, 419, 428, 429].contains(error.response?.statusCode) ||
                   error.response?.data is Map && error.response?.data['code'] == 'draft_revision_conflict')) {
                rethrow;
              }
            } finally { _photoCancels.remove(photo.key); }
            await _writeLocalRecovery(manual: pending.$3);
            if (mounted) super.setState(() {});
            // A lost connection pauses untouched files; a file-specific failure still allows the rest.
            if (connectionLost) break;
          }
          // Persist the acknowledged revision and remote image keys even when one later file fails.
          await _writeLocalRecovery(manual: pending.$3);
        }
        final ready=_photoKeys.every((key)=>key.startsWith('property-') || _remotePhotos.containsKey(key));
        _accountSaved = ready && _checkpointSignature==jsonEncode(_serverSnapshot(_recoverySnapshot()));
        if (ready && !_offline && _persistStarting) _offlinePrepared = false;
        _accountError = ready ? null : 'لم يكتمل رفع بعض الصور. أعد محاولة الملف المتعثر.';
        if (_accountSaved) _confirmedEditSignature=_editSignature;
      } catch (e) {
        final status = e is DioException ? e.response?.statusCode : null;
        _draftPolicy = UgcPolicyPrompt.fromFailure(e);
        _accountNeedsAction = const [401, 403, 409, 419, 422, 428, 429].contains(status);
        if (_accountNeedsAction) _pendingAccount = null;
        _needsReconcile = true;
        _accountSaved = false;
        _accountError = status == 419 ? 'جدّد جلسة الحساب قبل إعادة الحفظ.'
          : e is TimeoutException ? 'انتهت مهلة الحفظ في الحساب. أعد المحاولة بعد التحقق من الاتصال.'
          : friendlyApiError(e);
        if (mounted && !_disposed && _sessionValid &&
            _checkpointSignature == jsonEncode(_serverSnapshot(_recoverySnapshot()))) {
          _showServerValidation(e);
        }
        final data = e is DioException && e.response?.statusCode == 409 ? e.response?.data : null;
        _accountConflict = data is Map && data['code'] == 'draft_revision_conflict';
      } finally {
        _accountSyncing = false;
        if (mounted && !_disposed) super.setState(() {});
      }
    }();
    return _accountTail;
  }

  Future<void> _reviewDraftPolicy() async {
    final policy = _draftPolicy;
    if (policy == null || _reviewingDraftPolicy || !_sessionValid || _disposed) return;
    super.setState(() => _reviewingDraftPolicy = true);
    try {
      final accepted = await showUgcPolicyDialog(context, ref, policy);
      if (accepted != true || !mounted || !_sessionValid || _disposed || _draftPolicy != policy) return;
      super.setState(() { _draftPolicy = null; _accountError = null; });
      await _saveRecovery(retryFailed:true,manual:true);
    } finally {
      if (mounted && !_disposed) super.setState(() => _reviewingDraftPolicy = false);
    }
  }

  Future<ListingAccountDraft?> _draftOperation(Future<ListingAccountDraft> Function() operation, {required bool manual}) async {
    if (_localOnly || !manual && !_autoSaveEligible()) return null;
    try { return await operation().timeout(const Duration(minutes:2)); }
    on DioException catch (error) {
      if (error.response?.statusCode != 409 || error.response?.data is! Map || error.response?.data['code'] != 'draft_revision_conflict') rethrow;
      final latest=await _accountRepository.get(_draftKey).timeout(const Duration(seconds:30));
      if (_disposed || !_sessionValid || latest.payload['checkpoint_key'] != _checkpointKey) rethrow;
      _adoptAccountDraft(latest);
      if (_localOnly || !manual && !_autoSaveEligible()) return null;
      return operation().timeout(const Duration(minutes:2));
    }
  }

  void _clearHiddenFields() {
    for (final entry in _categoryNumbers.entries) {
      if (!_applies(entry.key)) entry.value.clear();
    }
    _categoryChoices.removeWhere((key, _) => !_applies(key));
    if (_parkingChoice != 'yes' && _categoryNumbers['parking_spaces']!.text.isNotEmpty) {
      _categoryNumbers['parking_spaces']!.clear();
    }
    if (_categoryChoices['has_separate_majlis'] != 'yes') {
      _categoryChoices.remove('has_majlis_bathroom');
    }
    if (!_applies('floors_count')) { _floorsCount.clear(); _unitsPerFloor = []; _sameFloorUnits = false; }
    if (!_applies('shop_openings')) _shopOpenings.clear();
    if (!_applies('tenure_type')) _tenureType = null;
    if (!_applies('bedrooms')) _bedrooms.clear();
    if (!_applies('bathrooms')) _bathrooms.clear();
    if (!_applies('has_parking')) _parkingChoice = null;
    if (!_applies('has_elevator')) _elevatorChoice = null;
    if (!_applies('building_facade')) _facade = null;
    if (!_applies('floor_number')) _floorNumber.clear();
    if (!_applies('unit_number')) _unitNumber.clear();
    if (!_applies('building_reference')) _buildingReference.clear();
    if (!_applies('area_value')) { _area.clear(); _areaUnit = 'sqm'; }
    if (_type == 'shop' && _areaUnit != 'sqm') {
      final area = double.tryParse(_area.text);
      if (area != null) _area.text = formatPropertyAreaValue(area * (propertyAreaUnitSquareMetres[_areaUnit] ?? 1));
      _areaUnit = 'sqm';
    }
    if (!_applies('rental_conditions')) { _rentalConditions = []; _advanceMonths.clear(); _rentalTermMonths.clear(); }
    if (!_applies('land_boundary_geojson')) _landBoundaryGeoJson = null;
    if (!_applies('broker_sai_rate_percent')) _saiRate.clear();
    if (!_applies('fixed_sai_amount')) _saiAmount.clear();
  }

  // A recovery payload is editable input, not proof of a historical identity.
  // Only the same owned listing loaded for the current actor can retain it.
  PropertyDetails? get _ownedIdentitySource {
    // The actor listener invalidates this editor on account changes. Keep this
    // snapshot helper free of ref reads: dispose also writes local recovery.
    if (!_sessionValid || _recoveryUserId == null) return null;
    final property = _existing;
    final linkedId = widget.existingProperty?.id ?? widget.accountDraft?.propertyId ?? _recoveredServerId;
    if (property == null || !property.isOwner || property.id != linkedId ||
        (_recoveredServerId != null && _recoveredServerId != property.id) ||
        (widget.accountDraft?.propertyId != null && widget.accountDraft!.propertyId != property.id)) {
      return null;
    }
    return property;
  }

  String _normalizeFloor(String value) {
    final text = value.replaceAllMapped(RegExp('[٠-٩]'), (match) => (match[0]!.codeUnitAt(0) - 0x660).toString())
        .trim().replaceAll('أ', 'ا').replaceAll('إ', 'ا')
        .replaceFirst(RegExp(r'^(?:الدور|الطابق)\s*'), '');
    return const {'ارضي':'0','الارضي':'0','الاول':'1','الثاني':'2','الثالث':'3','الرابع':'4',
      'الخامس':'5','السادس':'6','السابع':'7','الثامن':'8','التاسع':'9','العاشر':'10'}[text] ?? text;
  }

  String? get _retainedLegacyFloor {
    final property = _ownedIdentitySource;
    if (_type != 'apartment' || property == null ||
        !(property.type == 'apartment' || (property.type == 'floor' && _wholeFloor))) {
      return null;
    }
    final stored = property.floorNumber;
    if (stored == null || stored.trim().isEmpty) return null;
    final normalized = _normalizeFloor(stored);
    if (DynamicPropertySchema.floorOptionsFor('apartment').containsKey(normalized) ||
        _normalizeFloor(_floorNumber.text) != normalized) {
      return null;
    }
    return stored;
  }

  String get _floorValue => _retainedLegacyFloor ??
      (_type == 'apartment' ? _normalizeFloor(_floorNumber.text) : _floorNumber.text.trim());
  bool get _apartmentFloorValid => _retainedLegacyFloor != null ||
      DynamicPropertySchema.floorOptionsFor('apartment').containsKey(_normalizeFloor(_floorNumber.text));
  String get _wireType => _type == 'apartment' && _wholeFloor && _ownedIdentitySource?.type == 'floor'
      ? 'floor' : _type;

  void _reconcileRecoveredWholeFloor() {
    final identity = _ownedIdentitySource;
    if (identity == null && _existing == null && _recoveredServerId != null) {
      // Keep the original recovery input locally while offline. It cannot
      // grant a whole-floor identity or be sent until the linked owner loads.
      _wholeFloor = false;
      return;
    }
    _wholeFloor = (_wholeFloor || _pendingWholeFloorType != null) && _type == 'apartment' &&
        identity != null && (identity.type == 'floor' ||
          (identity.type == 'apartment' && identity.unitOccupiesEntireFloor));
    _pendingWholeFloorType = null;
  }

  Widget _floorSelector() {
    final value = _floorValue, options = {...DynamicPropertySchema.floorOptionsFor(_type)};
    final legacy = _retainedLegacyFloor;
    if (legacy != null) options[legacy] = 'الدور ${arabicDigits(legacy)} (محفوظ للإعلان الحالي)';
    final selected = value.isNotEmpty && (options.containsKey(value) || _type != 'apartment') ? value : null;
    return _editorSelectField<String>(field: 'floor_number', key: const ValueKey('listing-floor-select'), value: selected,
      isExpanded: true, decoration: (InputDecoration(labelText: _type == 'apartment' ? 'الشقة في الدور' : 'الدور',
        errorText: _type == 'apartment' && value.isNotEmpty && !options.containsKey(value) ? 'اختر دورًا من الأرضي إلى السابع.' : null)).localized(context),
      items: [for (final entry in options.entries) DropdownMenuItem(value: entry.key, child: AppText(entry.value)),
        if (_type != 'apartment' && value.isNotEmpty && !options.containsKey(value)) DropdownMenuItem(value: value, child: Text(value))],
      onChanged: _busy ? null : (value) => setState(() => _floorNumber.text = value ?? ''));
  }

  void _descriptionVoiceChanged() {
    if (!mounted) return;
    if (_descriptionCapture.active && _descriptionCapture.preview.isNotEmpty) {
      final text = appendDictation(_descriptionVoiceBase, _descriptionCapture.preview);
      _unconfirmedVoiceDescription = text;
      _description.value = TextEditingValue(text: text, selection: TextSelection.collapsed(offset: text.length));
    }
    super.setState(() {});
  }
  void _cancelDescriptionVoice() {
    if (!_descriptionCapture.active && !_descriptionCapture.canRetry) return;
    ++_descriptionVoiceTurn; _descriptionCapture.cancel(); _unconfirmedVoiceDescription = null; _description.text = _descriptionVoiceBase;
  }
  void _restartDescriptionVoice() {
    if (_descriptionCapture.active) { _cancelDescriptionVoice(); }
    else if (_lastDescriptionVoiceBase != null && _description.text == _lastDescriptionVoiceText) { _description.text = _lastDescriptionVoiceBase!; }
    unawaited(_dictateDescription());
  }
  Future<void> _dictateDescription({bool retry = false}) async {
    if (_busy || _descriptionCapture.active) return;
    FocusScope.of(context).unfocus();
    _recoveryTimer?.cancel();
    // Retrying an unconfirmed hypothesis must not append it a second time.
    if (_unconfirmedVoiceDescription == null) _descriptionVoiceBase = _description.text;
    final actor = ref.read(authControllerProvider).asData?.value?.id, turn = ++_descriptionVoiceTurn;
    final text = retry ? await _descriptionCapture.retryTranscription() : await _descriptionCapture.start();
    if (!mounted || turn != _descriptionVoiceTurn || actor != ref.read(authControllerProvider).asData?.value?.id) return;
    final complete = text ?? (_descriptionCapture.error != null ? _descriptionCapture.stablePreview : '');
    final tentative = complete.isEmpty && text == null && _descriptionCapture.error != null
        ? _descriptionCapture.preview.trim() : '';
    final displayed = appendDictation(_descriptionVoiceBase, complete.isNotEmpty ? complete : tentative);
    _unconfirmedVoiceDescription = tentative.isEmpty ? null : displayed;
    _description.text = displayed;
    if (complete.isNotEmpty) { _lastDescriptionVoiceBase = _descriptionVoiceBase; _lastDescriptionVoiceText = _description.text; }
    if (_description.text.length > 5000) setState(() => _descriptionError = 'الوصف محفوظ هنا. اختصره إلى 5000 حرف قبل الحفظ.');
    if (tentative.isEmpty) _scheduleRecovery();
  }

  Set<String> _missingFields() {
    final facts = {..._aiFacts(), 'type':_type, 'purpose':_purpose, 'latitude':_latitude, 'longitude':_longitude};
    final required = {...DynamicPropertySchema.required(_schemaContext), 'title','governorate','latitude','longitude','price'};
    final result = <String>{};
    for (final key in required) {
      final value = key == 'price' ? _effectivePrice : facts[key];
      if (value == null || value == '' || (const ['area_value','price','bedrooms','bathrooms'].contains(key) && (value is! num || value <= 0))) result.add(key);
    }
    if (!_typeConfirmed) result.add('type'); if (!_purposeConfirmed) result.add('purpose');
    if (_title.text.trim().length < 4) result.add('title');
    if (_governorate.text.trim().length < 2) result.add('governorate');
    if (_composedAddress.length < 3) result.add('address');
    if (_applies('floors_count')) {
      final count = _optionalInt(_floorsCount) ?? 0;
      if (count < 1 || count > 50) result.add('floors_count');
      if (_unitsPerFloor.length != count || _unitsPerFloor.any((v) => (int.tryParse(v) ?? 0) < 1 || (int.tryParse(v) ?? 0) > 100)) result.add('units_per_floor');
    }
    if (_type == 'shop' && ((_optionalInt(_shopOpenings) ?? 0) < 1 || (_optionalInt(_shopOpenings) ?? 0) > 100)) result.add('shop_openings');
    if (_type == 'apartment' && !_apartmentFloorValid) result.add('floor_number');
    if (_purpose == 'rent' && _rentalConditionsError() != null) result.add('rental_conditions');
    if (_effectiveImageCount == 0 || _photoKeys.any((key) => !key.startsWith('property-') && !_remotePhotos.containsKey(key))) result.add('photos');
    if (!_isSaiReady) result.add('sai');
    if (_type == 'land' && _landBoundaryGeoJson == null) result.add('boundary');
    if (_contactPolicy.error(_phone.text, required: true) != null || _contactPolicy.error(_whatsapp.text) != null) result.add('contact_phone');
    return result;
  }

  Widget _completionStep() {
    final keys = _completionFields;
    final locationMissing = keys.any(const {'latitude','longitude','governorate','address'}.contains);
    Widget text(String key, TextEditingController controller, String label, {bool numeric = false}) =>
      !keys.contains(key) ? const SizedBox.shrink() : Padding(padding: const EdgeInsets.only(top: 12), child: _editorTextField(
        controller: controller, label: label, enabled: !_busy && (!const ['governorate','district','street'].contains(key) || _hasLocation),
        keyboardType: numeric ? const TextInputType.numberWithOptions(decimal: true) : TextInputType.text));
    Widget choice(String key, String label, String? value, Map<String,String> options, ValueChanged<String?> change) => !keys.contains(key)
      ? const SizedBox.shrink() : Padding(padding: const EdgeInsets.only(top: 12), child: _editorSelectField<String>(field: key,
        value: value, isExpanded: true, decoration: (InputDecoration(labelText: label)).localized(context),
        items: [for (final e in options.entries) DropdownMenuItem(value: e.key, child: AppText(e.value))], onChanged: _busy ? null : change));
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      AppText('أكمل الناقص فقط', style: Theme.of(context).textTheme.titleLarge), const SizedBox(height: 8),
      const AppText('نقلنا المعلومات التي راجعتها إلى المسودة. أكمل البيانات المطلوبة ثم راجع الإعلان وأرسله.'),
      const SizedBox(height: 12),
      _completedSummary(),
      choice('type','أكد نوع العقار',_typeConfirmed ? _type : null,_typeLabels,(value) async {
        if (value == null || !await _confirmListingTypeChange(value)) return;
        setState(() { _applyListingType(value); _clearHiddenFields(); _completionFields = _missingFields(); });
      }),
      choice('purpose','أكد الغرض',_purposeConfirmed ? _purpose : null,const {'sale':'للبيع','rent':'للإيجار'},(v) => setState(() {
        _changePurpose(v!); _purposeConfirmed = true; _clearHiddenFields(); _completionFields = _missingFields(); unawaited(_loadSaiPolicy()); })),
      if (_typeConfirmed && _purposeConfirmed) ...[
        text('title',_title,'عنوان الإعلان'),
        if (_requiresSaleTenure) choice('tenure_type','نوع الملكية',_tenureType,const {'freehold':'حر','waqf':'وقف'},(v) => setState(() => _tenureType = v)),
        if (locationMissing) ...[const SizedBox(height: 12), _locationCard()],
        text('governorate',_governorate,'المحافظة'),
        if (keys.contains('boundary')) TextButton(onPressed: _busy ? null : _pickLandBoundary, child: const AppText('تحديد حدود الأرض')),
        if (keys.contains('floor_number') && _unitNeedsFloor) Padding(padding: const EdgeInsets.only(top: 12), child: _floorSelector()),
        if (_applies('unit_number')) text('unit_number',_unitNumber,'رقم الوحدة أو موضعها'),
        if (_applies('area_value')) text('area_value',_area,_areaInputLabel,numeric:true),
        if (_applies('floors_count') && (keys.contains('floors_count') || keys.contains('units_per_floor'))) ..._structureFields(),
        if (_type == 'shop' && keys.contains('shop_openings')) ...[const SizedBox(height: 12), _editorTextField(key: const ValueKey('listing-shop-openings'), controller: _shopOpenings, label: 'عدد الفتحات', keyboardType: TextInputType.number, enabled: !_busy)],
        if (_requiresResidential) ...[text('bedrooms',_bedrooms,'غرف النوم',numeric:true),text('bathrooms',_bathrooms,'الحمامات',numeric:true)],
        if (_requiresStructure) choice('has_parking','موقف السيارة',_parkingChoice,const {'yes':'يوجد','no':'لا يوجد'},(v) => setState(() => _parkingChoice = v)),
        if (_supportsFacade) choice('building_facade','واجهة البناء',_facade,propertyFacadeLabels,(v) => setState(() => _facade = v)),
        if (keys.contains('price')) ...[const SizedBox(height: 12), ..._priceFields()],
        if (keys.contains('photos')) ...[const SizedBox(height: 16), _listingPhotos(), const AppText('ارفع صورًا حقيقية للعقار.')],
        if (keys.contains('sai')) _validationField('sai', ListingSaiSection(purpose:_purpose,policy:_displayedSaiPolicy,rateController:_saiRate,amountController:_saiAmount,
          basis:_effectivePrice,amountType:_saiAmountType,accepted:_saiAccepted,error:_saiPolicyError,enabled:!_busy,
          currency: _currency, keepConfiguredShare: _preservesHistoricalSai, choiceConfirmed: _hasConfirmedSaiChoice, onEditHistoricalTerms: _editHistoricalSai,
          onChanged:_confirmSaiChoice,onAcceptanceChanged:(v) => setState(() => _saiAccepted = v),
          onAmountTypeChanged:_setSaiMode,onRetry:_loadSaiPolicy)),
        if (keys.contains('contact_phone')) ...[const SizedBox(height: 12),
          _editorTextField(controller: _phone, label: 'رقم الاتصال', keyboardType: TextInputType.phone, enabled: !_busy, helperText: 'رقم جوال يمني من 9 أرقام'),
          if (_contactPolicy.error(_whatsapp.text) != null) _editorTextField(controller: _whatsapp, label: 'رقم اتصال آخر', keyboardType: TextInputType.phone, enabled: !_busy)],
        if (keys.contains('rental_conditions')) _validationField('rental_conditions', RentalConditionsEditor(value: _rentalConditions, enabled: !_busy,
          onChanged: (value) => setState(() => _rentalConditions = value))),
      ],
      const SizedBox(height: 20),
      TextButton(key: const ValueKey('listing-review-completed'), onPressed: _busy ? null : () => _showFullStep(0), child: const AppText('مراجعة وتعديل البيانات المكتملة والاختيارية')),
    ]);
  }

  Widget _completionActions() => _FinalActionsBar(busy:_busy || _descriptionCapture.active,
    onPrevious:() => _showFullStep(_step),onPreview:_preview,
    primaryLabel: 'معاينة الإعلان',
    primaryIcon: Icons.visibility_outlined,
    saveLabel: _correctionSaveLabel,
    onSaveDraft:() => _persist(submit:false),onSubmit:_reviewCompletedDraft);

  void _reviewCompletedDraft() {
    if (_rejectInvalidEnteredSai()) return;
    FocusScope.of(context).unfocus();
    final validation = _validateForSubmit();
    if (validation != null) {
      setState(() => _completionFields = _missingFields());
      setState(() => _stepError = validation);
      if (_editorScroll.hasClients) {
        _editorScroll.animateTo(0, duration: AppMotion.fast, curve: Curves.easeOut);
      }
      return;
    }
    unawaited(_preview());
  }

  Widget _completedSummary() {
    final missing = _missingFields();
    final lines = <String>[
      if (!missing.contains('title')) _title.text.trim(),
      if (_typeConfirmed && _purposeConfirmed) '${_typeLabels[_type]} ${_purpose == 'rent' ? 'للإيجار' : 'للبيع'}',
      if (!missing.contains('governorate')) _composedAddress,
      if (!missing.contains('price')) _priceSummaryText,
      if (_requiresResidential && !missing.contains('bedrooms') && !missing.contains('bathrooms')) '${_bedrooms.text} غرف نوم · ${_bathrooms.text} حمامات',
      if (_unitNeedsFloor && !missing.contains('floor_number')) 'الدور: ${DynamicPropertySchema.floorOptionsFor(_type)[_floorNumber.text] ?? _floorNumber.text}',
      if (_hasLocation) 'نقطة العقار مؤكدة',
      if (_hasLocation && _locationMethod == 'gps') propertyLocationAccuracyLabel(_locationAccuracyMetres, _locationReducedAccuracy),
      if (_effectiveImageCount > 0) '$_effectiveImageCount صور في المسودة',
    ];
    return AppSurface(key: const ValueKey('listing-completed-summary'), child: Column(
      crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        AppText('بياناتك المكتملة', style: Theme.of(context).textTheme.titleSmall),
        for (final line in lines) Padding(padding: const EdgeInsets.only(top: 4), child: Text(line)),
        if (missing.isEmpty) const Padding(padding: EdgeInsets.only(top: 8), child: AppText('المتطلبات مكتملة. راجع المعاينة قبل الإرسال.')),
      ]));
  }

  void _returnToCompletion() {
    FocusScope.of(context).unfocus();
    setState(() { _reviewingCompleted = false; _completionOnly = true; _completionFields = _missingFields(); _stepError = null; });
    if (_editorScroll.hasClients) _editorScroll.jumpTo(0);
  }

  String? _rentalConditionsError() {
    int? advance, duration;
    for (final condition in _rentalConditions) {
      if (const ['advance', 'duration'].contains(condition['kind']) && (condition['months'] is! int || (condition['months'] as int) < 1 || (condition['months'] as int) > 24)) return 'أكمل عدد الأشهر للشرط المحدد (من 1 إلى 24).';
      if (condition['kind'] == 'special' && (condition['text']?.toString().trim().isEmpty ?? true)) return 'اكتب الشرط الخاص أو احذفه.';
      if (condition['kind'] == 'advance') advance = condition['months'] as int;
      if (condition['kind'] == 'duration') duration = condition['months'] as int;
    }
    if (advance != null && duration != null && advance > duration) return 'أشهر المقدم لا يمكن أن تتجاوز مدة العقد المحددة.';
    return null;
  }

  List<Widget> _structureFields() {
    final count = (_optionalInt(_floorsCount) ?? 0).clamp(0, 50).toInt();
    return [
      const SizedBox(height: 12),
      _validationField('floors_count', TextField(key: const ValueKey('listing-floors-count'), controller: _floorsCount,
        decoration: (const InputDecoration(labelText: 'عدد الأدوار')).localized(context), keyboardType: TextInputType.number, enabled: !_busy,
        onChanged: (_) => setState(() { final next = (_optionalInt(_floorsCount) ?? 0).clamp(0, 50).toInt(); _unitsPerFloor = List.generate(next, (i) => i < _unitsPerFloor.length ? _unitsPerFloor[i] : (_sameFloorUnits && _unitsPerFloor.isNotEmpty ? _unitsPerFloor.first : '')); }))),
      if (count > 0) CheckboxListTile(contentPadding: EdgeInsets.zero, title: const AppText('نفس العدد في كل دور'),
        value: _sameFloorUnits, onChanged: _busy ? null : (value) => setState(() { _sameFloorUnits = value ?? false; if (_sameFloorUnits) _unitsPerFloor = List.filled(count, _unitsPerFloor.isEmpty ? '' : _unitsPerFloor.first); })),
      _validationField('units_per_floor', const SizedBox.shrink()),
      for (var i = 0; i < (_sameFloorUnits && count > 0 ? 1 : count); i++) Padding(padding: const EdgeInsets.only(bottom: 12),
        child: TextFormField(key: ValueKey('listing-units-${_sameFloorUnits ? 'same' : i}-$_unitsGeneration'),
          initialValue: i < _unitsPerFloor.length ? _unitsPerFloor[i] : '', enabled: !_busy, keyboardType: TextInputType.number,
          decoration: (InputDecoration(labelText: _sameFloorUnits ? 'عدد الشقق في كل دور' : 'عدد الشقق في الدور ${i + 1}')).localized(context),
          onChanged: (value) => setState(() { if (_sameFloorUnits) { _unitsPerFloor = List.filled(count, value); } else { _unitsPerFloor = List.generate(count, (j) => j == i ? value : (j < _unitsPerFloor.length ? _unitsPerFloor[j] : '')); } }))),
    ];
  }

  Map<String, TextEditingController> get _recoveryFields => {
    'broker_sai_rate_percent': _saiRate,
    'fixed_sai_amount': _saiAmount,
    'title': _title, 'description': _description, 'ai_listing_brief': _assistantBrief, 'price': _price, 'monthly_rent': _monthlyRent,
    'rental_term_months': _rentalTermMonths, 'advance_months': _advanceMonths, 'area': _area,
    'floors_count': _floorsCount, 'shop_openings': _shopOpenings, 'bedrooms': _bedrooms, 'bathrooms': _bathrooms, 'governorate': _governorate, 'city': _city, 'district': _district, 'neighborhood': _neighborhood,
    'street': _street, 'building_reference': _buildingReference, 'unit_number': _unitNumber,
    'floor_number': _floorNumber, 'phone': _phone, 'whatsapp': _whatsapp,
    ..._categoryNumbers,
  };

  Map<String, dynamic> _recoverySnapshot() => {
    'offline_prepared': _offlinePrepared,
    if (_localVideo != null) 'video_recovery': _localVideo,
    if (_firstSavedAt != null) 'first_saved_at': _firstSavedAt,
        'editor_version': 11, 'draft_kind': _draftSavedExplicitly ? 'saved' : 'recovery',
    'entry_method': widget.startWithAssistant ? 'assistant' : 'manual',
    'sai_policy_version': 2, 'sai_choice_confirmed': _hasConfirmedSaiChoice,
    if (_hasConfirmedSaiChoice) 'sai_choice_basis': _confirmedSaiBasis,
    'media_version':1, 'units_per_floor': _unitsPerFloor, 'same_floor_units': _sameFloorUnits, 'sai_amount_type': _saiAmountType, 'rental_conditions': _rentalConditions, 'unit_occupies_entire_floor': _wholeFloor || _pendingWholeFloorType != null, 'sai_touched': _saiTouched, 'sai_terms_accepted': _saiAccepted,
    'type_confirmed': _typeConfirmed, 'purpose_confirmed': _purposeConfirmed, 'completion_only': _completionOnly, 'completion_reviewing': _reviewingCompleted,
    'draft_key': _draftKey, 'server_revision': _draftRevision, 'image_tokens': _localPhotoKeys, 'image_order': _photoKeys,
    'remote_images':_remotePhotos, 'removed_image_keys':_removedPhotoKeys.toList(), 'photo_states':_photoStates,
    'account_checkpoint_key':_checkpointKey, 'account_checkpoint_signature':_checkpointSignature,
    'step': _step, 'purpose': _purpose, 'currency': _currency, 'type': _pendingWholeFloorType ?? _wireType, 'area_unit': _areaUnit,
    'tenure_type': _tenureType, 'parking': _parkingChoice, 'elevator': _elevatorChoice, 'facade': _facade,
    'location_accuracy_m': _locationAccuracyMetres, 'location_reduced_accuracy': _locationReducedAccuracy,
    'location_method': _locationMethod, 'location_context': _addressContext.toJson(),
    'latitude': _latitude, 'longitude': _longitude, 'land_boundary': _landBoundaryGeoJson,
    'replace_images': _replaceImages, 'price_display_mode': _priceDisplayMode,
    'server_property_id': _existing?.id ?? _recoveredServerId,
    'fields': {
      for (final entry in _recoveryFields.entries) entry.key: entry.key == 'floor_number' ? _floorValue :
        entry.key == 'description' && (_descriptionCapture.active || _unconfirmedVoiceDescription != null) ? _descriptionVoiceBase : entry.value.text,
      for (final key in CategoryPropertyFacts.choiceKeys) key: _categoryChoices[key] ?? '',
    },
  };

  @override
  void setState(VoidCallback fn) { super.setState(() { fn(); _clearHiddenFields(); }); _scheduleRecovery(); }

  void _scheduleRecovery() {
    if (mounted && _clearChangedValidation()) super.setState(() {});
    if (!_recoveryReady || _recoveryFinished || _recoveryUserId == null || _busy || _descriptionCapture.active || !_sessionValid || _disposed) return;
    if (_initialEditSignature!=null && _editSignature==_initialEditSignature && _confirmedEditSignature==null && !_recoverySaved && widget.accountDraft==null) return;
    if (!_autoSaveEligible()) {
      _recoveryTimer?.cancel();
      // The exit guard must still rebuild so a partial draft can be saved
      // manually even though automatic checkpoints are disabled.
      if (mounted) super.setState(() {});
      return;
    }
    if (_hasUnsavedChanges && _accountSaved) {
      super.setState(() => _accountSaved=false);
    } else if (mounted) {
      super.setState(() {});
    }
    _recoveryTimer?.cancel();
    _recoveryTimer = Timer(const Duration(milliseconds: 650), () => unawaited(_saveRecovery()));
  }

  void _descriptionChanged() {
    // Editing the visible proposal is an explicit user confirmation. Voice
    // updates keep the marker because they set it before writing the field.
    if (_unconfirmedVoiceDescription != null && _description.text != _unconfirmedVoiceDescription) {
      _unconfirmedVoiceDescription = null;
    }
    _scheduleRecovery();
  }

  Future<bool> _writeLocalRecovery({bool manual = false}) async {
    if (_offline) _offlinePrepared = true;
    final userId = _recoveryUserId;
    if (userId == null || !_recoveryReady || _recoveryFinished || _disposed || (!(manual && _draftSavedExplicitly) && !_autoSaveEligible())) return false;
    _firstSavedAt ??= DateTime.now().toUtc().toIso8601String();
    final data = _recoverySnapshot(), images = List<String>.of(_imagePaths);
    final signature = jsonEncode([data, images]);
    try {
      await _recoveryStore.write(userId, widget.existingProperty?.id, data, images);
      if (_draftSavedExplicitly && widget.existingProperty == null) await _recoveryStore.pinExplicitSave(userId);
      _lastRecoverySignature = signature;
      if (mounted && !_recoveryFinished && !_disposed) super.setState(() { _recoverySaved = true; _recoveryFailed = false; });
      return true;
    } catch (_) { if (mounted && !_disposed) super.setState(() { _recoverySaved=false;_recoveryFailed=true; });return false; }
  }

  Future<void> _saveRecovery({bool retryFailed = false, bool manual = false}) async {
    if (!_recoveryReady || _recoveryFinished || !_sessionValid || _disposed || _recoveryUserId==null || _descriptionCapture.active) return;
    if (!manual && _savingListing) return;
    // Saving explicitly confirms the text the advertiser can see and edit.
    if (manual) _unconfirmedVoiceDescription = null;
    // A scheduled timer may fire after fields were removed. Every automatic
    // write uses current progress, including previously saved drafts.
    if (!manual && !_autoSaveEligible()) return;
    final signature=jsonEncode([_recoverySnapshot(),_imagePaths]);
    if (signature==_lastRecoverySignature && _accountSaved) return;
    if (retryFailed) _retryPhotoKeys.addAll(_photoKeys.where((key)=>_photoStates[key]=='failed'));
    await _writeLocalRecovery(manual: manual);
    if (!_sessionValid || _disposed || _recoveryFinished) return;
    final data=_recoverySnapshot();
    await _saveAccount(data,{for (final path in List<String>.of(_imagePaths)) _localPhotoKeys[path]!:path},manual:manual);
  }

  bool _autoSaveEligible() => DynamicPropertySchema.canBeginAutomaticSave(
      DynamicPropertySchema.draftProgress(_recoverySnapshot()));

  Future<void> _clearCurrentRecovery() async {
    final actor = _recoveryUserId;
    if (actor == null) return;
    final id = widget.existingProperty?.id;
    final current = await _recoveryStore.read(actor, id);
    if (current != null && (current['draft_key'] == _draftKey || id != null)) {
      await _recoveryStore.clear(actor, id);
    }
  }

  Future<void> _requestExit() async {
    if (_exitDialogOpen || _disposed) return;
    if (_reviewingCompleted && !_busy) { _returnToCompletion(); return; }
    if (!_hasUnsavedChanges && !_busy) { _leaveEditor();return; }
    _exitDialogOpen=true;
    final choice=await AppDialog.show<String>(context,title:'لديك تعديلات غير محفوظة',
      content:AppText(_localOnly
            ? 'يمكنك حفظ المدخلات والصور على هذا الجهاز وإكمالها لاحقًا. لا تُرفع تلقائيًا عند عودة الخدمة.'
            : 'يمكنك متابعة التعديل أو حفظ المسودة قبل الخروج. التجاهل يترك آخر حفظ مؤكد على الحساب.'),
      actions:[
        TextButton(key:const ValueKey('listing-exit-continue'),onPressed:()=>Navigator.pop(context,'continue'),child:const AppText('متابعة التعديل')),
        TextButton(key:const ValueKey('listing-exit-discard'),onPressed:_busy?null:()=>Navigator.pop(context,'discard'),child:const AppText('تجاهل التغييرات')),
        TextButton(key:const ValueKey('listing-exit-save'),onPressed:_busy?null:()=>Navigator.pop(context,'save'),child:const AppText('حفظ المسودة')),
      ]);
    if (!mounted) return;
    try {
      if (choice=='discard') {
        _recoveryTimer?.cancel();_pendingAccount=null;_recoveryFinished=true;
        for (final cancel in _photoCancels.values) { cancel.cancel('Discarded unsaved changes'); }
        await _clearCurrentRecovery();
        if (mounted) _leaveEditor();
      } else if (choice=='save') {
        if (_rejectInvalidEnteredSai(requireChoice: false)) return;
        _draftSavedExplicitly = true;
        // Save on exit is explicit; connectivity alone never starts uploading.
        _persistStarting = !_offline;
        try { await _saveRecovery(retryFailed:true,manual:true); }
        finally { _persistStarting = false; }
        if (!mounted) return;
        if ((_accountSaved || (_offline || _saiServerNeedsUpdate) && _recoverySaved) && !_recoveryFailed) { _leaveEditor(); }
        else { setState(()=>_stepError='لم يكتمل حفظ المسودة. بياناتك باقية هنا؛ أعد المحاولة أو تابع التعديل.'); }
      }
    } catch (_) { _recoveryFinished=false;if (mounted) setState(()=>_stepError='تعذر إتمام الخروج. بياناتك باقية هنا.'); }
    finally { _exitDialogOpen=false; }
  }

  void _leaveEditor() {
    setState(()=>_allowExit=true);
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      if (Navigator.of(context).canPop()) { Navigator.of(context).pop(); }
      else { context.go('/my-listings'); }
    });
  }

  Future<void> _restoreRecovery() async {
    if (_recoveryUserId == null) {
      try {
        final actor = await ref.read(authControllerProvider.future).timeout(const Duration(seconds:15));
        if (!mounted) return;
        _recoveryUserId = actor?.id;
      } catch (_) {}
    }
    if (!mounted) return;
    final userId = _recoveryUserId;
    if (userId == null) { _recoveryReady = true; super.setState(() {}); return; }
    Map<String,dynamic>? local = widget.localRecovery;
    // Account entry already reconciled the local checkpoint against its revision.
    if (local == null && !widget.startFresh && widget.accountDraft == null) {
      try { local=await _recoveryStore.read(userId, widget.existingProperty?.id).timeout(const Duration(seconds:8)); }
      catch (_) { _recoveryFailed=true; }
    }
    final useLocal=local!=null && (widget.accountDraft==null || local['draft_key']==widget.accountDraft!.key);
    final data = useLocal ? local : widget.accountDraft?.payload;
    if (!mounted) return;
    if (data != null) {
      final linkedId = widget.existingProperty?.id ?? widget.accountDraft?.propertyId;
      final payloadId = data['server_property_id'];
      if ((linkedId != null && payloadId is int && linkedId != payloadId) ||
          (widget.existingProperty != null && widget.accountDraft?.propertyId != null &&
           widget.existingProperty!.id != widget.accountDraft!.propertyId)) {
        throw StateError('المسودة لا تطابق الإعلان المرتبط. أعد فتح نسخته المحفوظة.');
      }
      if (useLocal && data['video_recovery'] is Map) {
        _localVideo = Map<String, dynamic>.from(data['video_recovery'] as Map);
      }
      _firstSavedAt ??= data['first_saved_at'] as String? ?? data['saved_at'] as String?;
      _offlinePrepared = _offlinePrepared || data['offline_prepared'] == true || _offline;
      _draftSavedExplicitly = _draftSavedExplicitly || !isAutomaticListingRecovery(data) || widget.accountDraft?.propertyId != null;
      if (widget.accountDraft == null && data['draft_key'] is String) _draftKey = data['draft_key'] as String;
      if (widget.accountDraft == null && data['server_revision'] is int) _draftRevision = data['server_revision'] as int;
      _checkpointKey=data['account_checkpoint_key'] as String? ?? data['checkpoint_key'] as String?;
      _checkpointSignature=data['account_checkpoint_signature'] as String?;
      _needsReconcile=useLocal && _draftRevision>0;
      _typeConfirmed = data['type_confirmed'] == true || ((data['editor_version'] as num? ?? 0) < 8); _purposeConfirmed = data['purpose_confirmed'] == true || ((data['editor_version'] as num? ?? 0) < 8);
      _completionOnly = data['completion_only'] == true;
      _reviewingCompleted = data['completion_reviewing'] == true && !_completionOnly;
      if (data['image_tokens'] is Map) _localPhotoKeys.addAll(Map<String,String>.from(data['image_tokens'] as Map));
      if (data['remote_images'] is Map) _remotePhotos.addAll(Map<String,String>.from(data['remote_images'] as Map));
      _removedPhotoKeys.addAll((data['removed_image_keys'] as List? ?? const []).whereType<String>());
      if (data['photo_states'] is Map) _photoStates.addAll(Map<String,String>.from(data['photo_states'] as Map));
      _photoOrder = (data['image_order'] as List? ?? const []).whereType<String>().toList();
      _unitsPerFloor = (data['units_per_floor'] as List? ?? const []).map((e) => e?.toString() ?? '').toList();
      _sameFloorUnits = data['same_floor_units'] == true && _unitsPerFloor.toSet().length <= 1;
      _unitsGeneration++;
      final fields = data['fields'];
      if (data['rental_conditions'] is List) _rentalConditions = (data['rental_conditions'] as List).whereType<Map>().map((e) => Map<String, dynamic>.from(e)).toList();
      _step = (data['step'] is int ? data['step'] as int : 0).clamp(0, 3).toInt();
      if (const ['sale', 'rent'].contains(data['purpose'])) _purpose = data['purpose'] as String;
      final savedCurrency = data['currency'];
      if (savedCurrency is String && (savedCurrency == 'YER_NEW' || RegExp(r'^[A-Z]{3}$').hasMatch(savedCurrency))) {
        _currency = savedCurrency;
      }
      if (_typeLabels.containsKey(data['type'])) _type = data['type'] as String;
      if (data['type'] == 'floor') _type = 'apartment';
      // The account draft's link is authoritative even when its payload omits
      // the optional legacy server_property_id. Ownership is checked on resolve.
      _wholeFloor = _type == 'apartment' && (linkedId != null || data['server_property_id'] is int) && (data['type'] == 'floor' || data['unit_occupies_entire_floor'] == true);
      _pendingWholeFloorType = _wholeFloor ? (data['type'] == 'floor' ? 'floor' : 'apartment') : null;
      if (propertyAreaUnitLabels.containsKey(data['area_unit'])) _areaUnit = data['area_unit'] as String;
      _tenureType = const ['freehold', 'waqf'].contains(data['tenure_type']) ? data['tenure_type'] as String : null;
      _parkingChoice = const ['yes', 'no'].contains(data['parking']) ? data['parking'] as String : null;
      _elevatorChoice = const ['yes', 'no'].contains(data['elevator']) ? data['elevator'] as String : null;
      _facade = propertyFacadeLabels.containsKey(data['facade']) ? data['facade'] as String : null;
      _latitude = (data['latitude'] as num?)?.toDouble(); _longitude = (data['longitude'] as num?)?.toDouble();
      _locationAccuracyMetres = (data['location_accuracy_m'] as num?)?.toDouble();
      _locationReducedAccuracy = data['location_reduced_accuracy'] is bool ? data['location_reduced_accuracy'] as bool : null;
      _locationMethod = const ['gps','manual'].contains(data['location_method']) ? data['location_method'] as String : 'unknown';
      if (data['location_context'] is Map) _addressContext = PropertyLocationAddress.fromJson(Map<String, dynamic>.from(data['location_context'] as Map));
      if (data['land_boundary'] is Map) _landBoundaryGeoJson = Map<String, dynamic>.from(data['land_boundary'] as Map);
      _replaceImages = data['replace_images'] == true;
      if (const ['excludes_sai', 'includes_sai'].contains(data['price_display_mode'])) _priceDisplayMode = data['price_display_mode'] as String;
      _imagePaths = (data['image_paths'] as List? ?? const []).whereType<String>().toList();
      for (final key in _photoKeys) {
        if (_remotePhotos.containsKey(key)) { _photoStates[key]='complete'; }
        else if (_photoStates[key]=='uploading' || _photoStates[key]=='processing') { _photoStates[key]='queued'; }
      }
      final serverId = data['server_property_id'];
      if (widget.existingProperty == null && serverId is int && serverId > 0) {
        _recoveredServerId = widget.accountDraft?.propertyId ?? serverId;
      }
      if (const ['percentage', 'fixed'].contains(data['sai_amount_type'])) {
        _saiAmountType = data['sai_amount_type'] as String;
      } else if (data['sai_touched'] == true && fields is Map && (fields['broker_sai_rate_percent']?.toString().trim().isNotEmpty ?? false)) {
        _saiAmountType = 'percentage';
      }
      final saiField = _saiAmountType == 'fixed' ? 'fixed_sai_amount' : 'broker_sai_rate_percent';
      _hasRecoveredSai = data['sai_touched'] == true && fields is Map && (fields[saiField]?.toString().trim().isNotEmpty ?? false);
      _saiTouched = data['sai_touched'] == true;
      if (_saiTouched) _confirmedSaiBasis = null;
      if (_hasRecoveredSai) _saiAccepted = data['sai_terms_accepted'] == true;

      if (fields is Map) {
        for (final entry in _recoveryFields.entries) {
          if (const ['broker_sai_rate_percent', 'fixed_sai_amount'].contains(entry.key) && data['sai_touched'] != true) continue;
          final text = fields[entry.key];
          if (text is String) {
            const numericEntry = {'price', 'monthly_rent', 'broker_sai_rate_percent', 'fixed_sai_amount', 'phone', 'whatsapp'};
            entry.value.text = numericEntry.contains(entry.key) ? latinNumericText(text) : text;
          }
        }
        _readCategoryChoices(fields);
        _editedCategoryFields.addAll(CategoryPropertyFacts.keys.where(fields.containsKey));
      }
      if (data['sai_policy_version'] == 2 && data['sai_choice_confirmed'] == true &&
          data['sai_choice_basis'] is String && data['sai_choice_basis'] == _currentSaiBasis) {
        _confirmedSaiBasis = _currentSaiBasis;
      }
      if (_hasRecoveredSai && !_hasConfirmedSaiChoice) {
        _saiAmount.clear();
        _saiRate.clear();
      }
      if ((data['editor_version'] as num? ?? 0) < 11 && _neighborhood.text.isEmpty && _district.text.isNotEmpty) {
        _neighborhood.text = _district.text; _district.clear();
      }
      if (_purpose == 'rent' && data['rental_conditions'] is! List) {
        _rentalConditions = [
          if (int.tryParse(_advanceMonths.text) case final int months when months > 0) {'kind': 'advance', 'months': months},
          if (int.tryParse(_rentalTermMonths.text) case final int months when months > 0) {'kind': 'duration', 'months': months},
        ];
      }

      _recoverySaved = true;
    }
    if (_recoveredServerId!=null&& !_localOnly) await _resolveRecoveredDraft();
    if (!mounted || !_sessionValid) return;
    _reconcileRecoveredWholeFloor();
    _clearHiddenFields();
    if (_completionOnly) _completionFields = _missingFields();
    _recoveryReady = true;
    _lastRecoverySignature = jsonEncode([_recoverySnapshot(), _imagePaths]);
    _initialEditSignature=useLocal ? '' : _editSignature;
    super.setState(() {});
  }

  Future<bool> _resolveRecoveredDraft() async {
    if (_recoveredServerId == null || _workingDraft != null) return true;
    final requestedId = _recoveredServerId!;
    if (!_entryActorCurrent) return false;
    try {
      final existing = await ref.read(propertyRepositoryProvider).details(requestedId);
      if (!_entryActorCurrent || requestedId != _recoveredServerId || existing.id != requestedId) return false;
      setState(() {
        _workingDraft = existing;
        _reconcileRecoveredWholeFloor();
        _loadCategoryFacts(existing.categoryFacts, preserve: _editedCategoryFields);
      });
      await _refreshSai(existing.id);
      return true;
    } catch (error) { if (_entryActorCurrent) _message(friendlyApiError(error)); return false; }
  }

  PropertyDetails? get _existing => _workingDraft ?? widget.existingProperty;
  bool get _startedAsEditing => widget.existingProperty != null;
  bool get _isEditing => _existing != null;
  bool get _isCorrection => _existing?.reviewStatus == 'returned_for_correction';
  String get _submitLabel => _isCorrection ? 'إعادة الإرسال للمراجعة' : 'نشر الإعلان';
  String? get _correctionSaveLabel => _isCorrection ? 'حفظ التعديلات' : null;
  String? get _currentSaiBasis => listingSaiBasis(_purpose, _currency, _effectivePrice);
  bool get _hasConfirmedSaiChoice => _confirmedSaiBasis != null && _confirmedSaiBasis == _currentSaiBasis;
  bool get _isSaiReady => _inlineSaiValidation == null;
  bool get _preservesHistoricalSai => _historicalSai != null &&
      _historicalSai!.purpose == _purpose && !_saiTouched && !_hasRecoveredSai &&
      _existing != null && _currentSaiBasis != null &&
      _currentSaiBasis == listingSaiBasis(_existing!.purpose, _existing!.currency, _existing!.saiCalculationBasis);
  PropertySaiManagement? get _displayedSaiPolicy {
    if (_saiServerNeedsUpdate) return null;
    return _preservesHistoricalSai ? _historicalSai : _saiPolicy;
  }
  double get _enteredSaiRate => parseSaiNumber(_saiRate.text) ?? double.nan;
  double get _enteredSaiAmount => parseSaiNumber(_saiAmount.text) ?? double.nan;
  bool get _fixedSai => _saiAmountType == 'fixed' && _displayedSaiPolicy?.hasHistoricalFixedTerms != true;
  double get _activeSaiValue => _fixedSai ? _enteredSaiAmount : _enteredSaiRate;
  String get _activeSaiInput {
    final policy = _displayedSaiPolicy;
    if (_preservesHistoricalSai && policy?.hasHistoricalFixedTerms == true) {
      return policy?.effectiveFixedRate?.toString() ?? '';
    }
    return _fixedSai ? _saiAmount.text : _saiRate.text;
  }
  String? get _saiInputError {
    if (!_preservesHistoricalSai && (!_hasConfirmedSaiChoice ||
        !listingSaiChoices(_purpose, _fixedSai, _effectivePrice, _displayedSaiPolicy?.brokerMaxRatePercent).contains(_activeSaiValue))) {
      return 'اختر السعي من القائمة بناءً على السعر والعملة الحاليين.';
    }
    return validatePropertySaiInput(
    purpose: _purpose, fixed: _fixedSai, value: _activeSaiInput, basis: _effectivePrice,
    policyMaximumPercent: _displayedSaiPolicy?.brokerMaxRatePercent, currency: _currency,
    zeroFallbackRate: _preservesHistoricalSai ? _displayedSaiPolicy?.effectiveFixedRate : listingSaiFallbackRate(_purpose),
    );
  }
  String? get _inlineSaiValidation {
    if (_saiServerNeedsUpdate || _displayedSaiPolicy == null) {
      return _saiPolicyError ?? 'تعذر تحميل سياسة السعي. أعد تحميلها قبل الإرسال.';
    }
    if (_isEditing && !_existingSaiLoaded && !_saiTouched && !_hasRecoveredSai) return 'انتظر تحميل السعي الحالي أو حدد النسبة بنفسك.';
    return _saiInputError;
  }

  bool _rejectInvalidEnteredSai({bool requireChoice = true}) {
    if (!requireChoice && !_hasConfirmedSaiChoice) return false;
    if (_saiInputError == null) return false;
    if (_completionOnly || _step != 3) _showFullStep(3);
    setState(() { _stepError = null; _showSaiError = true; });
    return true;
  }

  void _setSaiMode(String mode) {
    if (mode == _saiAmountType && !_preservesHistoricalSai) return;
    setState(() {
      _saiAmountType = mode;
      _clearSaiChoice();
    });
  }

  void _clearSaiChoice() {
    _saiTouched = true;
    _hasRecoveredSai = false;
    _saiAccepted = false;
    _confirmedSaiBasis = null;
    _saiRate.clear();
    _saiAmount.clear();
    _stepError = null;
    _showSaiError = false;
  }

  void _confirmSaiChoice() {
    setState(() {
      _saiTouched = true;
      _confirmedSaiBasis = _currentSaiBasis;
      _saiAccepted = false;
      _stepError = null;
      _showSaiError = false;
    });
  }

  String get _saiDisplayText {
    final policy = _displayedSaiPolicy;
    if (policy == null) return 'سياسة السعي غير محملة';
    if (_fixedSai && _enteredSaiAmount.isFinite && _enteredSaiAmount > 0) {
      return 'السعي ${formatMoneyAmount(_enteredSaiAmount, englishDigits: true)} ${currencyLabel(_currency)}';
    }
    final rate = policy.hasHistoricalFixedTerms || _activeSaiValue == 0
        ? (_preservesHistoricalSai ? policy.effectiveFixedRate : listingSaiFallbackRate(_purpose)) : _enteredSaiRate;
    final label = _activeSaiValue == 0 && !_preservesHistoricalSai
        ? 'مستحق المنصة' : 'السعي';
    return '$label ${rate == null ? '—' : formatMoneyAmount(rate, englishDigits: true)}%';
  }
  Map<String, dynamic> get _schemaContext => {'type': _type, 'purpose': _purpose, 'unit_occupies_entire_floor': _wholeFloor, 'sai_amount_type': _saiAmountType};
  bool _applies(String key) => DynamicPropertySchema.applies(key, _schemaContext);
  bool get _requiresSaleTenure => _applies('tenure_type');
  bool get _requiresResidential => _applies('bedrooms');
  bool get _supportsFacade => _applies('building_facade');
  bool get _requiresStructure => _applies('has_parking');
  bool get _supportsElevator => _applies('has_elevator');
  bool get _isUnitType => _applies('unit_number') || _applies('floor_number');
  bool get _unitNeedsFloor => _applies('floor_number');
  bool? get _parkingValue =>
      _parkingChoice == null ? null : _parkingChoice == 'yes';
  bool get _isRentalApartment => _type == 'apartment' && _purpose == 'rent';

  double? get _effectivePrice {
    if (_purpose == 'rent') {
      final monthly = parseSaiNumber(_monthlyRent.text.trim());
      return monthly != null && monthly > 0 ? monthly : null;
    }
    return parseSaiNumber(_price.text.trim());
  }

  String get _priceSummaryText {
    if (_purpose == 'rent') {
      final monthly = _monthlyRent.text.trim();
      return monthly.isEmpty
          ? '—'
          : '$monthly ${currencyLabel(_currency)} شهرياً';
    }
    return '${_price.text.trim()} ${currencyLabel(_currency)}';
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.inactive || state == AppLifecycleState.paused) {
      _recoveryTimer?.cancel();
      unawaited(_saveRecovery());
    }
  }

  bool get _entryActorCurrent => mounted && _sessionValid && _recoveryUserId != null &&
    ref.read(authControllerProvider).asData?.value?.id == _recoveryUserId;

  bool get _prepareAssistantOnOpen => widget.startWithAssistant && !widget.resumeSavedProgress;

  Future<void> _openRecoveredEditor() async {
    if (_recoveryLoading || !mounted || !_sessionValid) return;
    _recoveryLoading = true;
    if (_recoveryLoadError) {
      setState(() {
        _recoveryLoadError = false;
        _initialAssistantPending = _prepareAssistantOnOpen;
      });
    }
    try {
      await _restoreRecovery();
      if (!_entryActorCurrent) {
        if (mounted && _sessionValid) setState(() => _sessionValid = false);
        return;
      }
      if (_prepareAssistantOnOpen) {
        unawaited(_loadSaiPolicy());
        WidgetsBinding.instance.addPostFrameCallback((_) {
          if (!_entryActorCurrent) return;
          unawaited(() async {
            try { await _assist(prepareDraft: true); }
            finally { if (mounted) setState(() => _initialAssistantPending = false); }
          }());
        });
      } else { await _loadSaiPolicy(); }
      try {
        final policy = await ref.read(propertyRepositoryProvider).listingContactPolicy();
        if (_entryActorCurrent) setState(() => _contactPolicy = policy);
      } catch (_) {}
    } catch (_) {
      // A malformed or unavailable recovery remains stored. Never enter an
      // empty editor or write a replacement snapshot after a failed restore.
      if (mounted && _sessionValid &&
          ref.read(authControllerProvider).asData?.value?.id == _recoveryUserId) {
        setState(() { _recoveryLoadError = true; _initialAssistantPending = false; });
      }
    } finally { _recoveryLoading = false; }
  }

  @override
  void initState() {
    super.initState();
    _offlineState = const [OfflineConnection.offline, OfflineConnection.unavailable]
        .contains(ref.read(offlineConnectionProvider));
    _offlinePrepared = _offline;
    ref.listenManual(offlineConnectionProvider, (_, next) {
      _offlineState = const [OfflineConnection.offline, OfflineConnection.unavailable].contains(next);
      if (_offline && mounted && _sessionValid) {
        _offlinePrepared = true;
        _pendingAccount = null;
        if (_draftRevision > 0) _needsReconcile = true;
        for (final cancel in _photoCancels.values) {
          cancel.cancel('Connectivity lost; retained locally');
        }
        if (_recoveryReady) unawaited(_writeLocalRecovery());
        super.setState(() {});
      }
    });
    _initialAssistantPending = _prepareAssistantOnOpen;
    WidgetsBinding.instance.addObserver(this);
    _descriptionCapture = VoiceCaptureController(ref.read(voiceInputProvider))..addListener(_descriptionVoiceChanged);
    _price.addListener(_onPriceChanged);
    _monthlyRent.addListener(_onPriceChanged);
    _advanceMonths.addListener(_onPriceChanged);
    _recoveryStore = ref.read(listingRecoveryStoreProvider);
    _accountRepository = ref.read(listingAccountDraftRepositoryProvider);
    _draftKey = widget.accountDraft?.key ?? newListingDraftKey();
    if (widget.accountDraft != null) _adoptAccountDraft(widget.accountDraft!);
    _typeConfirmed = widget.existingProperty != null; _purposeConfirmed = widget.existingProperty != null;
    final initialActor = ref.read(authControllerProvider).asData?.value;
    _recoveryUserId = initialActor?.id;
    Future.microtask(_openRecoveredEditor);
    for (final controller in _recoveryFields.values) {
      controller.addListener(controller == _description ? _descriptionChanged : _scheduleRecovery);
    }
    final property = _existing;
    if (property == null) return;

    _purpose = property.purpose;
    _currency = property.currency.toUpperCase();
    _type = property.type == 'floor' ? 'apartment' : property.type;
    _wholeFloor = _type == 'apartment' && property.unitOccupiesEntireFloor;
    _tenureType = property.tenureType;
    _title.text = property.title;
    _description.text = property.description ?? '';
    _price.text = formatMoneyAmount(property.editablePrice, englishDigits: true).replaceAll(',', '');
    _monthlyRent.text = property.monthlyRent == null ? '' : formatMoneyAmount(property.monthlyRent!, englishDigits: true).replaceAll(',', '');
    _rentalConditions = property.rentalConditions.map((e) => Map<String, dynamic>.from(e)).toList();
    if (_purpose == 'rent' && _rentalConditions.isEmpty) {
      if (property.advanceMonths != null) _rentalConditions.add({'kind': 'advance', 'months': property.advanceMonths});
      if (property.rentalTermMonths != null) _rentalConditions.add({'kind': 'duration', 'months': property.rentalTermMonths});
    }
    _rentalTermMonths.text = property.rentalTermMonths?.toString() ?? '';
    _advanceMonths.text = property.advanceMonths?.toString() ?? '';
    _priceDisplayMode = property.priceDisplayMode ?? 'excludes_sai';
    _area.text = property.areaValue != null
        ? formatPropertyAreaValue(property.areaValue!)
        : property.areaM2?.toString() ?? '';
    _areaUnit = property.areaUnit ?? 'sqm';
    _floorsCount.text = property.floorsCount?.toString() ?? '';
    _unitsPerFloor = property.unitsPerFloor.map((e) => e.toString()).toList();
    _sameFloorUnits = _unitsPerFloor.isNotEmpty && _unitsPerFloor.toSet().length == 1;
    _shopOpenings.text = property.shopOpenings?.toString() ?? '';
    _bedrooms.text = property.bedrooms?.toString() ?? '';
    _bathrooms.text = property.bathrooms?.toString() ?? '';
    _parkingChoice = property.hasParking == null
        ? null
        : property.hasParking!
            ? 'yes'
            : 'no';
    _facade = property.buildingFacade;
    _elevatorChoice = property.hasElevator == null ? null : property.hasElevator! ? 'yes' : 'no';
    _loadCategoryFacts(property.categoryFacts);
    final address = PropertyLocationAddress.fromStoredAddress(property.address);
    _governorate.text = address.governorate ?? '';
    _city.text = address.city ?? '';
    _district.text = address.legacyMixedArea ? '' : address.district ?? '';
    _neighborhood.text = address.neighborhood ?? (address.legacyMixedArea ? address.district : null) ?? '';
    _street.text = address.street ?? '';
    _latitude = property.hasValidLocation ? property.latitude : null;
    _longitude = property.hasValidLocation ? property.longitude : null;
    _buildingReference.text = property.buildingReference ?? '';
    _unitNumber.text = property.unitNumber ?? '';
    _floorNumber.text = property.floorNumber ?? '';

    _landBoundaryGeoJson = property.landBoundaryGeoJson;
    _phone.text = ListingContactPolicy.normalize(property.contactPhone ?? '');
    _whatsapp.text = ListingContactPolicy.normalize(property.contactWhatsapp ?? '');
    unawaited(_refreshSai(property.id));
  }

  @override
  void dispose() {
    _cancelDescriptionVoice();
    _descriptionCapture.removeListener(_descriptionVoiceChanged); _descriptionCapture.dispose();
    _editorScroll.dispose();
    WidgetsBinding.instance.removeObserver(this);
    _price.removeListener(_onPriceChanged);
    _monthlyRent.removeListener(_onPriceChanged);
    _advanceMonths.removeListener(_onPriceChanged);
    _recoveryTimer?.cancel();
    final eligible = _autoSaveEligible();
    final snapshot=_recoverySnapshot(), paths=List<String>.of(_imagePaths), userId=_recoveryUserId;
    final temporary=paths.where((path)=>!ListingRecoveryStore.isSavedMedia(path));
    _disposed=true;_pendingAccount=null;
    for (final cancel in _photoCancels.values) { cancel.cancel('Editor closed'); }
    // Never delete the only remaining copy if the durable device write failed.
    final backup=!_recoveryFinished && _recoveryReady && userId!=null && eligible && (_hasUnsavedChanges || _recoverySaved)
      ? _recoveryStore.write(userId,widget.existingProperty?.id,snapshot,paths) : Future<void>.value();
    unawaited(backup.then((_)=>_mediaPicker.clearTemporaryFiles(temporary)).catchError((_) {}));
    for (final controller in <TextEditingController>[
      _saiRate,
      _saiAmount,
      _title,
      _description,
      _assistantBrief,
      _price,
      _monthlyRent,
      _rentalTermMonths,
      _advanceMonths,
      _area,
      _floorsCount,
      _shopOpenings,
      _bedrooms,
      _bathrooms,
      _governorate,
      _city,
      _district,
      _neighborhood,
      _street,
      _buildingReference,
      _unitNumber,
      _floorNumber,
      ..._categoryNumbers.values,
      _phone,
      _whatsapp,
    ]) {
      controller.removeListener(controller == _description ? _descriptionChanged : _scheduleRecovery);
      controller.dispose();
    }
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(authControllerProvider,(previous,next) {
      final actor=next.asData;
      if (_recoveryUserId==null || actor?.value?.id==_recoveryUserId || !_sessionValid) return;
      _cancelDescriptionVoice();
      if (_autoSaveEligible()) unawaited(_writeLocalRecovery());
      _pendingAccount=null;
      for (final cancel in _photoCancels.values) { cancel.cancel('Account changed'); }
      super.setState(()=>_sessionValid=false);
      final sheet = _assistantSheetContext;
      if (sheet != null) {
        WidgetsBinding.instance.addPostFrameCallback((_) {
          if (sheet.mounted && ModalRoute.of(sheet)?.isCurrent == true) Navigator.of(sheet).pop();
        });
      }
    });
    final stepError = _stepError ?? (_showSaiError ? _saiInputError : null);
    final correctionReason = _isCorrection ? _existing?.lastReviewReason : null;
    String? recoveryMessage;
    if (_recoveryUserId != null) {
      if (_recoveryFailed) {
        recoveryMessage = 'تعذر حفظ نسخة الجهاز. مدخلاتك باقية هنا؛ أعد المحاولة قبل الخروج.';
      } else if (_accountConflict) {
        recoveryMessage = 'تعارضت المسودة مع النسخة المحفوظة على الحساب. افتح أحدث نسخة قبل المتابعة.';
      } else if (_localOnly) {
        recoveryMessage = _recoverySaved
            ? 'مدخلاتك وصورك محفوظة على الجهاز. عند توفر الخدمة اضغط الحفظ أو الإرسال لرفعها.'
            : 'تُحفظ المدخلات على الجهاز؛ الرفع يتطلب توفر الخدمة وضغطة منك.';
      } else if (_draftPolicy != null) {
        recoveryMessage = 'راجع شروط النشر لاستكمال الحفظ في الحساب.${_recoverySaved ? ' تقدمك محفوظ على الجهاز.' : ''}';
      } else if (_accountError != null) {
        recoveryMessage = '$_accountError${_recoverySaved ? ' تقدمك محفوظ على الجهاز.' : ''}';
      } else if (_accountSyncing) {
        recoveryMessage = 'جارٍ حفظ المسودة في الحساب…';
      } else if (_accountSaved) {
        recoveryMessage = 'حُفظت المسودة في الحساب.';
      }
    }

    return AppDirectionality(

      child: PopScope<Object?>(canPop:_allowExit || !_sessionValid || (!_reviewingCompleted && !_hasUnsavedChanges && !_busy),
        onPopInvokedWithResult:(didPop,result) { if (!didPop) unawaited(_requestExit()); },
      child: Scaffold(
        appBar: AppAppBar(
          title: _isEditing ? 'تعديل الإعلان' : 'إضافة عقار',
          actions: [if (!_initialAssistantPending && !_recoveryLoadError) IconButton(key: const ValueKey('listing-completion'), tooltip: 'نواقص الإعلان',
            onPressed: _busy || !_sessionValid || _descriptionCapture.active ? null : _reviewCompletion, icon: const EbrokerIcon(Icons.fact_check_outlined)),
            if (!_initialAssistantPending && !_recoveryLoadError && !_completionOnly) Center(child: Padding(padding: const EdgeInsetsDirectional.only(end: 16),
            child: EbrokerText('${_step + 1}/4', size: 16, weight: FontWeight.w600,
              color: Theme.of(context).colorScheme.primary)))],
        ),
        bottomNavigationBar: _recoveryLoadError || _initialAssistantPending || !_recoveryReady || !_sessionValid ? null : _completionOnly ? _completionActions() : _actions(),
        body: SafeArea(
          bottom: false,
          child: !_sessionValid ? const Center(child:AppText('تغيّر الحساب. عُد وافتح مسودات الحساب الحالي.'))
            : _recoveryLoadError ? Center(key: const ValueKey('listing-recovery-load-error'), child: Padding(
              padding: const EdgeInsets.all(24), child: Column(mainAxisSize: MainAxisSize.min, children: [
                const AppText('تعذر فتح المسودة بأمان. لم نغيّرها؛ أعد المحاولة أو ارجع.'),
                TextButton(key: const ValueKey('listing-recovery-retry'), onPressed: () => unawaited(_openRecoveredEditor()), child: const AppText('إعادة المحاولة')),
                TextButton(key: const ValueKey('listing-recovery-back'), onPressed: _leaveEditor, child: const AppText('رجوع')),
              ])))
            : _initialAssistantPending || !_recoveryReady ? const AppLoadingState() : Column(
            children: [
              if (recoveryMessage != null)
                Padding(
                  padding: const EdgeInsetsDirectional.fromSTEB(16, 6, 16, 0),
                  child: Text(recoveryMessage, style: Theme.of(context).textTheme.bodySmall),
                ),
              if (_draftPolicy != null)
                TextButton(onPressed: _busy || _accountSyncing || _reviewingDraftPolicy ? null : _reviewDraftPolicy, child: const AppText('مراجعة الشروط'))
              else if (_accountError != null && !_accountConflict)
                TextButton(onPressed: _busy || _accountSyncing ? null : ()=>_saveRecovery(retryFailed:true,manual:true), child: const AppText('إعادة محاولة الحفظ')),
              if (correctionReason != null &&
                  correctionReason.trim().isNotEmpty)
                Padding(
                  padding: const EdgeInsetsDirectional.fromSTEB(
                    AppLayout.compactPageGutter,
                    AppSpacing.s8,
                    AppLayout.compactPageGutter,
                    0,
                  ),
                  child: AppInlineMessage(
                    title: 'مطلوب تصحيح قبل إعادة الإرسال',
                    message: correctionReason,
                    tone: AppStatusTone.warning,
                  ),
                ),
              Expanded(
                child: SingleChildScrollView(
                  controller: _editorScroll,
                  padding: const EdgeInsetsDirectional.fromSTEB(
                    AppLayout.compactPageGutter,
                    AppSpacing.s8,
                    AppLayout.compactPageGutter,
                    AppSpacing.s24,
                  ),
                  child: AnimatedSwitcher(
                    duration: AppMotion.fast,
                    child: KeyedSubtree(
                      key: ValueKey<int>(_step),
                      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                        if (_serverValidation.isNotEmpty) _validationSummary(),
                        _buildStep(),
                      ]),
                    ),
                  ),
                ),
              ),
              if (stepError != null) Padding(padding: const EdgeInsets.fromLTRB(20, 8, 20, 8),
                child: Semantics(liveRegion: true, child: Text(stepError, style: TextStyle(color: Theme.of(context).colorScheme.error)))),
            ],
          ),
        ),
      ),
      ),
    );
  }

  Widget _buildStep() => _completionOnly ? _completionStep() : switch (_step) {
        0 => _basicsStep(),
        1 => _locationStep(),
        2 => _specificationsStep(),
        _ => _priceStep(),
      };

  Widget _basicsStep() {
    final extraCategoryHeight = (MediaQuery.textScalerOf(context).scale(12.rf(context)) - 12.rf(context))
        .clamp(0.0, double.infinity).toDouble() * 1.3;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        const AppSectionHeader(
          title: 'نوع الإعلان والعقار',
          subtitle: 'اختر الغرض والنوع واكتب عنوانًا واضحًا.',
        ),
        const SizedBox(height: AppSpacing.s16),
        _validationField('purpose', EbrokerSegmentedButton<String>(
          segments: const [
            ButtonSegment(value: 'sale', label: AppText('للبيع')),
            ButtonSegment(value: 'rent', label: AppText('للإيجار')),
          ],
          selected: {_purpose},
          onSelectionChanged: _busy
              ? null
              : (values) => setState(() {
                    _changePurpose(values.first); _purposeConfirmed = true;
                    _saiAccepted = false;
                    unawaited(_loadSaiPolicy());
                    if (!_requiresSaleTenure) _tenureType = null;
                  }),
        )),
        const SizedBox(height: AppSpacing.s16),
        _validationField('type', GridView(
          shrinkWrap: true,
          physics: const NeverScrollableScrollPhysics(),
          gridDelegate: SliverGridDelegateWithFixedCrossAxisCount(
            crossAxisCount: 3, crossAxisSpacing: 12, mainAxisSpacing: 12,
            mainAxisExtent: 85.rh(context) + extraCategoryHeight),
          children: _typeLabels.entries
              .map(
                (entry) => EbrokerWizardCategoryCard(
                  label: entry.value,
                  icon: switch (entry.key) {
                    'house' || 'villa' => 'home',
                    'land' || 'farm' => 'propertymap',
                    'shop' => 'bank',
                    _ => 'properties',
                  },
                  selected: _type == entry.key,
                  onTap: _busy
                      ? null
                      : () async {
                        if (!await _confirmListingTypeChange(entry.key)) return;
                        setState(() {
                            _applyListingType(entry.key);
                            if (!_supportsElevator) _elevatorChoice = null;

                            if (!_requiresSaleTenure) _tenureType = null;
                            if (!_requiresResidential) {
                              _bedrooms.clear();
                              _bathrooms.clear();
                            }
                            if (!_requiresStructure) {
                              _parkingChoice = null;
                              _facade = null;
                            }
                            if (!_isUnitType) {
                              _buildingReference.clear();
                              _unitNumber.clear();
                              _floorNumber.clear();
                            }
                            if (_type != 'land') {
                              _landBoundaryGeoJson = null;
                            }
                        });
                      },
                ),
              )
              .toList(growable: false),
        )),
        if (_requiresSaleTenure) ...[
          const SizedBox(height: AppSpacing.s16),
          _editorSelectField<String>(field: 'tenure_type',
            value: _tenureType,
            decoration: (const InputDecoration(labelText: 'نوع الملكية')).localized(context),
            items: const [
              DropdownMenuItem(value: 'freehold', child: AppText('حر')),
              DropdownMenuItem(value: 'waqf', child: AppText('وقف')),
            ],
            onChanged:
                _busy ? null : (value) => setState(() => _tenureType = value),
          ),
        ],
        const SizedBox(height: AppSpacing.s16),
        _editorTextField(
          controller: _title,
          label: 'عنوان الإعلان',
          hint: 'مثال: شقة واسعة في حي حدة',
          enabled: !_busy,
        ),
        const SizedBox(height: AppSpacing.s12),
      ],
    );
  }

  Widget _locationCard() {
    final hasLocation = _hasLocation;
    final selectEnabled = !_busy && !_resolvingLocation && !_selectingLocation;
    final latitude = _latitude;
    final longitude = _longitude;
    final attribution = _addressContext.attribution.trim();
    return _validationField('location', AppSurface(
      key: const ValueKey('listing-location-status'),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Row(children: [
          EbrokerIcon(hasLocation ? Icons.check_circle_outline : Icons.location_on_outlined,
            color: Theme.of(context).colorScheme.primary),
          const SizedBox(width: 10),
          Expanded(child: AppText(hasLocation ? 'تم تحديد موقع العقار على الخريطة' : 'حدد نقطة العقار أولًا',
            style: Theme.of(context).textTheme.titleSmall)),
        ]),
        const SizedBox(height: 8),
        if (hasLocation && latitude != null && longitude != null) ...[
          PropertyLocationPreview(
            key: const ValueKey('listing-location-preview'),
            latitude: latitude,
            longitude: longitude,
            onOpen: () => Navigator.of(context).push<void>(MaterialPageRoute<void>(
              builder: (_) => PropertyLocationScreen(latitude: latitude, longitude: longitude),
            )),
          ),
          if (attribution.isNotEmpty)
            Text(attribution, style: Theme.of(context).textTheme.bodySmall),
        ] else
          const AppText('استخدم موقعك الحالي أو حدد النقطة يدويًا على الخريطة ثم أكدها. بعدها يمكنك تصحيح العنوان.'),
        const SizedBox(height: 12),
        AppButton(key: const ValueKey('listing-select-location'),
          label: hasLocation ? 'تعديل الموقع على الخريطة' : 'تحديد الموقع على الخريطة',
          icon: Icons.map_outlined, style: hasLocation ? AppButtonStyle.tonal : AppButtonStyle.filled,
          onPressed: selectEnabled ? _selectOnMap : null, expand: true),
        const SizedBox(height: 8),
        TextButton.icon(key: const ValueKey('listing-current-location'),
          onPressed: selectEnabled ? () => _selectLocation(useCurrent: true) : null,
          icon: const Icon(Icons.my_location, size: 19), label: const AppText('تحديد موقعي الحالي')),
        if (_selectingLocation) const LinearProgressIndicator(),
        if (_locationError != null) Text(_locationError!, style: Theme.of(context).textTheme.bodySmall),
        if (hasLocation && _completionOnly) TextButton(onPressed: () => _showFullStep(1), child: const AppText('تصحيح العنوان النصي')),
      ]),
    ));
  }

  Widget _locationStep() {
    final hasLocation = _hasLocation;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        const AppSectionHeader(title: 'موقع العقار',
          subtitle: 'ثبّت الموقع مرة واحدة، وسيبقى محفوظًا مع المسودة.'),
        const SizedBox(height: AppSpacing.s12),
        _locationCard(),
        if (_resolvingLocation) ...[
          const SizedBox(height: AppSpacing.s12),
          const LinearProgressIndicator(),
        ],
        const SizedBox(height: AppSpacing.s16),
        _editorTextField(controller: _governorate, label: 'المحافظة', enabled: !_busy && hasLocation),
        const SizedBox(height: AppSpacing.s12),
        _editorTextField(controller: _city, label: 'المدينة', enabled: !_busy && hasLocation),
        const SizedBox(height: AppSpacing.s12),
        _editorTextField(controller: _district, label: 'المديرية', enabled: !_busy && hasLocation),
        const SizedBox(height: AppSpacing.s12),
        _editorTextField(controller: _neighborhood, label: 'الحي', enabled: !_busy && hasLocation),
        const SizedBox(height: AppSpacing.s12),
        _editorTextField(controller: _street, label: 'الشارع', enabled: !_busy && hasLocation),
        _validationField('address', const SizedBox.shrink()),
        if (hasLocation) ...[
          const SizedBox(height: 8),
          TextButton.icon(key: const ValueKey('listing-nearby-landmarks'), onPressed: _busy || _landmarksBusy || _resolvingLocation ? null : _suggestLandmarks,
            icon: const Icon(Icons.near_me_outlined, size: 19), label: AppText(_landmarksBusy ? 'نجلب المعالم المسجلة…' : 'اقتراح وصف بمعلم قريب (اختياري)')),
        ],
        if (_type == 'land' && hasLocation) ...[
          const SizedBox(height: AppSpacing.s16),
          AppInlineMessage(
            title: _landBoundaryGeoJson == null
                ? 'حدود الأرض غير محددة'
                : 'تم تحديد حدود الأرض',
            message: _landBoundaryGeoJson == null
                ? 'ارسم زوايا الأرض حتى لا يعتمد منع التكرار على الدبوس فقط.'
                : 'سيستخدم النظام حدود القطعة والمساحة معاً لمنع تكرارها.',
            tone: _landBoundaryGeoJson == null
                ? AppStatusTone.warning
                : AppStatusTone.success,
          ),
          const SizedBox(height: AppSpacing.s8),
          _validationField('land_boundary_geojson', AppButton(
            label: _landBoundaryGeoJson == null
                ? 'رسم حدود الأرض'
                : 'تعديل حدود الأرض',
            icon: Icons.polyline_outlined,
            style: AppButtonStyle.tonal,
            onPressed: _busy ? null : _pickLandBoundary,
            expand: true,
          )),
        ],
        const SizedBox(height: 24),
      ],
    );
  }

  void _readCategoryChoices(Map<dynamic, dynamic> fields) {
    final choices = <String, dynamic>{
      for (final key in CategoryPropertyFacts.choiceKeys) key: fields[key],
    };
    _loadCategoryFacts(
      CategoryPropertyFacts.fromJson(choices),
      preserve: {
        ..._categoryNumbers.keys,
        for (final key in CategoryPropertyFacts.choiceKeys)
          if (!fields.containsKey(key)) key,
      },
    );
  }

  void _loadCategoryFacts(CategoryPropertyFacts facts, {Set<String> preserve = const {}}) {
    for (final entry in facts.toMap(includeCleared: true).entries) {
      if (preserve.contains(entry.key)) continue;
      final value = entry.value;
      if (_categoryNumbers[entry.key] case final controller?) {
        controller.text = value?.toString() ?? '';
      } else if (value == null) {
        _categoryChoices.remove(entry.key);
      } else {
        _categoryChoices[entry.key] = value is bool
            ? (value ? 'yes' : 'no')
            : value.toString();
      }
    }
  }

  String _categoryNumber(String key) {
    var text = _categoryNumbers[key]!.text.trim().replaceAll('٫', '.');
    const arabic = '٠١٢٣٤٥٦٧٨٩', persian = '۰۱۲۳۴۵۶۷۸۹';
    for (var i = 0; i < 10; i++) {
      text = text.replaceAll(arabic[i], '$i').replaceAll(persian[i], '$i');
    }
    return text;
  }

  CategoryPropertyFacts get _categoryFacts => CategoryPropertyFacts.fromJson({
    ..._categoryChoices,
    for (final key in _categoryNumbers.keys) key: _categoryNumber(key),
    if (_applies('parking_spaces') && _parkingChoice == 'no') 'parking_spaces': 0,
  });

  String? _categorySpecificationError() {
    for (final key in _categoryNumbers.keys) {
      if (!_applies(key)) continue;
      final text = _categoryNumber(key);
      if (text.isEmpty) continue;
      if (key == 'street_width_m') {
        final width = double.tryParse(text);
        if (width == null || !RegExp(r'^\d+(?:\.\d{1,2})?$').hasMatch(text) ||
            width <= 0 || width > 1000) {
          return 'أدخل عرض الشارع بالمتر من ٠٫٠١ إلى ١٠٠٠، بمنزلتين عشريتين على الأكثر.';
        }
      } else {
        final count = int.tryParse(text);
        if (count == null || count < 1 || count > 100) {
          return key == 'parking_spaces'
              ? 'أدخل عدد مواقف السيارات من ١ إلى ١٠٠.'
              : 'أدخل عدد غرف المكتب من ١ إلى ١٠٠.';
        }
      }
    }
    return null;
  }

  Widget _categorySpecifications() {
    Widget number(String key, String label, {bool decimal = false}) => Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.s12),
      child: _editorTextField(
        key: ValueKey('listing-category-$key'),
        controller: _categoryNumbers[key],
        label: label,
        keyboardType: TextInputType.numberWithOptions(decimal: decimal),
        enabled: !_busy,
        onChanged: (_) => _editedCategoryFields.add(key),
      ),
    );
    Widget choice(
      String key,
      String label, [
      Map<String, String> options = const {'yes': 'يوجد', 'no': 'لا يوجد'},
    ]) => Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.s12),
      child: _editorSelectField<String>(field: key,
        key: ValueKey('listing-category-$key'),
        value: _categoryChoices[key] ?? '',
        decoration: (InputDecoration(labelText: label)).localized(context),
        items: [
          const DropdownMenuItem(value: '', child: AppText('غير مذكور')),
          for (final entry in options.entries)
            DropdownMenuItem(value: entry.key, child: AppText(entry.value)),
        ],
        onChanged: _busy ? null : (value) => setState(() {
          _editedCategoryFields.add(key);
          if (value == null || value.isEmpty) {
            _categoryChoices.remove(key);
          } else {
            _categoryChoices[key] = value;
          }
        }),
      ),
    );
    final fields = [
      if (_applies('parking_spaces') && _parkingChoice == 'yes')
        number('parking_spaces', 'عدد مواقف السيارات'),
      if (_applies('has_separate_majlis')) choice('has_separate_majlis', 'مجلس مستقل'),
      if (_applies('has_majlis_bathroom') && _categoryChoices['has_separate_majlis'] == 'yes')
        choice('has_majlis_bathroom', 'حمام خاص بالمجلس'),
      if (_applies('has_yard')) choice('has_yard', 'حوش'),
      if (_applies('land_use')) choice('land_use', 'نوع الأرض', landUseOptions),
      if (_applies('street_width_m'))
        number('street_width_m', 'عرض الشارع بالمتر', decimal: true),
      if (_applies('office_rooms')) number('office_rooms', 'عدد غرف المكتب'),
      if (_applies('farm_water_source'))
        choice('farm_water_source', 'مصدر المياه', farmWaterSourceOptions),
      if (_applies('farm_crop_type'))
        choice('farm_crop_type', 'نوع الزراعة', farmCropTypeOptions),
      if (_applies('section_elevator')) choice('section_elevator', 'المصعد'),
    ];
    if (fields.isEmpty) return const SizedBox.shrink();
    return KeyedSubtree(
      key: const ValueKey('listing-category-facts'),
      child: ExpansionTile(
      key: ValueKey(_categoryRevealGeneration),
      initiallyExpanded: _categoryRevealGeneration > 0,
      tilePadding: EdgeInsets.zero,
      expandedCrossAxisAlignment: CrossAxisAlignment.stretch,
      title: const AppText('مواصفات البحث (اختياري)'),
      children: fields,
    ));
  }

  Widget _specificationsStep() {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        const AppSectionHeader(
          title: 'المواصفات',
          subtitle: 'أدخل المعلومات التي تساعد الباحث على مقارنة العقار بدقة.',
        ),
        if (_isUnitType) ...[
          const SizedBox(height: 16),
          AppText(_type == 'shop' ? 'حدد المحل بوضوح' : 'أين الوحدة داخل المبنى؟',
            style: Theme.of(context).textTheme.titleSmall),
          if (_unitNeedsFloor) ...[
            const SizedBox(height: 12),
            _floorSelector(),
          ],
          if (!_wholeFloor) ...[
            const SizedBox(height: 12),
            _editorTextField(controller: _unitNumber,
              label: _type == 'shop' ? 'اسم أو رقم المحل أو موضعه' : _isRentalApartment ? 'موضع الشقة داخل الدور (اختياري)' : _type == 'apartment' ? 'رقم الشقة أو موضعها داخل الدور' : 'رقم المكتب أو موضعه',
              hint: _type == 'shop' ? 'مثال: المحل الأمامي بجوار المدخل' : 'مثال: 7 أو شمالية أو أمامية', enabled: !_busy),
          ],
        ],
        const SizedBox(height: AppSpacing.s16),
        if (!_isRentalApartment)
          _type == 'shop' ? _editorTextField(controller: _area, label: 'المساحة بالمتر المربع',
            keyboardType: const TextInputType.numberWithOptions(decimal: true), enabled: !_busy)
          : LayoutBuilder(builder: (context, constraints) {
            final area = _editorTextField(controller: _area,
              label: _areaInputLabel,
              keyboardType: const TextInputType.numberWithOptions(decimal: true), enabled: !_busy);
            final unit = _editorSelectField<String>(field: 'area_unit', value: _areaUnit, isExpanded: true,
              decoration: (const InputDecoration(labelText: 'وحدة المساحة')).localized(context),
              items: propertyAreaUnitLabels.entries.map((entry) => DropdownMenuItem(value: entry.key,
                child: Text(entry.value, overflow: TextOverflow.ellipsis))).toList(growable: false),
              onChanged: _busy ? null : (value) => setState(() => _areaUnit = value ?? 'sqm'));
            return MediaQuery.textScalerOf(context).scale(14) > 21
              ? Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [area, const SizedBox(height: 12), unit])
              : Row(children: [Expanded(flex: 2, child: area), const SizedBox(width: 8), Expanded(flex: 3, child: unit)]);
          }),
        if (_applies('floors_count')) ..._structureFields(),
        if (_type == 'shop') ...[const SizedBox(height: 12), _editorTextField(key: const ValueKey('listing-shop-openings'), controller: _shopOpenings, label: 'عدد الفتحات', keyboardType: TextInputType.number, enabled: !_busy)],
        if (_requiresResidential) ...[
          const SizedBox(height: AppSpacing.s12),
          Row(
            children: [
              Expanded(
                child: _editorTextField(
                  controller: _bedrooms,
                  label: 'غرف النوم',
                  hint: 'مثال: 3',
                  keyboardType: TextInputType.number,
                  enabled: !_busy,
                ),
              ),
              const SizedBox(width: AppSpacing.s8),
              Expanded(
                child: _editorTextField(
                  controller: _bathrooms,
                  label: 'الحمامات',
                  hint: 'مثال: 2',
                  keyboardType: TextInputType.number,
                  enabled: !_busy,
                ),
              ),
            ],
          ),
        ],
        if (_supportsElevator) ...[
          const SizedBox(height: AppSpacing.s16),
          _editorSelectField<String>(field: 'has_elevator', value: _elevatorChoice ?? 'unknown', isExpanded: true,
            decoration: (const InputDecoration(labelText: 'المصعد')).localized(context), items: const [
              DropdownMenuItem(value: 'unknown', child: AppText('غير مذكور')),
              DropdownMenuItem(value: 'yes', child: AppText('يوجد مصعد')),
              DropdownMenuItem(value: 'no', child: AppText('بدون مصعد')),
            ], onChanged: _busy ? null : (value) => setState(() => _elevatorChoice = value == 'unknown' ? null : value)),
        ],
        if (_requiresStructure) ...[
          const SizedBox(height: AppSpacing.s16),
          _editorSelectField<String>(field: 'has_parking',
            value: _parkingChoice, isExpanded: true,
            decoration: (const InputDecoration(labelText: 'موقف سيارة')).localized(context),
            items: const [
              DropdownMenuItem(value: 'yes', child: AppText('يوجد')),
              DropdownMenuItem(value: 'no', child: AppText('لا يوجد')),
            ],
            onChanged: _busy
                ? null
                : (value) => setState(() => _parkingChoice = value),
          ),
          const SizedBox(height: AppSpacing.s12),
          _editorSelectField<String>(field: 'building_facade',
            value: _facade, isExpanded: true,
            decoration: (const InputDecoration(labelText: 'واجهة البناء')).localized(context),
            items: propertyFacadeLabels.entries
                .map((entry) => DropdownMenuItem(
                    value: entry.key, child: AppText(entry.value)))
                .toList(growable: false),
            onChanged:
                _busy ? null : (value) => setState(() => _facade = value),
          ),
        ],
        if (_type == 'land') ...[const SizedBox(height: 12), _editorSelectField<String>(field: 'building_facade', value: _facade, isExpanded: true,
          decoration: (const InputDecoration(labelText: 'واجهة الأرض (اختياري)')).localized(context), items: propertyFacadeLabels.entries.map((entry) => DropdownMenuItem(value: entry.key, child: AppText(entry.value))).toList(),
          onChanged: _busy ? null : (value) => setState(() => _facade = value))],
        const SizedBox(height: AppSpacing.s12),
        _categorySpecifications(),
        const SizedBox(height: 24),
        _listingPhotos(),
        const SizedBox(height: 8),
        const AppText('يجب أن تكون الصور حقيقية للعقار المعلن عنه.'),
        const SizedBox(height: 20),
        _editorTextField(controller: _description, label: 'وصف العقار (اختياري)',
          enabled: !_busy && !_descriptionCapture.active, maxLines: 3),
        if (_descriptionCapture.active) InlineVoiceCapture(capture: _descriptionCapture,
          listeningLabel: 'جارٍ إملاء الوصف', onCancel: _cancelDescriptionVoice, onRestart: _restartDescriptionVoice),
        if (!_descriptionCapture.active && !_busy) Wrap(spacing: 8, children: [
          if (_lastDescriptionVoiceBase != null && _description.text == _lastDescriptionVoiceText) TextButton(onPressed: _restartDescriptionVoice, child: const AppText('ابدأ الإملاء من جديد')),
        ]),
        if (!_descriptionCapture.active) TextButton.icon(key: const ValueKey('listing-description-voice'),
          onPressed: _busy ? null : _dictateDescription,
          icon: const Icon(Icons.mic_none, size: 19), label: const AppText('إملاء الوصف')),
        if (_descriptionCapture.error != null) Text(_descriptionCapture.error!, style: Theme.of(context).textTheme.bodySmall),
        if (_descriptionCapture.permissionDenied) TextButton.icon(onPressed:()=>ref.read(appPermissionSettingsProvider)(),
          icon:const Icon(Icons.settings_outlined),label:const AppText('فتح إعدادات الميكروفون')),
        if (_descriptionCapture.canRetry) TextButton(onPressed: _busy ? null : () => _dictateDescription(retry: true),
          child: const AppText('إعادة محاولة تفريغ الوصف')),
        if (_descriptionError != null) Text(_descriptionError!, style: TextStyle(color: Theme.of(context).colorScheme.error)),
        if (_purpose == 'rent') _validationField('rental_conditions', RentalConditionsEditor(value: _rentalConditions, enabled: !_busy,
          onChanged: (value) => setState(() => _rentalConditions = value))),
      ],
    );
  }

  void _changeCurrency(String currency) {
    if (currency == _currency) return;
    _currency = currency;
    _price.clear();
    _monthlyRent.clear();
    _clearSaiChoice();
  }

  void _changePurpose(String purpose) {
    if (purpose != _purpose) {
      _clearSaiChoice();
      if (purpose == 'rent') _changeCurrency('YER');
    }
    _purpose = purpose;
  }

  List<Widget> _priceFields() {
    final sale = _purpose == 'sale';
    final controller = sale ? _price : _monthlyRent;
    return [
      if (sale) ...[
        _validationField('currency', DropdownButtonFormField<String>(
          key: const ValueKey('listing-sale-currency'),
          initialValue: _currency,
          isExpanded: true,
          items: [
            if (!listingCurrencyPhrases.containsKey(_currency))
              DropdownMenuItem(value: _currency, enabled: false, child: Text('سعر البيع بعملة $_currency')),
            for (final entry in listingCurrencyPhrases.entries)
              DropdownMenuItem(value: entry.key, child: Text('السعر ${entry.value}')),
          ],
          onChanged: _busy ? null : (value) {
            if (value != null) setState(() => _changeCurrency(value));
          },
        )),
        const SizedBox(height: AppSpacing.s12),
      ],
      _editorTextField(
        key: const ValueKey('listing-price-input'),
        controller: controller,
        label: sale ? 'المبلغ' : 'الإيجار الشهري ${_currency == 'YER' ? 'بالريال اليمني' : listingCurrencyPhrases[_currency] ?? _currency}',
        hint: '0',
        helperText: arabicRiyalAmountInWords(controller.text, currency: _currency),
        inputFormatters: [latinNumberInput],
        keyboardType: const TextInputType.numberWithOptions(decimal: true),
        enabled: !_busy,
      ),
    ];
  }

  Widget _priceStep() {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        AppSectionHeader(
          title: _purpose == 'rent' ? 'الإيجار والتواصل' : 'السعر والتواصل',
          subtitle: _purpose == 'rent'
              ? 'حدد الإيجار الشهري ووسائل التواصل.'
              : 'حدد السعر ووسائل التواصل التي تريد إظهارها للمهتمين.',
        ),
        const SizedBox(height: AppSpacing.s16),
        ..._priceFields(),
        _validationField('sai', ListingSaiSection(purpose: _purpose, policy: _displayedSaiPolicy, rateController: _saiRate,
          amountController: _saiAmount, amountType: _saiAmountType,
          currency: _currency, keepConfiguredShare: _preservesHistoricalSai, choiceConfirmed: _hasConfirmedSaiChoice, onEditHistoricalTerms: _editHistoricalSai,
          onAmountTypeChanged: _setSaiMode,
          basis: _effectivePrice,
          accepted: _saiAccepted, error: _saiPolicyError, enabled: !_busy,
          onRetry: () => unawaited(_loadSaiPolicy()),
          onChanged: _confirmSaiChoice,
          onAcceptanceChanged: (value) => setState(() { _saiAccepted = value; _saiTouched = true; }))),
        const SizedBox(height: AppSpacing.s12),
        _editorTextField(
          controller: _phone,
          label: 'رقم الاتصال',
          helperText: 'رقم جوال يمني من 9 أرقام',
          onChanged: (_) { if (_validateContacts) setState(() {}); },
          inputFormatters: [latinNumberInput],
          keyboardType: TextInputType.phone,
          enabled: !_busy,
        ),
        if (_validateContacts && _contactPolicy.error(_phone.text, required: true) != null) Text(_contactPolicy.error(_phone.text, required: true)!, style: TextStyle(color: Theme.of(context).colorScheme.error)),
        const SizedBox(height: AppSpacing.s12),
        _editorTextField(
          controller: _whatsapp,
          label: 'رقم اتصال آخر (اختياري)',
          onChanged: (_) { if (_validateContacts) setState(() {}); },
          inputFormatters: [latinNumberInput],
          keyboardType: TextInputType.phone,
          enabled: !_busy,
        ),
        if (_validateContacts && _contactPolicy.error(_whatsapp.text) != null) Text(_contactPolicy.error(_whatsapp.text)!, style: TextStyle(color: Theme.of(context).colorScheme.error)),
      ],
    );
  }

  Widget _listingPhotos() {
    final keys = _photoKeys;
    final height=166+MediaQuery.textScalerOf(context).scale(13)*5;
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      _validationField('images', AppSurface(child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Text('صور الإعلان ($_effectiveImageCount/12)',style:Theme.of(context).textTheme.titleMedium),
      const SizedBox(height:8),
      AppButton(label:_checkingPhotos ? 'جارٍ فحص الصور…' : 'إضافة صور',icon:Icons.add_photo_alternate_outlined,expand:true,style:AppButtonStyle.tonal,onPressed:_busy?null:_pickImages),
      if (keys.isNotEmpty) ...[
        const SizedBox(height:12),SizedBox(height:height,child:ReorderableListView.builder(scrollDirection:Axis.horizontal,
          itemCount:keys.length,onReorder:_busy ? (_,__) {} : (from,to) => setState(() {
            if(to>from)to--;final order=List<String>.of(keys);final key=order.removeAt(from);order.insert(to,key);_photoOrder=order;
          }),itemBuilder:(_,index) {
            final key=keys[index], path=_localPath(key), url=_photoUrl(key);
            final state=key.startsWith('property-') || _remotePhotos.containsKey(key) ? 'complete' : _photoStates[key] ?? (path==null ? 'failed':'queued');
            final label=const {'complete':'مكتمل','queued':'بانتظار الرفع','uploading':'جارٍ رفع الصورة','processing':'جارٍ معالجة الصورة','failed':'تعذر رفع الصورة'}[state] ?? 'بانتظار الرفع';
            return Container(key:ValueKey(key),width:174,margin:const EdgeInsetsDirectional.only(end:10),child:Column(crossAxisAlignment:CrossAxisAlignment.stretch,children:[
              SizedBox(height:110,child:Stack(fit:StackFit.expand,children:[
                ClipRRect(borderRadius:BorderRadius.circular(8),child:path!=null ? Image.file(File(path),fit:BoxFit.cover,cacheWidth:400,
                  errorBuilder:(_,__,___)=>url!=null ? _remotePhoto(url) : const Icon(Icons.broken_image_outlined))
                  : url!=null ? _remotePhoto(url) : const Icon(Icons.photo_outlined)),
                PositionedDirectional(top:0,end:0,child:IconButton.filled(tooltip:'إزالة الصورة',onPressed:_busy?null:()=>_removeDraftPhoto(key),icon:const Icon(Icons.close,size:18))),
                PositionedDirectional(top:0,start:0,child:PopupMenuButton<String>(key:ValueKey('media-menu-$key'),tooltip:'خيارات الصورة',
                  enabled:!_busy,icon:Icon(index==0 ? Icons.star:Icons.more_horiz,color:Theme.of(context).colorScheme.primary),
                  onSelected:(action) { if(action=='primary') { setState(()=>_photoOrder=[key,...keys.where((k)=>k!=key)]); }
                    else if(action=='replace') { unawaited(_replacePhoto(key)); } },
                  itemBuilder:(_)=>[const PopupMenuItem(value:'primary',child:AppText('جعلها الصورة الرئيسية')),const PopupMenuItem(value:'replace',child:AppText('استبدال الصورة'))])),
              ])),
              if(index==0) const AppText('الرئيسية',style:TextStyle(fontWeight:FontWeight.w600)),
              Semantics(liveRegion:true,child:Tooltip(message:_photoErrors[key] ?? label,child:Text(label,key:ValueKey('media-status-$key'),maxLines:2,style:Theme.of(context).textTheme.bodySmall))),
              if(state=='uploading' || state=='processing') LinearProgressIndicator(value:state=='uploading' ? _photoProgress[key] : null),
              if(state=='failed') TextButton(key:ValueKey('media-retry-$key'),onPressed:_busy || _accountSyncing ? null : ()=>_retryPhoto(key),
                child:AppText(path==null ? 'اختر الملف مجددًا':'إعادة المحاولة')),
            ]));
          })),
      ],
      ]))),
      if (_videoLimits case final limits?) ...[
        const SizedBox(height: 12),
        ListingVideoDraftPanel(
          key: ValueKey('listing-video-$_draftKey'),
          draftKey: _draftKey,
          limits: limits,
          local: _localVideo,
          remote: _draftVideo,
          offline: _offline,
          disabled: _busy,
          onLocal: (clip) async {
            if (!mounted || !_sessionValid) return false;
            super.setState(() => _localVideo = clip);
            return _writeLocalRecovery(manual: true);
          },
          onRemote: (video) {
            if (mounted && _sessionValid) super.setState(() => _draftVideo = video);
          },
        ),
      ],
    ]);
  }

  String? _localPath(String key) {
    for (final entry in _localPhotoKeys.entries) { if (entry.value==key && _imagePaths.contains(entry.key)) return entry.key; }
    return null;
  }
  String? _photoUrl(String key) {
    if (_remotePhotos[key] case final String url) return url;
    for (final image in _existing?.images ?? const <PropertyImageItem>[]) { if ('property-${image.id}'==key) return image.url; }
    return null;
  }
  Widget _remotePhoto(String url) => url.contains('/api/property-media/') || url.contains('/listing-editor-drafts/')
    ? ListingDraftPhoto(url:url) : AppPropertyMedia(imageUrl:url,height:110);

  Future<void> _retryPhoto(String key) async {
    final remote = _uploadStates[key]?['status'];
    if (const ['received','processing'].contains(remote) && _localPath(key)==null) {
      try {
        final latest = await _accountRepository.get(_draftKey);
        if (!mounted || !_sessionValid) return;
        if (latest.revision != _draftRevision && latest.payload['checkpoint_key'] != _checkpointKey) {
          _message('تغيّرت مسودة الحساب. أعد فتحها لمراجعة النسخة الأحدث.');
          return;
        }
        super.setState(() => _adoptAccountDraft(latest));
        if (!_remotePhotos.containsKey(key)) _message('تحقق من حالة معالجة الصورة أو استبدلها.');
      } catch (error) {
        if (mounted && _sessionValid) _message(friendlyApiError(error));
      }
      return;
    }
    if (_localPath(key)==null || const ['failed','expired','cancelled'].contains(remote)) {
      await _replacePhoto(key, resume: true);
      return;
    }
    _retryPhotoKeys.add(key);
    await _writeLocalRecovery(manual:true);
    if (mounted && _sessionValid) {
      final pending={for (final path in _imagePaths)
        if (_localPhotoKeys[path]==key || (_photoStates[_localPhotoKeys[path]] ?? 'queued')=='queued') _localPhotoKeys[path]!:path};
      await _saveAccount(_recoverySnapshot(),pending,manual:true);
    }
  }

  Future<void> _replacePhoto(String key, {bool resume = false}) => _pickImages(replacing: key, resume: resume);

  Widget _actions() {
    if (_reviewingCompleted) {
      return Material(color: Theme.of(context).colorScheme.surface, child: SafeArea(top: false,
      child: Padding(padding: const EdgeInsets.all(12), child: Column(mainAxisSize: MainAxisSize.min, children: [
        Row(children: [
          Expanded(child: TextButton(onPressed: _busy || _step == 0 ? null : () => _showFullStep(_step - 1), child: const AppText('السابق'))),
          Expanded(child: TextButton(onPressed: _busy || _step == 3 ? null : () => _showFullStep(_step + 1), child: const AppText('التالي'))),
        ]),
        EbrokerStepButton(key: const ValueKey('listing-return-completion'), label: 'العودة إلى النواقص',
          onPressed: _busy || _descriptionCapture.active ? null : _returnToCompletion, expand: true),
      ]))));
    }
    if (_step < 3) {
      return _BottomBar(
        children: [
            Expanded(
              child: EbrokerStepButton(
                label: 'السابق',
                style: AppButtonStyle.outlined,
                onPressed: _busy || _descriptionCapture.active ? null : () {
                  if (_step > 0) { _showFullStep(_step - 1); } else { Navigator.of(context).maybePop(); }
                },
                expand: true,
              ),
            ),
          const SizedBox(width: AppSpacing.s8),
          Expanded(
            flex: 2,
            child: EbrokerStepButton(
              label: 'التالي',
              onPressed: _busy || _descriptionCapture.active ? null : _next,
              expand: true,
            ),
          ),
        ],
      );
    }

    return _FinalActionsBar(
      busy: _busy || _descriptionCapture.active,
      primaryLabel: _submitLabel,
      saveLabel: _correctionSaveLabel,
      onPrevious: () => _showFullStep(_step - 1),
      onPreview: _preview,
      onSaveDraft: () => _persist(submit: false),
      onSubmit: () => _persist(submit: true),
    );
  }

  void _next() {
    if (_busy || _descriptionCapture.active) return;
    FocusScope.of(context).unfocus();
    if (_step == 0 && !_completionOnly) { _typeConfirmed = true; _purposeConfirmed = true; }
    final message = _validationMessageForStep(_step);
    if (message != null) {
      setState(() => _stepError = message);
      return;
    }
    _showFullStep(_step + 1);
  }

  void _showFullStep(int step) {
    FocusScope.of(context).unfocus();
    setState(() { if (_completionOnly) _reviewingCompleted = true; _completionOnly = false; _step = step.clamp(0, 3).toInt(); _stepError = null; _showSaiError = false; });
    if (_editorScroll.hasClients) _editorScroll.jumpTo(0);
  }

  String? _validationMessageForStep(int step, {bool requireImages = true}) {
    if (step == 0) {
      if (_title.text.trim().length < 4) {
        return 'اكتب عنواناً واضحاً من 4 أحرف على الأقل.';
      }
      if (_requiresSaleTenure && _tenureType == null) {
        return 'حدد نوع الملكية: حر أو وقف.';
      }
    }
    if (step == 1) {
      if (!_hasLocation) {
        return 'حدد نقطة العقار على الخريطة أو من موقعك الحالي، ثم أكد الموقع.';
      }
      if (_governorate.text.trim().length < 2) return 'أكمل اسم المحافظة.';
      if (_composedAddress.length < 3) return 'أكمل معلومات عنوان العقار.';
      if (_type == 'land' && _landBoundaryGeoJson == null) {
        return 'ارسم حدود الأرض حتى نتحقق من هوية القطعة ولا نعتمد على الدبوس وحده.';
      }
    }
    if (step == 2) {
      final categoryError = _categorySpecificationError();
      if (categoryError != null) return categoryError;
      if (_applies('floors_count')) {
        final count = _optionalInt(_floorsCount) ?? 0;
        if (count < 1 || count > 50) return 'أدخل عدد الأدوار من 1 إلى 50.';
        if (_unitsPerFloor.length != count || _unitsPerFloor.any((v) => (int.tryParse(v) ?? 0)<1 || (int.tryParse(v) ?? 0)>100)) return 'أدخل عدد الشقق في كل دور من 1 إلى 100.';
      }
      if (_type == 'shop' && ((_optionalInt(_shopOpenings) ?? 0)<1 || (_optionalInt(_shopOpenings) ?? 0)>100)) return 'أدخل عدد فتحات المحل من 1 إلى 100.';
      final areaValue = double.tryParse(_area.text.trim());
      if (!_isRentalApartment && (areaValue == null || areaValue <= 0)) return 'أدخل مساحة صحيحة أكبر من صفر.';
      final images = _effectiveImageCount;
      if (requireImages && images == 0) return 'أضف صورًا حقيقية للعقار قبل المتابعة.';
      if (_purpose == 'rent' && _rentalConditionsError() != null) return _rentalConditionsError();
      if (_isUnitType) {
        if (!_wholeFloor && !_isRentalApartment && _unitNumber.text.trim().isEmpty) {
          return 'أدخل رقم الوحدة أو موضعها لتمييزها عن غيرها.';
        }
        if (_unitNeedsFloor && _floorNumber.text.trim().isEmpty) {
          return 'أدخل رقم الدور.';
        }
        if (_type == 'apartment' && !_apartmentFloorValid) return 'اختر دورًا من الأرضي إلى السابع.';
      }
      if (_requiresResidential) {
        if ((_optionalInt(_bedrooms) ?? 0) < 1) return 'أدخل عدد غرف النوم.';
        if ((_optionalInt(_bathrooms) ?? 0) < 1) return 'أدخل عدد الحمامات.';
      }
      if (_requiresStructure && _parkingChoice == null) {
        return 'حدد هل يوجد موقف سيارة.';
      }
      if (_requiresStructure && _facade == null) return 'اختر واجهة البناء.';
    }
    if (step == 3) {
      _validateContacts = true;
      final phoneError = _contactPolicy.error(_phone.text, required: true) ?? _contactPolicy.error(_whatsapp.text);
      if (phoneError != null) return phoneError;
      if (_purpose == 'sale') {
        final value = parseSaiNumber(_price.text.trim());
        if (value == null || !value.isFinite || value <= 0) {
          return 'أدخل سعراً صحيحاً أكبر من صفر.';
        }
      } else {
        final monthly = parseSaiNumber(_monthlyRent.text.trim());
        if (monthly == null || !monthly.isFinite || monthly <= 0) {
          return 'أدخل الإيجار الشهري بشكل صحيح.';
        }
      }
    }
    return null;
  }

  String? _validateCore() {
    if (!_typeConfirmed || !_purposeConfirmed) return 'أكد نوع العقار والغرض قبل المتابعة.';
    for (var step = 0; step <= 3; step++) {
      final message = _validationMessageForStep(step, requireImages: false);
      if (message != null) return message;
    }
    return null;
  }

  String? _validateForSubmit() {
    if (_photoKeys.any((key)=>!key.startsWith('property-') && !_remotePhotos.containsKey(key))) return 'لم تجهز كل الصور بعد. انتظر الرفع والمعالجة، أو أعد محاولة الصورة المتعثرة.';
    final core = _validateCore();
    if (core != null) return core;
    if (!_isSaiReady) {
      return _inlineSaiValidation;
    }

    final effectiveImageCount = _effectiveImageCount;
    if (effectiveImageCount < 1) {
      return 'أضف صورة واحدة على الأقل للعقار قبل النشر.';
    }
    return null;
  }

  List<(int, String)> _completionGaps() {
    final gaps = <(int, String)>[];
    for (var step = 0; step < 4; step++) {
      final message = _validationMessageForStep(step);
      if (message != null) gaps.add((step, message));
    }
    final images = _effectiveImageCount;
    if (images == 0 && !gaps.any((gap) => gap.$2.contains('صور'))) {
      gaps.add((2, 'أضف صورًا حقيقية للعقار قبل المتابعة.'));
    }
    if (_validationMessageForStep(3) == null && !_isSaiReady && _inlineSaiValidation != null) {
      gaps.add((3, _inlineSaiValidation!));
    }
    gaps.sort((a, b) => a.$1.compareTo(b.$1));
    return gaps;
  }

  void _goToCompletionStep(int target) {
    for (var step = 0; step < target; step++) {
      final message = _validationMessageForStep(step);
      if (message != null) {
        _showFullStep(step);
        setState(() => _stepError = message);
        return;
      }
    }
    _showFullStep(target);
  }

  Future<void> _reviewCompletion() async {
    FocusScope.of(context).unfocus();
    final gaps = _completionGaps();
    final target = await AppBottomSheet.show<int>(context, builder: (sheet) => AppDirectionality(

      child: SizedBox(height: MediaQuery.sizeOf(sheet).height * .68,
        child: ListView(padding: const EdgeInsets.all(18), children: [
          AppText('أكمل إعلانك بسرعة', style: Theme.of(sheet).textTheme.titleLarge),
          const SizedBox(height: 8),
          const AppText('أكمل الحقول المتبقية وراجع إعلانك قبل نشره.'),
          const SizedBox(height: 16),
          if (gaps.isEmpty) const AppInlineMessage(message: 'متطلبات النموذج مكتملة. راجع النص والصور قبل الإرسال.', tone: AppStatusTone.info),
          for (var i = 0; i < gaps.length; i++) ListTile(
            key: ValueKey('listing-gap-$i'),
            contentPadding: EdgeInsets.zero,
            leading: const EbrokerIcon(Icons.radio_button_unchecked, size: 20),
            title: Text(gaps[i].$2),
            subtitle: AppText(const ['نوع الإعلان والعنوان', 'الموقع والمستندات', 'المواصفات والصور', 'السعر والسعي'][gaps[i].$1]),
            trailing: const EbrokerIcon(Icons.chevron_left, size: 20),
            onTap: () => Navigator.of(sheet).pop(gaps[i].$1)),
          const Divider(),
          ListTile(contentPadding: EdgeInsets.zero, leading: const EbrokerIcon(Icons.edit_note_outlined),
            title: const AppText('مراجعة الوصف والصور'),
            onTap: () => Navigator.of(sheet).pop(2)),
        ]))));
    if (mounted && target != null) _goToCompletionStep(target);
  }

  Future<void> _copyListingText() async {
    if (_rejectInvalidEnteredSai()) return;
    final text = [
      _title.text.trim(),
      '${_typeLabels[_type] ?? _type} ${_purpose == 'rent' ? 'للإيجار' : 'للبيع'}',
      _priceSummaryText,
      if (_isSaiReady) _saiDisplayText,
      _composedAddress,
      if (_description.text.trim().isNotEmpty) _description.text.trim(),
      if (_phone.text.trim().isNotEmpty) 'للتواصل: ${_phone.text.trim()}',
      if (_whatsapp.text.trim().isNotEmpty) 'رقم اتصال آخر: ${_whatsapp.text.trim()}',
    ].where((line) => line.isNotEmpty).join('\n');
    await Clipboard.setData(ClipboardData(text: text));
    if (mounted) _message('نُسخ نص الإعلان. يمكنك لصقه ومراجعته قبل مشاركته.');
  }

  Map<String, dynamic> _aiFacts() => {
    if (_typeConfirmed) 'type': _type, if (_purposeConfirmed) 'purpose': _purpose, 'currency': _currency,
    if (_requiresSaleTenure && _tenureType != null) 'tenure_type': _tenureType,
    if (_applies('unit_number') && _unitNumber.text.trim().isNotEmpty) 'unit_number': _unitNumber.text.trim(),
    if (_saiTouched && _saiInputError == null) ...{'sai_amount_type': _saiAmountType, if (_fixedSai && _enteredSaiAmount.isFinite) 'fixed_sai_amount': _enteredSaiAmount, if (!_fixedSai && _enteredSaiRate.isFinite) 'broker_sai_rate_percent': _enteredSaiRate},
    if (_purpose == 'rent' && _rentalConditions.isNotEmpty) 'rental_conditions': _rentalConditions,
    if (_title.text.trim().isNotEmpty) 'title': _title.text.trim(),
    if (_composedAddress.trim().isNotEmpty) 'address': _composedAddress,
    if (_governorate.text.trim().isNotEmpty) 'governorate': _governorate.text.trim(),
    if (_neighborhood.text.trim().isNotEmpty) 'district': _neighborhood.text.trim(),
    if (_street.text.trim().isNotEmpty) 'street': _street.text.trim(),
    if (_purpose == 'sale' && (parseSaiNumber(_price.text) ?? 0) > 0) 'price': parseSaiNumber(_price.text)!,
    if (_purpose == 'rent' && (parseSaiNumber(_monthlyRent.text) ?? 0) > 0) 'monthly_rent': parseSaiNumber(_monthlyRent.text)!,
    if (!_isRentalApartment && (double.tryParse(_area.text) ?? 0) > 0) 'area_value': double.parse(_area.text),
    if (!_isRentalApartment) 'area_unit': _areaUnit,
    if (_applies('floors_count') && (_optionalInt(_floorsCount) ?? 0) > 0) 'floors_count': _optionalInt(_floorsCount),
    if (_applies('units_per_floor') && _unitsPerFloor.isNotEmpty && _unitsPerFloor.every((v) => (int.tryParse(v) ?? 0)>0)) 'units_per_floor': _unitsPerFloor.map(int.parse).toList(),
    if (_type == 'shop' && (_optionalInt(_shopOpenings) ?? 0)>0) 'shop_openings': _optionalInt(_shopOpenings),
    if (_requiresResidential && (_optionalInt(_bedrooms) ?? 0) > 0) 'bedrooms': _optionalInt(_bedrooms),
    if (_requiresResidential && (_optionalInt(_bathrooms) ?? 0) > 0) 'bathrooms': _optionalInt(_bathrooms),
    if (_requiresStructure && _parkingChoice != null) 'has_parking': _parkingValue,
    if (_supportsElevator && _elevatorChoice != null) 'has_elevator': _elevatorChoice == 'yes',
    if (_supportsFacade && _facade != null) 'building_facade': _facade,
    if (_unitNeedsFloor && _floorNumber.text.trim().isNotEmpty) 'floor_number': _floorNumber.text.trim(),
    if (_type == 'apartment') 'unit_occupies_entire_floor': _wholeFloor,
  };

  Future<void> _assist({bool prepareDraft = false}) async {
    if (_busy || _descriptionCapture.active || !_entryActorCurrent) return;
    final actor = ref.read(authControllerProvider).asData?.value?.id;
    Map<String, dynamic>? result;
    try {
      result = await AppBottomSheet.show<Map<String, dynamic>>(context, builder: (sheetContext) {
        _assistantSheetContext = sheetContext;
        if (!_entryActorCurrent) {
          WidgetsBinding.instance.addPostFrameCallback((_) {
            if (sheetContext.mounted && ModalRoute.of(sheetContext)?.isCurrent == true) Navigator.of(sheetContext).pop();
          });
          return const SizedBox.shrink();
        }
        return ListingAiSheet(
          facts: _aiFacts(), propertyId: _existing?.id ?? _recoveredServerId, draftKey: _draftRevision > 0 ? _draftKey : null,
          prepareDraft: prepareDraft, initialMessage: _assistantBrief.text,
          hasExistingDescription: _description.text.trim().isNotEmpty,
          onMessageChanged: (text) => _assistantBrief.text = text);
      });
    } finally { _assistantSheetContext = null; }
    final resultData = result;
    if (!_entryActorCurrent || resultData == null || actor != ref.read(authControllerProvider).asData?.value?.id) return;
    final suggestedType = resultData['type'];
    if (suggestedType is String && _typeLabels.containsKey(suggestedType) &&
        !await _confirmListingTypeChange(suggestedType)) {
      return;
    }
    if (!_entryActorCurrent || actor != ref.read(authControllerProvider).asData?.value?.id) return;
    final oldPurpose = _purpose;
    setState(() {
      if (resultData['description'] is String) _description.text = resultData['description'] as String;
      if (suggestedType is String && _typeLabels.containsKey(suggestedType)) {
        _applyListingType(suggestedType);
      }
      if (const ['sale', 'rent'].contains(resultData['purpose'])) { _changePurpose(resultData['purpose'] as String); _purposeConfirmed = true; }
      final currency = resultData['currency'];
      if (_purpose == 'sale' && currency is String && listingCurrencyPhrases.containsKey(currency)) _changeCurrency(currency);
      for (final entry in <String, TextEditingController>{
        'title': _title, if (!_isRentalApartment) 'area_value': _area, 'governorate': _governorate, 'district': _neighborhood, 'street': _street,
        if (_purpose == 'sale') 'price': _price,
        if (_purpose == 'rent') 'monthly_rent': _monthlyRent,
        if (_applies('floors_count')) 'floors_count': _floorsCount,
        if (_type == 'shop') 'shop_openings': _shopOpenings,
        if (_requiresResidential) 'bedrooms': _bedrooms,
        if (_requiresResidential) 'bathrooms': _bathrooms,
        if (_isUnitType) 'floor_number': _floorNumber,
        if (_isUnitType) 'unit_number': _unitNumber,
      }.entries) { if (resultData[entry.key] != null) entry.value.text = resultData[entry.key].toString(); }
      if (propertyAreaUnitLabels.containsKey(resultData['area_unit'])) _areaUnit = resultData['area_unit'] as String;
      if (_requiresSaleTenure && const ['freehold', 'waqf'].contains(resultData['tenure_type'])) _tenureType = resultData['tenure_type'] as String;
      if (_requiresStructure && resultData['has_parking'] is bool) _parkingChoice = resultData['has_parking'] == true ? 'yes' : 'no';
      if (_supportsFacade && propertyFacadeLabels.containsKey(resultData['building_facade'])) _facade = resultData['building_facade'] as String;
      if (_applies('units_per_floor') && resultData['units_per_floor'] is List) { _unitsGeneration++; _unitsPerFloor = (resultData['units_per_floor'] as List).map((e) => e.toString()).toList(); _sameFloorUnits = _unitsPerFloor.isNotEmpty && _unitsPerFloor.toSet().length == 1; }
      if (_supportsElevator && resultData['has_elevator'] is bool) _elevatorChoice = resultData['has_elevator'] == true ? 'yes' : 'no';
      if (_type != 'apartment') _wholeFloor = false;
      if (_wholeFloor) _unitNumber.clear();
      if (!_requiresResidential) { _bedrooms.clear(); _bathrooms.clear(); }
      if (!_requiresStructure) { _parkingChoice = null; if (!_supportsFacade) _facade = null; }
      if (!_supportsElevator) _elevatorChoice = null;
      if (!_requiresSaleTenure) _tenureType = null;
      if (!_isUnitType) { _floorNumber.clear(); _unitNumber.clear(); _buildingReference.clear(); }
      // Text corrections preserve the explicitly confirmed geographic point.
      if (_type != 'land') _landBoundaryGeoJson = null;
      if (oldPurpose != _purpose) { _saiAccepted = false; _saiTouched = true; }
      if (const ['percentage','fixed'].contains(resultData['sai_amount_type'])) {
        _saiAmountType = resultData['sai_amount_type'] as String;
        // The proposal sheet may suggest a fee; only the publisher's menu choice records it.
        _clearSaiChoice();
      }
      if (_purpose == 'rent' && resultData['rental_conditions'] is List) _rentalConditions = (resultData['rental_conditions'] as List).whereType<Map>().map((e) => Map<String,dynamic>.from(e)).toList();
      _clearHiddenFields();
    });
    if (oldPurpose != _purpose) await _loadSaiPolicy();
    if (!mounted) return;
    if (prepareDraft) {
      final gaps = _completionGaps();
      setState(() {
        _completionOnly = true; _reviewingCompleted = false; _completionFields = _missingFields();
        if (gaps.isNotEmpty) _step = gaps.first.$1;
      });
      if (_editorScroll.hasClients) _editorScroll.jumpTo(0);
    }
    unawaited(_saveRecovery());
    _message('طُبّق الاقتراح في الحقول. راجع بقية الإعلان قبل إرساله.');
  }

  PropertyListingInput _input() {
    return PropertyListingInput(
      inputVersion: 9,
      rentalConditions: _purpose == 'rent' ? _rentalConditions : const [],
      title: _title.text.trim(),
      description: _description.text.trim(),
      purpose: _purpose,
      type: _wireType,
      tenureType: _requiresSaleTenure ? _tenureType : null,
      price: _effectivePrice!,
      currency: _currency,
      priceDisplayMode: 'excludes_sai',
      monthlyRent:
          _purpose == 'rent' ? parseSaiNumber(_monthlyRent.text.trim())! : null,
      rentalTermMonths:
          null,
      advanceMonths:
          null,
      areaValue: _isRentalApartment ? null : double.tryParse(_area.text.trim()),
      areaUnit: _isRentalApartment ? null : _area.text.trim().isEmpty ? null : _areaUnit,
      floorsCount: _applies('floors_count') ? _optionalInt(_floorsCount) : null,
      unitsPerFloor: _applies('units_per_floor') ? _unitsPerFloor.map((e) => int.tryParse(e) ?? 0).toList() : const [],
      shopOpenings: _type == 'shop' ? _optionalInt(_shopOpenings) : null,
      bedrooms: _requiresResidential ? _optionalInt(_bedrooms) : null,
      bathrooms: _requiresResidential ? _optionalInt(_bathrooms) : null,
      hasParking: _requiresStructure ? _parkingValue : null,
      hasElevator: _isRentalApartment ? null : _supportsElevator && _elevatorChoice != null ? _elevatorChoice == 'yes' : null,
      categoryFacts: _categoryFacts,
      clearUnsetCategoryFacts: _isEditing,
      buildingFacade: _supportsFacade ? _facade : null,
      address: _composedAddress,
      buildingReference: _isUnitType ? _buildingReference.text.trim() : null,
      unitNumber: _isUnitType && !_wholeFloor ? _unitNumber.text.trim() : null,
      unitOccupiesEntireFloor: _type == 'apartment' && _wholeFloor,
      floorNumber: _unitNeedsFloor && _floorNumber.text.trim().isNotEmpty
          ? _floorValue
          : null,
      landBoundaryGeoJson: _type == 'land' ? _landBoundaryGeoJson : null,
      latitude: _latitude!,
      longitude: _longitude!,
      contactPhone: ListingContactPolicy.normalize(_phone.text),
      contactWhatsapp: ListingContactPolicy.normalize(_whatsapp.text),
    );
  }

  Future<void> _persist({required bool submit}) async {
    if (_persistStarting || _busy || !_sessionValid) return;
    _persistStarting=true;
    try { await _persistOnce(submit:submit); } finally { _persistStarting=false; }
  }

  Future<void> _persistOnce({required bool submit}) async {
    if (!_recoveryReady) return;
    if (_saiServerNeedsUpdate) {
      await _saveForSaiMaintenance();
      return;
    }
    if (!_offline && !await _resolveRecoveredDraft()) return;
    if (!mounted || !_sessionValid) return;
    if (submit && _purpose == 'rent' && _effectivePrice == null) {
      if (_completionOnly || _step != 3) _showFullStep(3);
      setState(() { _stepError = 'أدخل الإيجار الشهري بشكل صحيح.'; _showSaiError = false; });
      return;
    }
    if (_rejectInvalidEnteredSai(requireChoice: submit)) return;
    if (!submit) _draftSavedExplicitly = true;
    if (_offline) {
      _offlinePrepared = true;
      _draftSavedExplicitly = true;
      final saved = await _writeLocalRecovery(manual: true);
      if (mounted && _sessionValid)
        { _message(saved
            ? 'حُفظت البيانات والصور على الجهاز. عند توفر الخدمة اضغط الحفظ أو النشر لرفعها.'
            : 'تعذر الحفظ على الجهاز. بياناتك باقية هنا؛ أعد المحاولة.'); }
      return;
    }
    if (submit && _localVideo == null && _draftVideo != null && _draftVideo?['state'] != 'ready') {
      try {
        final current = await ref.read(listingVideoRepositoryProvider).status(_draftKey);
        if (mounted && _sessionValid) super.setState(() => _draftVideo = current);
      } catch (_) {
        // Preserve the upload checkpoint for the next connection.
      }
    }
    if (!mounted || !_sessionValid) return;
    if (submit && (_localVideo != null || (_draftVideo != null && _draftVideo?['state'] != 'ready'))) {
      _message('أكمل تجهيز الفيديو ورفعه أو أزله من المسودة قبل الإرسال.');
      return;
    }
    final validation = submit ? _validateForSubmit() : _validateCore();
    if (validation != null) {
      if (!submit) { await _saveRecovery(retryFailed:true,manual:true); if (mounted && _sessionValid) _message(_accountSaved ? 'حُفظت المسودة على حسابك. يمكنك إكمالها لاحقًا.' : 'لم يكتمل الحفظ على الحساب. أعد المحاولة قبل الخروج.'); } else { setState(() => _stepError = validation); }
      return;
    }

    if (submit) {
      final confirmed = await AppDialog.show<bool>(
        context,
        title: 'القسم قبل الإرسال',
        content: const SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              AppText('أقسم بالله أن ألتزم بدفع حصة المنصة المستحقة وفق النسبة المعتمدة في التطبيق.'),
              SizedBox(height: AppSpacing.s12),
              AppText('وتُستحق هذه الحصة فقط عند بيع هذا العقار أو تأجيره عن طريق التطبيق، سواء من خلال الإعلان أو دون استخدامه.'),
            ],
          ),
        ),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(context, false),
              child: const AppText('رجوع')),
          EbrokerFilledButton(
              onPressed: () => Navigator.pop(context, true),
              child: const AppText('أقسم بذلك')),
        ],
      );
      if (confirmed != true || !mounted || !_sessionValid || _rejectInvalidEnteredSai()) return;
      _draftSavedExplicitly = true;
    }

    setState(() {
      _savingListing = true;
      _serverValidation = [];
      _validationValues = {};
    });
    _recoveryTimer?.cancel();
    late PropertyDetails draft;
    try {
      final repository = ref.read(propertyRepositoryProvider);
      try {
        // The server can be rolled back after the editor has loaded its policy.
        // Check again before changing an existing advertisement or promoting a draft.
        await repository.saiPolicy(_purpose);
      } on PropertySaiIssue catch (issue) {
        if (issue != PropertySaiIssue.unsupportedPolicy) rethrow;
        await _saveForSaiMaintenance();
        return;
      }
      if (!mounted || !_sessionValid) return;
      await _saveRecovery(retryFailed:true,manual:true);
      if (!mounted || !_sessionValid) return;
      if (!_accountSaved || _accountConflict) {
        if (!_accountConflict) setState(() => _stepError = _accountError ?? 'تعذر حفظ المسودة على الحساب.');
        return;
      }
      if (!await _resolveRecoveredDraft()) return;
      if (!mounted || !_sessionValid) return;
      if (submit && _rejectInvalidEnteredSai()) return;
      final preserveSai = _preservesHistoricalSai;
      final acceptedBasis = _currentSaiBasis;
      draft = _isEditing
          ? await repository.updateListing(
              _existing!.id,
              _input(),
              imagePaths: const [],
              editorDraftKey: _draftKey, editorDraftRevision: _draftRevision,
              replaceImages: _replaceImages,
              submitForReview: false,
            )
          : await repository.createListing(
              _input(),
              imagePaths: const [],
              editorDraftKey: _draftKey, editorDraftRevision: _draftRevision,
              submitForReview: false,
            );

      if (!mounted || !_sessionValid) return;
      setState(() {
        _workingDraft = draft;
        _replaceImages = false;
      });
      ref.read(propertyDataRevisionProvider.notifier).state++;
      final acknowledged=await _accountRepository.get(_draftKey);
      if (!mounted || !_sessionValid) return;
      await _clearUploadedTemporaryFiles();
      _adoptAccountDraft(acknowledged);
      _photoOrder.clear(); _removedPhotoKeys.clear(); _remotePhotos.clear(); _localPhotoKeys.clear();
      // The listing request already committed this account checkpoint and its
      // photos. Persist the new revision and property ID on the device only.
      _accountSaved = true;
      _confirmedEditSignature = _editSignature;
      await _writeLocalRecovery(manual: true);
      if (!mounted || !_sessionValid) return;

      // These writes follow the explicit Save/Submit action. Neither editing
      // the percentage nor displaying a preview mutates a server listing.
      if (submit && (_currentSaiBasis != acceptedBasis || _rejectInvalidEnteredSai())) return;
      if (!preserveSai && _hasConfirmedSaiChoice && _isSaiReady) {
        try {
          await repository.configureSai(draft.id,
            choiceBasis: acceptedBasis,
            payer: _purpose == 'rent' ? 'tenant' : 'buyer',
            brokerRatePercent: _fixedSai ? null : _enteredSaiRate,
            amountType: _fixedSai ? 'fixed' : 'percentage',
            fixedAmount: _fixedSai ? _enteredSaiAmount : null,
            deferPlatformTerms: _activeSaiValue > 0);
          if (!mounted || !_sessionValid) return;
          ref.read(propertyDataRevisionProvider.notifier).state++;
        } catch (error) {
          if (mounted && _sessionValid) {
            if (error == PropertySaiIssue.unsupportedPolicy) {
              setState(() {
                _saiPolicy = null;
                _saiPolicyError = PropertySaiIssue.unsupportedPolicy.message;
                _saiServerNeedsUpdate = true;
              });
            }
            _showServerValidation(error);
            _message('حُفظ الإعلان كمسودة. ${propertySaiErrorMessage(error)}');
          }
          return;
        }
      }

      if (submit) {
        if ((!preserveSai && !_hasConfirmedSaiChoice) || !_isSaiReady || _currentSaiBasis != acceptedBasis) {
          setState(() => _stepError = 'راجع اختيار السعي قبل الإرسال.');
          return;
        }
        try {
          final result = await publishListing(context, ref, draft.id);
          if (result == null) return;
          draft = result;
          if (!mounted || !_sessionValid) return;
          ref.read(propertyDataRevisionProvider.notifier).state++;
        } catch (error) {
          if (mounted) {
            if (!_sessionValid) return;
            final message = friendlyApiError(error);
            _showServerValidation(error);
            setState(() => _stepError = 'حُفظ الإعلان كمسودة، لكن تعذر نشره: $message');
            if (message.contains('السعي')) {
              await _refreshSai(draft.id);
            }
          }
          return;
        }
      }

      if (!mounted) return;
      _recoveryFinished = true;
      _recoveryTimer?.cancel();
      await _clearCurrentRecovery();
      if (submit && _recoveryUserId != null) await _recoveryStore.deleteSaved(_recoveryUserId!, _draftKey);
      _message(submit
          ? publicationMessage(draft)
          : draft.reviewStatus == 'returned_for_correction'
              ? 'حُفظت التعديلات. يمكنك إكمال التصحيح وإعادة إرسال الإعلان لاحقًا.'
              : 'تم حفظ الإعلان كمسودة. يمكنك إكماله وإرساله لاحقاً.');
      await Future<void>.delayed(const Duration(milliseconds: 500));
      if (mounted) _finish(draft);
    } catch (error) {
      _accountSaved=false;_needsReconcile=true;
      if (mounted && _sessionValid && !_showServerValidation(error)) {
        setState(() => _stepError = propertySaiErrorMessage(error));
      }
    } finally {
      if (mounted) setState(() => _savingListing = false);
    }
  }

  Future<void> _saveForSaiMaintenance() async {
    if (!mounted || !_sessionValid) return;
    setState(() {
      _saiPolicy = null;
      _saiPolicyError = PropertySaiIssue.unsupportedPolicy.message;
      _saiServerNeedsUpdate = true;
      _draftSavedExplicitly = true;
      _accountSaved = false;
      _pendingAccount = null;
    });
    final saved = await _writeLocalRecovery(manual: true);
    if (mounted && _sessionValid) {
      _message(saved
          ? 'حُفظ تقدمك على الجهاز. ${PropertySaiIssue.unsupportedPolicy.message}'
          : 'تعذر حفظ نسخة الجهاز. بياناتك باقية في المحرر.');
    }
  }

  void _finish(PropertyDetails property) {
    setState(()=>_allowExit=true);
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      if (_startedAsEditing) { Navigator.of(context).pop(property); }
      else { context.go('/my-listings'); }
    });
  }

  Future<void> _preview() async {
    if (_previewOpen || _busy || !_sessionValid || _rejectInvalidEnteredSai()) return;
    final validation = _validateCore();
    if (validation != null) {
      setState(() => _stepError = validation);
      return;
    }

    FocusScope.of(context).unfocus();
    final isAndroid = Theme.of(context).platform == TargetPlatform.android;
    _previewOpen = true;
    bool? submit;
    var previewClosed = false;
    Future<void>? hidingNavigation;
    try {
      submit = await AppBottomSheet.show<bool>(
        context,
        builder: (sheetContext) {
          if (isAndroid && hidingNavigation == null && !previewClosed) {
            final route = ModalRoute.of(sheetContext);
            WidgetsBinding.instance.addPostFrameCallback((_) {
              if (previewClosed || hidingNavigation != null || !mounted ||
                  !_sessionValid || route?.isCurrent != true) {
                return;
              }
              hidingNavigation = _setPreviewNavigationHidden(true);
            });
          }
          return _previewContent(sheetContext);
        },
      );
    } finally {
      previewClosed = true;
      final hiding = hidingNavigation;
      if (hiding != null) {
        await hiding;
        await _setPreviewNavigationHidden(false);
      }
      _previewOpen = false;
    }
    if (mounted && submit == true) await _persist(submit: true);
  }

  Future<void> _setPreviewNavigationHidden(bool hidden) async {
    try {
      await _previewNavigation.invokeMethod<void>('setHidden', {'hidden': hidden});
    } on MissingPluginException {
      // The preview still uses the safe area if the native channel is absent.
    } on PlatformException {
      // A device may leave the system navigation visible in some window modes.
    }
  }

  Widget _previewContent(BuildContext sheetContext) => AppDirectionality(

    child: SafeArea(
      top: false,
      child: Padding(
        padding: EdgeInsetsDirectional.fromSTEB(
          AppLayout.compactPageGutter,
          AppSpacing.s16,
          AppLayout.compactPageGutter,
          MediaQuery.viewInsetsOf(sheetContext).bottom + AppSpacing.s24,
        ),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Flexible(
              child: SingleChildScrollView(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: _previewSummary(sheetContext),
                ),
              ),
            ),
            const SizedBox(height: AppSpacing.s8),
            TextButton.icon(
              key: const ValueKey('listing-copy-text'),
              onPressed: _copyListingText,
              icon: const EbrokerIcon(Icons.copy_outlined, size: 18),
              label: const AppText('نسخ نص الإعلان'),
            ),
          ],
        ),
      ),
    ),
  );

  List<Widget> _previewSummary(BuildContext sheetContext) => [
    const AppSectionHeader(
      title: 'معاينة قبل الإرسال',
      subtitle: 'هذه المعاينة لا تحفظ ولا تغيّر حالة الإعلان.',
    ),
    const SizedBox(height: AppSpacing.s16),
    if (_imagePaths.isNotEmpty)
      ClipRRect(
        borderRadius: BorderRadius.circular(AppRadii.card),
        child: Image.file(
          File(_imagePaths.first),
          height: 210,
          width: double.infinity,
          fit: BoxFit.cover,
          errorBuilder: (_, __, ___) => const SizedBox(
            height: 160,
            child: Center(child: EbrokerIcon(Icons.broken_image_outlined)),
          ),
        ),
      )
    else if (_existing?.mainImage != null)
      ClipRRect(
        borderRadius: BorderRadius.circular(AppRadii.card),
        child: SizedBox(height: 210, width: double.infinity,
          child: AdaptivePropertyPhoto(url: _existing!.mainImage!, authenticated: _existing!.status != 'published')),
      ),
    const SizedBox(height: AppSpacing.s16),
    Text(_title.text.trim(),
        style: Theme.of(context).textTheme.headlineSmall),
    const SizedBox(height: AppSpacing.s8),
    Text(
      _priceSummaryText,
      style: Theme.of(context).textTheme.titleLarge?.copyWith(
            color: Theme.of(context).colorScheme.primary,
          ),
    ),
    const SizedBox(height: AppSpacing.s12),
    _SummaryRow(
        label: 'الغرض',
        value: _purpose == 'sale' ? 'للبيع' : 'للإيجار'),
    _SummaryRow(label: 'النوع', value: _typeLabels[_type] ?? _type),
    if (!_isRentalApartment && _area.text.trim().isNotEmpty) _SummaryRow(
        label: 'المساحة',
        value: '${_area.text.trim()} ${propertyAreaUnitLabel(_areaUnit)}'),
    if (_isSaiReady) _SummaryRow(label: 'السعي', value: _saiDisplayText),
    _SummaryRow(label: 'الموقع', value: _composedAddress),
    if (_description.text.trim().isNotEmpty) ...[
      const SizedBox(height: AppSpacing.s12),
      Text(_description.text.trim()),
    ],
    if (_purpose == 'rent' && _rentalConditions.isNotEmpty) ...[
      const SizedBox(height: AppSpacing.s12),
      AppText('شروط الإيجار', style: Theme.of(context).textTheme.titleMedium),
      for (final condition in _rentalConditions) Text(rentalConditionSummary(condition)),
    ],
    const SizedBox(height: AppSpacing.s20),
    if (_validateForSubmit() == null) ...[
      AppButton(key: const ValueKey('listing-preview-submit'), label: _submitLabel,
        onPressed: () => Navigator.pop(sheetContext, true), expand: true),
      const SizedBox(height: 8),
    ],
    AppButton(
      label: 'إغلاق المعاينة',
      style: AppButtonStyle.outlined,
      onPressed: () => Navigator.pop(sheetContext),
      expand: true,
    ),
  ];

  void _onPriceChanged() {
    if (!mounted) return;
    setState(() {
      if (_recoveryReady && ((_confirmedSaiBasis != null && !_hasConfirmedSaiChoice) ||
          (_historicalSai != null && !_saiTouched && !_preservesHistoricalSai))) {
        _clearSaiChoice();
      }
    });
  }

  void _editHistoricalSai() {
    setState(() {
      _saiAmountType = 'fixed';
      _clearSaiChoice();
    });
    if (_saiPolicy == null) unawaited(_loadSaiPolicy());
  }

  Future<void> _loadSaiPolicy() async {
    final request = ++_saiPolicyRequest;
    final purpose = _purpose;
    if (mounted) setState(() { _saiPolicy = null; _saiPolicyError = null; });
    try {
      final policy = await ref.read(propertyRepositoryProvider).saiPolicy(purpose);
      if (mounted && _sessionValid && request == _saiPolicyRequest && purpose == _purpose) {
        setState(() {
          _saiPolicy = policy;
          _saiServerNeedsUpdate = false;
        });
      }
    } catch (error) {
      if (mounted && _sessionValid && request == _saiPolicyRequest) {
        setState(() {
          _saiPolicyError = propertySaiErrorMessage(error);
          if (error == PropertySaiIssue.unsupportedPolicy) {
            _saiServerNeedsUpdate = true;
            _pendingAccount = null;
          }
        });
      }
    }
  }

  Future<void> _refreshSai(int propertyId) async {
    try {
      final envelope =
          await ref.read(propertyRepositoryProvider).saiForEditor(propertyId);
      if (mounted) { setState(() {
        _existingSaiLoaded = true;
        final management = envelope.management;
        if (management != null && management.purpose == _purpose && !_saiTouched && !_hasRecoveredSai) {
          final confirmed = management.confirmedFor(_purpose, _currency, _effectivePrice);
          _historicalSai = confirmed ? management : null;
          if (!confirmed) { _confirmedSaiBasis = null; _saiAmount.clear(); _saiRate.clear(); return; }
          _confirmedSaiBasis = _currentSaiBasis;
          _saiAmountType = management.configured ? management.selectionAmountType ?? management.amountType : 'fixed';
          _saiAmount.text = (management.fixedAmount ?? (management.selectionAmountType == 'fixed' && management.sourceMode == 'platform_fallback' ? 0 : null))?.toString() ?? '';
          final recordedRate = management.requestedBrokerRatePercent ?? (management.configured ? management.saiRatePercent : null);
          _saiRate.text = recordedRate?.toString() ?? '';
          _saiAccepted = management.platformTermsStatus == 'accepted';
        }
      }); }
    } catch (_) {
      // Keep local edits and the separate policy retry available.
    }
  }

  Future<void> _pickLandBoundary() async {
    final latitude = _latitude;
    final longitude = _longitude;
    if (latitude == null || longitude == null) {
      _message('حدد موقع الأرض أولاً.');
      return;
    }
    final selection =
        await Navigator.of(context).push<PropertyLandBoundarySelection>(
      MaterialPageRoute(
          builder: (_) => PropertyLandBoundaryPickerScreen(
                initialLatitude: latitude,
                initialLongitude: longitude,
                initialBoundary: _landBoundaryGeoJson,
              )),
    );
    if (selection != null && mounted) {
      setState(() => _landBoundaryGeoJson = selection.geoJson);
    }
  }

  Future<bool> _confirmListingTypeChange(String type) async {
    if (!mounted || !_sessionValid || _busy || _persistStarting) return false;
    final currentType = _type;
    if (ListingPhotoCheck.usesSamePhotoLabels(currentType, type) || _photoKeys.isEmpty) return true;
    final confirmed = await AppDialog.show<bool>(
      context,
      title: 'تغيير نوع العقار؟',
      content: const AppText('النوع الجديد يحتاج صورًا مناسبة له. عند تغيير النوع ستُزال الصور الحالية من مسودة الإعلان.'),
      actions: [
        TextButton(onPressed: () => Navigator.pop(context, false), child: const AppText('إلغاء')),
        EbrokerFilledButton(onPressed: () => Navigator.pop(context, true), child: const AppText('تغيير النوع وإزالة الصور')),
      ],
    );
    return confirmed == true && mounted && _sessionValid && !_busy &&
        !_persistStarting && _type == currentType;
  }

  void _applyListingType(String type) {
    if (_type != type) {
      _wholeFloor = false;
      _pendingWholeFloorType = null;
      if (!ListingPhotoCheck.usesSamePhotoLabels(_type, type)) {
        final photos = _photoKeys;
        if (photos.isNotEmpty) {
          for (final key in photos) {
            _photoCancels[key]?.cancel('Listing type changed');
            _photoStates.remove(key);
            _photoErrors.remove(key);
            _photoProgress.remove(key);
            _retryPhotoKeys.remove(key);
          }
          final paths = List<String>.of(_imagePaths);
          _removedPhotoKeys.addAll(photos);
          _replaceImages = true;
          _photoOrder.clear();
          _checkedPhotoTypes.clear();
          _imagePaths.clear();
          _localPhotoKeys.removeWhere((path, key) => photos.contains(key));
          unawaited(_discardTemporaryListingPhotos(paths));
        }
      }
    }
    _type = type;
    _typeConfirmed = true;
  }

  Future<void> _discardTemporaryListingPhotos(List<String> paths) async {
    try {
      await _mediaPicker.clearTemporaryFiles(paths.where((path) => !ListingRecoveryStore.isSavedMedia(path)));
    } catch (_) {}
  }

  Future<void> _pickImages({String? replacing, bool resume = false}) async {
    if (_busy || _persistStarting || !_sessionValid) return;
    final type = _type;
    var picked = const <String>[];
    final kept = <String>{};
    super.setState(() => _checkingPhotos = true);
    try {
      picked = await _mediaPicker.pickImages();
      if (!mounted || !_sessionValid || _type != type || picked.isEmpty) return;
      final available = replacing == null ? (12 - _photoKeys.length).clamp(0, 12) : 1;
      final accepted = <String>[];
      final messages = <String>{};
      for (final path in picked) {
        if (accepted.length == available) {
          if (replacing == null) messages.add('الحد الأقصى للإعلان هو 12 صورة.');
          break;
        }
        final issue = await _checkListingPhoto(path, type);
        if (!mounted || !_sessionValid || _type != type) return;
        if (issue == null) {
          accepted.add(path);
        } else {
          messages.add(issue.message);
        }
      }
      if (accepted.isNotEmpty) {
        if (replacing == null) {
          setState(() => _imagePaths = [..._imagePaths, ...accepted]);
        } else {
          final order = List<String>.of(_photoKeys);
          final index = order.indexOf(replacing);
          if (index < 0) return;
          final path = accepted.single;
          final prior = _uploadStates[replacing];
          final sameUpload = resume && prior?['status'] == 'issued' &&
              prior?['sha256'] == await ResumableListingUpload.fingerprint(File(path));
          if (!mounted || !_sessionValid || _type != type) return;
          final key = sameUpload ? replacing : newListingDraftKey();
          _photoCancels[replacing]?.cancel('Image replaced');
          setState(() {
            final old = _localPath(replacing);
            if (old != null) {
              _imagePaths.remove(old);
              _checkedPhotoTypes.remove(old);
            }
            if (!sameUpload) _removedPhotoKeys.add(replacing);
            _localPhotoKeys[path] = key;
            _imagePaths.add(path);
            _photoStates[key] = 'queued';
            order[index] = key;
            _photoOrder = order;
          });
        }
        kept.addAll(accepted);
      }
      if (messages.isNotEmpty) _message(messages.join('\n'));
      if (replacing != null && kept.isNotEmpty) await _saveRecovery();
    } on PlatformException {
      if (mounted && _sessionValid) _message('تعذر فتح معرض الصور على هذا الجهاز.');
    } catch (_) {
      if (mounted && _sessionValid) _message('تعذر اختيار الصور.');
    } finally {
      final discarded = picked.where((path) => !kept.contains(path));
      _checkedPhotoTypes.removeWhere((path, _) => discarded.contains(path));
      try {
        await _mediaPicker.clearTemporaryFiles(discarded);
      } catch (_) {}
      if (mounted) super.setState(() => _checkingPhotos = false);
    }
  }

  Future<void> _removeDraftPhoto(String key) async {
    _photoCancels[key]?.cancel('Image removed');
    final paths = _localPhotoKeys.entries.where((e)=>e.value==key).map((e)=>e.key).toList();
    setState(() {
      _removedPhotoKeys.add(key);
      _photoOrder.remove(key);
      _imagePaths.removeWhere(paths.contains);
      _checkedPhotoTypes.removeWhere((path, _) => paths.contains(path));
    });
    if (_uploadStates.containsKey(key) && !_accountSyncing && !_accountConflict) {
      try {
        final draft = await _accountRepository.removeImage(_draftKey,key,_draftRevision);
        if (mounted && _sessionValid) super.setState(() => _adoptAccountDraft(draft));
      } catch (error) {
        if (mounted && _sessionValid) _message(friendlyApiError(error));
      }
    }
    await _saveRecovery();
    try { await _mediaPicker.clearTemporaryFiles(paths); } catch (_) {}
  }

  Future<ListingPhotoIssue?> _checkListingPhoto(String path, String type) async {
    if (_checkedPhotoTypes[path] == type) return null;
    final issue = await _photoCheck.validate(path, type);
    if (!_disposed && issue == null) _checkedPhotoTypes[path] = type;
    return issue;
  }

  bool _locationRequestCurrent(int? actor, int epoch) => mounted && _sessionValid &&
    Stage6SecureSessionStore.instance.sessionEpoch == epoch &&
    actor == ref.read(authControllerProvider).asData?.value?.id;

  Future<void> _selectOnMap() => _selectLocation();
  Future<void> _selectLocation({bool useCurrent = false}) async {
    if (_busy || _selectingLocation || _resolvingLocation || !_sessionValid) return;
    final actor = ref.read(authControllerProvider).asData?.value?.id;
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    setState(() {
      _selectingLocation = true; _locationError = null;
    });
    try {
      // The explicit current-location action now accepts the real GPS fix in
      // one step. Manual map selection keeps its own explicit confirmation.
      final PropertyLocationSelection? selection;
      if (useCurrent) {
        selection = await ref.read(propertyCurrentLocationProvider)();
      } else {
        selection = await ref.read(propertyLocationPickerProvider)(context,
          initialLatitude: _latitude, initialLongitude: _longitude);
      }
      final point = selection;
      if (!_locationRequestCurrent(actor, epoch) || point == null) return;
      if (!hasValidPropertyCoordinates(point.latitude, point.longitude)) {
        throw StateError('Invalid property point');
      }
      setState(() {
        if (_latitude != point.latitude || _longitude != point.longitude) _landBoundaryGeoJson = null;
        final city = point.address.governorate;
        if (city != null && _normalizedName(city) != _normalizedName(_governorate.text)) {
          _city.text = point.address.city ?? ''; _district.text = point.address.district ?? ''; _neighborhood.text = point.address.neighborhood ?? ''; _street.text = point.address.street ?? '';
        }
        _latitude = point.latitude; _longitude = point.longitude; _stepError = null;
        _locationMethod = useCurrent ? 'gps' : point.method; _locationAccuracyMetres = point.accuracyMetres; _locationReducedAccuracy = point.reducedAccuracy;
        _addressContext = point.address;
      });
      await _fillAddress(point.address, point.latitude, point.longitude, resolveMissing: useCurrent);
      if (_locationRequestCurrent(actor, epoch)) { unawaited(_saveRecovery()); }
    } on PlatformException catch (error) {
      if (!_locationRequestCurrent(actor, epoch)) return;
      final opened = await ref.read(propertyLocationSettingsProvider)(error.code);
      if (!_locationRequestCurrent(actor, epoch)) return;
      setState(() => _locationError = opened
        ? 'بعد تفعيل الموقع، اضغط على تحديد موقعي الحالي مجددًا.'
        : error.message ?? 'تعذر تحديد الموقع الحالي. اختر النقطة على الخريطة.');
    } catch (_) {
      if (_locationRequestCurrent(actor, epoch)) setState(() => _locationError = 'تعذّر تحديد الموقع الحالي. اختر النقطة على الخريطة.');
    } finally { if (mounted) setState(() => _selectingLocation = false); }
  }

  Future<void> _fillAddress(
    PropertyLocationAddress initial,
    double latitude,
    double longitude, {bool resolveMissing = true}
  ) async {
    final actor = ref.read(authControllerProvider).asData?.value?.id;
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final controllers = [_governorate, _city, _district, _neighborhood, _street];
    final before = controllers.map((c) => c.text).toList();
    setState(() => _resolvingLocation = true);
    try {
      var address = initial;
      if (resolveMissing && !address.isComplete) {
        final resolved = await ref
            .read(propertyRepositoryProvider)
            .resolveLocationAddress(latitude: latitude, longitude: longitude)
            .timeout(const Duration(seconds: 8));
        address = address.mergeFallback(resolved);
      }
      if (!_locationRequestCurrent(actor, epoch) || _latitude != latitude || _longitude != longitude) return;
      setState(() {
        final values = [address.governorate, address.city, address.district, address.neighborhood, address.street];
        for (var i = 0; i < controllers.length; i++) { if (values[i] != null && controllers[i].text == before[i]) controllers[i].text = values[i]!; }
        _addressContext = address;
        if (address.isEmpty) _locationError = 'النقطة مؤكدة. لم يرجع المصدر عنوانًا؛ أكمله يدويًا.';
      });
    } catch (_) {
      if (_locationRequestCurrent(actor, epoch)) {
        setState(() => _locationError = 'تم تثبيت الموقع. تعذّر جلب العنوان تلقائيًا؛ أكمله يدويًا.');
      }
    } finally {
      if (mounted) setState(() => _resolvingLocation = false);
    }
  }

  Future<void> _suggestLandmarks() async {
    if (!_hasLocation || _landmarksBusy || _busy) return;
    final latitude = _latitude!, longitude = _longitude!;
    final actor = ref.read(authControllerProvider).asData?.value?.id, epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    setState(() => _landmarksBusy = true);
    try {
      PropertyLocationAddress address;
      try { address = await ref.read(propertyRepositoryProvider).resolveLocationAddress(latitude: latitude, longitude: longitude, includeLandmarks: true); }
      catch (_) { address = const PropertyLocationAddress(providerStatus: 'unavailable'); }
      if (!_locationRequestCurrent(actor, epoch) || _latitude != latitude || _longitude != longitude) return;
      if (!mounted) return;
      final text = await AppBottomSheet.show<String>(context, builder: (_) => LocationLandmarkReviewSheet(landmarks: address.landmarks));
      if (!_locationRequestCurrent(actor, epoch) || _latitude != latitude || _longitude != longitude || text == null) return;
      setState(() { _description.text = appendDictation(_description.text, text); });
    } finally { if (mounted) setState(() => _landmarksBusy = false); }
  }

  Future<void> _clearUploadedTemporaryFiles() async {
    final paths = _imagePaths;
    _imagePaths = <String>[];
    _replaceImages = false;
    try {
      await _mediaPicker.clearTemporaryFiles(paths.where((path) => !ListingRecoveryStore.isSavedMedia(path)));
    } catch (_) {}
  }

  String get _composedAddress => PropertyLocationAddress(
        governorate: _governorate.text,
        city: _city.text, district: _district.text, neighborhood: _neighborhood.text,
        street: _street.text,
      ).combined;

  int? _optionalInt(TextEditingController controller) {
    final value = controller.text.trim();
    return value.isEmpty ? null : int.tryParse(value);
  }

  String _normalizedName(String value) {
    var text = value.trim().toLowerCase();
    const replacements = <String, String>{
      'أ': 'ا',
      'إ': 'ا',
      'آ': 'ا',
      'ى': 'ي',
      'ؤ': 'و',
      'ئ': 'ي',
      'ة': 'ه',
    };
    for (final entry in replacements.entries) {
      text = text.replaceAll(entry.key, entry.value);
    }
    text = text.replaceAll(RegExp(r'[\u064B-\u065F\u0670\u0640]'), '');
    return text.replaceAll(RegExp(r'\s+'), ' ');
  }

  void _message(String message) {
    if (!mounted) return;
    ScaffoldMessenger.of(context)
      ..clearSnackBars()
      ..showSnackBar(SnackBar(content: Text(message), duration: const Duration(seconds: 2)));
  }
}

class _BottomBar extends StatelessWidget {
  const _BottomBar({required this.children});

  final List<Widget> children;

  @override
  Widget build(BuildContext context) {
    return Material(
      elevation: AppElevation.floating,
      color: Theme.of(context).colorScheme.surface,
      child: SafeArea(
        top: false,
        child: Padding(
          padding: const EdgeInsetsDirectional.fromSTEB(
            20,
            10,
            20,
            16,
          ),
          child: Row(children: children),
        ),
      ),
    );
  }
}

class _FinalActionsBar extends StatelessWidget {
  const _FinalActionsBar({
    required this.busy,
    required this.onPrevious,
    required this.onPreview,
    required this.onSaveDraft,
    required this.onSubmit,
    required this.primaryLabel,
    this.primaryIcon = Icons.send_outlined,
    this.saveLabel,
  });

  final bool busy;
  final String primaryLabel;
  final IconData primaryIcon;
  final String? saveLabel;
  final VoidCallback onPrevious, onPreview, onSaveDraft, onSubmit;

  @override
  Widget build(BuildContext context) => Material(
    color: Theme.of(context).colorScheme.surface,
    elevation: AppElevation.floating,
    child: SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsetsDirectional.fromSTEB(18, 10, 18, 12),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            if (saveLabel case final label?) ...[
              EbrokerStepButton(
                label: label,
                style: AppButtonStyle.outlined,
                onPressed: busy ? null : onSaveDraft,
                expand: true,
              ),
              const SizedBox(height: AppSpacing.s8),
            ],
            Row(children: [
              Expanded(child: EbrokerStepButton(
                label: 'السابق',
                style: AppButtonStyle.outlined,
                onPressed: busy ? null : onPrevious,
                expand: true,
              )),
              const SizedBox(width: 8),
              Expanded(flex: 2, child: EbrokerStepButton(
                label: primaryLabel,
                icon: primaryIcon,
                loading: busy,
                onPressed: busy ? null : onSubmit,
                expand: true,
              )),
              const SizedBox(width: 8),
              PopupMenuButton<String>(
                tooltip: 'خيارات المسودة',
                enabled: !busy,
                icon: const EbrokerIcon(Icons.more_horiz, size: 22),
                onSelected: (action) {
                  if (action == 'save') onSaveDraft();
                  if (action == 'preview') onPreview();
                },
                itemBuilder: (_) => [
                  if (saveLabel == null)
                    PopupMenuItem(
                      value: 'save',
                      child: Semantics(
                        label: 'حفظ مسودة',
                        excludeSemantics: true,
                        child: const AppText('حفظ مسودة'),
                      ),
                    ),
                  PopupMenuItem(
                    value: 'preview',
                    child: Semantics(
                      label: 'معاينة',
                      excludeSemantics: true,
                      child: const AppText('معاينة'),
                    ),
                  ),
                ],
              ),
            ]),
          ],
        ),
      ),
    ),
  );
}

class _SummaryRow extends StatelessWidget {
  const _SummaryRow({required this.label, required this.value});

  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: AppSpacing.s4),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          SizedBox(
            width: 92,
            child: Text(label, style: Theme.of(context).textTheme.labelLarge),
          ),
          const SizedBox(width: AppSpacing.s8),
          Expanded(child: Text(value.isEmpty ? '—' : value)),
        ],
      ),
    );
  }
}
