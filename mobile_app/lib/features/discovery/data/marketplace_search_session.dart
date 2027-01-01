import 'dart:async';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../account/data/auth_controller.dart';
import '../../properties/data/property_repository.dart';
import '../../properties/domain/property_details.dart';
import '../domain/governorate_search.dart';
import '../domain/smart_search_filters.dart';
import 'ai_repository.dart';
import 'discovery_location.dart';
import 'governorate_map_scope.dart';
import 'marketplace_repository.dart';
import 'smart_search_session.dart';

SmartSearchSession _results(Ref ref, {bool forMap = false, String? lockedGovernorateCode}) {
  ref.watch(authControllerProvider.select((value) =>
    (value.asData?.value?.id, Stage6SecureSessionStore.instance.sessionEpoch)));
  return SmartSearchSession(ref.watch(aiRepositoryProvider), ref.watch(propertyRepositoryProvider),
    mapResults: forMap, traceMapResults: forMap, retainMapRowsOnUnknownFailure: forMap,
    lockedGovernorateCode: lockedGovernorateCode);
}
final homeSearchResultsProvider = StateNotifierProvider<SmartSearchSession, SmartSearchState>(_results);
final marketplaceMapResultsProvider = StateNotifierProvider<SmartSearchSession, SmartSearchState>(
  (ref) => _results(ref, forMap: true));
final scopedMarketplaceMapResultsProvider =
    StateNotifierProvider.family<SmartSearchSession, SmartSearchState, String>(
  (ref, code) => _results(ref, forMap: true, lockedGovernorateCode: code));

/// The map edits a child copy while open. On an authorized return its latest
/// criteria become the parent listing criteria (owner decision 2027-01-01).
class MarketplaceSearchUi {
  const MarketplaceSearchUi({this.draftQuery = '', this.submittedQuery = '',
    this.criteria = const SmartSearchFilters(), this.active = false,
    this.editing = false, this.mapOpen = false, this.landUse = '', this.mapEditor});
  final String draftQuery, submittedQuery, landUse;
  final SmartSearchFilters criteria;
  final bool active, editing, mapOpen;
  final MarketplaceSearchUi? mapEditor;
  MarketplaceSearchUi copyWith({String? draftQuery, String? submittedQuery,
    SmartSearchFilters? criteria, bool? active, bool? editing, bool? mapOpen, String? landUse,
    MarketplaceSearchUi? mapEditor, bool clearMapEditor = false}) => MarketplaceSearchUi(
      draftQuery: draftQuery ?? this.draftQuery, submittedQuery: submittedQuery ?? this.submittedQuery,
      criteria: criteria ?? this.criteria, active: active ?? this.active,
      editing: editing ?? this.editing, mapOpen: mapOpen ?? this.mapOpen, landUse: landUse ?? this.landUse,
      mapEditor: clearMapEditor ? null : mapEditor ?? this.mapEditor);
}

class MarketplaceSearchController extends StateNotifier<MarketplaceSearchUi> {
  MarketplaceSearchController(this.home, this.map, this.location, {this.refreshLocation}) : super(const MarketplaceSearchUi());
  final SmartSearchSession home, map;
  final HomeLocation Function() location;
  final Future<HomeLocation>? Function()? refreshLocation;
  HomeLocation? _searchLocation;
  int _homeSubmitGeneration = 0, _mapSubmitGeneration = 0;
  String _lastSubmit = '', _lastMapSubmit = '';
  bool _mapActive = false;
  int _mapJourney = 0, _mapResultsJourney = 0;
  bool get active => state.active || _mapActive;
  int get mapJourneyToken => _mapJourney;
  bool isMapJourneyCurrent(int token) => mounted && _mapActive && token == _mapJourney;
  MarketplaceSearchUi uiFor({bool onMap = false}) {
    if (!onMap || !_mapActive) return state;
    final editor = state.mapEditor ?? state;
    // A user-drawn/visible map area replaces the inherited province context.
    // Its chips and editor must describe the same scope as the actual request.
    return map.snapshot.filters.hasMapArea &&
            (editor.criteria.values.containsKey('governorate') || editor.criteria.values.containsKey('governorate_code'))
        ? editor.copyWith(criteria: editor.criteria.without('governorate'))
        : editor;
  }

  bool _canEdit(bool onMap) => mounted && (!onMap || _mapActive);
  void _setUi(MarketplaceSearchUi value, {required bool onMap}) {
    if (!_canEdit(onMap)) return;
    state = onMap ? state.copyWith(mapEditor: value) : value;
  }

  SmartSearchFilters _filters({required String text, bool onMap = false, bool preferMapScope = false}) {
    final editor = uiFor(onMap: onMap);
    final homeLocation = location();
    final currentLocation = homeLocation.manual ? homeLocation : _searchLocation ?? homeLocation;
    final spatial = editor.criteria.hasMapArea
      ? {for (final e in editor.criteria.values.entries) if (SmartSearchFilters.mapFields.contains(e.key)) e.key: e.value}
      : onMap && map.snapshot.filters.hasMapArea
      ? {for (final e in map.snapshot.filters.values.entries) if (SmartSearchFilters.mapFields.contains(e.key) ||
          const ['governorate', 'governorate_code'].contains(e.key)) e.key: e.value}
      : onMap && map.snapshot.filters.values.keys.any((key) => const ['governorate', 'governorate_code'].contains(key))
        ? {for (final e in map.snapshot.filters.values.entries) if (const ['governorate', 'governorate_code'].contains(e.key)) e.key: e.value}
        : currentLocation.provinceSearchContext;
    final criteria = Map<String, dynamic>.from(editor.criteria.values);
    if (onMap && map.snapshot.filters.hasMapArea) {
      criteria.remove('governorate'); criteria.remove('governorate_code');
    }
    final place = _requestedProvince(text, onMap: onMap);
    final query = GovernorateSearch.listingFilters(text, place);
    if (preferMapScope) { query.remove('governorate'); query.remove('governorate_code'); }
    // The editor's explicit type/purpose applies to the ordinary keyword
    // search. A requested province replaces its inherited province.
    final keyword = query.remove('search') as String?;
    final words = [if (keyword != null) keyword, if (editor.landUse.isNotEmpty) editor.landUse].join(' ');
    final filters = {...spatial, ...query, ...criteria};
    if (!preferMapScope) place?.applyTo(filters);
    if (words.isNotEmpty) filters['search'] = words;
    final result = SmartSearchFilters.fromMap(filters);
    return onMap ? map.constrainFilters(result) : result;
  }

  GovernorateSearch? _requestedProvince(String text, {required bool onMap}) {
    final place = GovernorateSearch.inRequest(text);
    final locked = onMap ? map.lockedGovernorateCode : null;
    return locked == null || place?.code == locked ? place : null;
  }

  SmartSearchFilters suggestionFilters({bool onMap = false}) => _filters(text: uiFor(onMap: onMap).draftQuery, onMap: onMap);
  void restoreOfflineHomeCriteria(SmartSearchFilters filters) {
    if (state.active || state.criteria.values.isNotEmpty) return;
    final values = Map<String, dynamic>.from(filters.values)
      ..removeWhere((key, _) => SmartSearchFilters.mapFields.contains(key) ||
          const ['governorate', 'governorate_code', 'search'].contains(key));
    state = state.copyWith(criteria: SmartSearchFilters.fromMap(values));
  }

  Future<void> restoreOfflineSession(Map<String, dynamic> saved,
      {bool Function()? current}) async {
    if (state.active || state.draftQuery.isNotEmpty || home.snapshot.started || current?.call() == false) return;
    final criteria = SmartSearchFilters.fromMap(Map<String, dynamic>.from(saved['criteria'] as Map? ?? const {}));
    state = MarketplaceSearchUi(criteria: criteria, active: saved['active'] == true,
      submittedQuery: saved['submitted']?.toString() ?? '', draftQuery: saved['draft']?.toString() ?? '',
      landUse: saved['land_use']?.toString() ?? '', mapOpen: state.mapOpen, mapEditor: state.mapEditor);
    final raw = saved['home_filters'];
    if (raw is! Map || saved['home_started'] != true || current?.call() == false) return;
    final savedFilters = Map<String, dynamic>.from(raw);
    final savedProvince = savedFilters['governorate_code'];
    if (savedProvince is String && savedProvince.startsWith('YE-')) {
      final province = GovernorateSearch.canonical(savedFilters['governorate']?.toString());
      if (GovernorateSearch.inRequest(province ?? '') case final region?) {
        savedFilters.addAll(region.filters);
        if (GovernorateSearch.canonical(savedFilters['search']?.toString()) == province) {
          savedFilters.remove('search');
        }
      }
    }
    final filters = SmartSearchFilters.fromMap(savedFilters);
    await home.replaceManually(filters);
    if (!mounted || current?.call() == false || !home.mounted) return;
    final pages = (saved['home_pages'] as num? ?? 1).toInt().clamp(1, 8);
    for (var page = 1; page < pages && current?.call() != false && home.mounted &&
        home.snapshot.more && home.snapshot.resultsError == null && home.snapshot.filters.sameAs(filters); page++) {
      await home.search(more: true);
    }
    if (mounted && current?.call() != false && home.mounted && home.snapshot.started && home.snapshot.resultsError == null) {
      _lastSubmit = home.snapshot.filters.signature;
    }
    // Historical map checkpoints remain cached data, not a resumed temporary
    // editor. A new map entry always copies the current parent Home criteria.
  }

  void locationChanged() {
    _searchLocation = null;
    ++_homeSubmitGeneration;
    final next = Map<String, dynamic>.from(state.criteria.values)
      ..removeWhere((key, _) => SmartSearchFilters.mapFields.contains(key) || const ['governorate','governorate_code'].contains(key));
    state = state.copyWith(criteria: SmartSearchFilters.fromMap(next));
    _lastSubmit = '';
    if (state.active || home.snapshot.started) unawaited(submit(force: true));
  }
  void begin({bool onMap = false}) {
    if (_canEdit(onMap)) _setUi(uiFor(onMap: onMap).copyWith(active: true, editing: true), onMap: onMap);
  }
  void edit(String text, {bool onMap = false}) {
    if (_canEdit(onMap)) _setUi(uiFor(onMap: onMap).copyWith(draftQuery: text, active: true, editing: true), onMap: onMap);
  }
  void stopEditing({bool onMap = false}) {
    if (_canEdit(onMap)) _setUi(uiFor(onMap: onMap).copyWith(editing: false), onMap: onMap);
  }
  void leaveHomeSearch() {
    ++_homeSubmitGeneration;
    if (mounted) state = state.copyWith(active: false, editing: false);
  }

  void prepareSearch({String? type}) {
    if (type == null) {
      state = state.copyWith(active: true, editing: state.draftQuery.trim() != state.submittedQuery);
      return;
    }
    final changed = state.criteria.values['type'] != type || state.criteria.values.containsKey('types');
    final next = Map<String, dynamic>.from(state.criteria.values)..remove('type')..remove('types');
    next['type'] = type;
    state = state.copyWith(active: true, criteria: SmartSearchFilters.fromMap(next),
      editing: state.draftQuery.trim() != state.submittedQuery);
    if (changed) { _lastSubmit = ''; home.reset(); }
  }

  void choosePurpose(String? purpose, {bool onMap = false}) {
    if (!_canEdit(onMap) || (purpose != null && !const ['rent', 'sale'].contains(purpose))) return;
    final editor = uiFor(onMap: onMap);
    if (editor.criteria.values['purpose'] == purpose) return;
    final next = Map<String, dynamic>.from(editor.criteria.values)..remove('purpose');
    if (purpose != null) next['purpose'] = purpose;
    _chooseScope(SmartSearchFilters.fromMap(next), onMap: onMap);
  }
  void chooseType(String type, {bool onMap = false}) {
    if (_canEdit(onMap)) _chooseScope(uiFor(onMap: onMap).criteria.toggleType(type), onMap: onMap);
  }
  void _chooseScope(SmartSearchFilters filters, {bool onMap = false}) {
    if (!_canEdit(onMap)) return;
    final editor = uiFor(onMap: onMap);
    if (filters.sameAs(editor.criteria)) return;
    _setUi(editor.copyWith(criteria: filters, landUse: filters.values['type'] == 'land' ? editor.landUse : ''), onMap: onMap);
    if (onMap) {
      _lastMapSubmit = '';
      unawaited(submit(force: true, onMap: true, criteriaChange: true));
    } else {
      _lastSubmit = '';
      if (home.snapshot.started) {
        final next = _filters(text: state.submittedQuery);
        _lastSubmit = next.signature;
        unawaited(home.replaceManually(next));
      }
    }
  }

  Future<void> submit({bool force = false, bool onMap = false, bool criteriaChange = false}) async {
    if (!_canEdit(onMap)) return;
    final editor = uiFor(onMap: onMap), session = onMap ? map : home;
    if (editor.draftQuery.trim().length > 120) return;
    final generation = onMap ? ++_mapSubmitGeneration : ++_homeSubmitGeneration;
    final journey = _mapJourney, epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final revision = session.snapshot.revision;
    bool stillCurrent() => _canEdit(onMap) && (!onMap || journey == _mapJourney) &&
        generation == (onMap ? _mapSubmitGeneration : _homeSubmitGeneration) &&
        epoch == Stage6SecureSessionStore.instance.sessionEpoch && session.snapshot.revision == revision &&
        uiFor(onMap: onMap).criteria.sameAs(editor.criteria) &&
        uiFor(onMap: onMap).draftQuery == editor.draftQuery;
    final mapScoped = onMap && (map.snapshot.filters.hasMapArea ||
        map.snapshot.filters.values.containsKey('governorate') || map.snapshot.filters.values.containsKey('governorate_code'));
    // The map owns its camera/area. Attribute edits must not wait on a new
    // Home GPS attempt before they can reach the existing property query.
    if (!onMap && !mapScoped && GovernorateSearch.inRequest(editor.draftQuery) == null && !location().manual) {
      final pending = refreshLocation?.call();
      if (pending != null) {
        final fresh = await pending;
        if (!stillCurrent()) return;
        _searchLocation = fresh;
      }
    }
    final preferMapScope = onMap && criteriaChange && map.snapshot.filters.hasMapArea &&
        editor.draftQuery.trim() == editor.submittedQuery;
    var filters = _filters(text: editor.draftQuery, onMap: onMap, preferMapScope: preferMapScope);
    final place = _requestedProvince(editor.draftQuery, onMap: onMap);
    if (place != null && !preferMapScope && filters.hasMapArea) {
      filters = await GovernorateMapScope.reconcile(filters, place.code);
      if (!stillCurrent()) return;
    }
    if ((filters.values['search']?.toString().length ?? 0) > 120) return;
    final key = filters.signature, previous = onMap ? _lastMapSubmit : _lastSubmit;
    _setUi(editor.copyWith(active: true, editing: false, submittedQuery: editor.draftQuery.trim()), onMap: onMap);
    if (!force && key == previous && session.snapshot.started && session.snapshot.resultsError == null) return;
    if (onMap) { _lastMapSubmit = key; } else { _lastSubmit = key; }
    await session.replaceManually(filters,
      retainedRows: session.snapshot.filters.sameAs(filters) ? session.snapshot.rows : const []);
  }
  void setChoice(String key, Object? value, {bool onMap = false}) {
    if (!_canEdit(onMap)) return;
    final next = Map<String, dynamic>.from(uiFor(onMap: onMap).criteria.values);
    if (key == 'type') next.remove('types');
    if (value == null || next[key] == value) { next.remove(key); } else { next[key] = value; }
    applyFilters(SmartSearchFilters.fromMap(next), onMap: onMap);
  }
  void toggleType(String type, {bool onMap = false}) {
    if (_canEdit(onMap)) applyFilters(uiFor(onMap: onMap).criteria.toggleType(type), onMap: onMap);
  }
  void applyFilters(SmartSearchFilters filters, {bool onMap = false}) {
    if (!_canEdit(onMap)) return;
    final editor = uiFor(onMap: onMap);
    final next = Map<String, dynamic>.from(filters.values)
      ..removeWhere((key, _) => (onMap && SmartSearchFilters.mapFields.contains(key)) || key == 'search' ||
          (!onMap && const ['governorate', 'governorate_code'].contains(key)));
    _setUi(editor.copyWith(criteria: SmartSearchFilters.fromMap(next),
      landUse: next['type'] == 'land' ? editor.landUse : ''), onMap: onMap);
    unawaited(submit(force: true, onMap: onMap, criteriaChange: true));
  }
  void remove(String key, {bool onMap = false}) {
    if (!_canEdit(onMap)) return;
    if (key == 'land_use') { setLandUse('', onMap: onMap); return; }
    if (onMap && key == 'map_area') { map.remove(key); return; }
    applyFilters(uiFor(onMap: onMap).criteria.without(key), onMap: onMap);
  }

  /// Explicit map-only adoption retained for callers that own that child scope.
  /// Popping an AI route must never call this method to update its parent.
  void adoptMapSearch(SmartSearchFilters filters, {bool applyMap = true}) {
    if (!_canEdit(true)) return;
    final next = Map<String, dynamic>.from(filters.values)
      ..removeWhere((key, _) => SmartSearchFilters.mapFields.contains(key) || key == 'search');
    final text = filters.values['search']?.toString().trim() ?? '';
    _setUi(uiFor(onMap: true).copyWith(criteria: SmartSearchFilters.fromMap(next), draftQuery: text,
      submittedQuery: text, landUse: '', active: true, editing: false), onMap: true);
    _lastMapSubmit = filters.signature;
    if (applyMap && (!map.snapshot.started || map.snapshot.resultsError != null || !map.snapshot.filters.sameAs(filters))) {
      unawaited(map.replaceManually(filters));
    }
  }
  void setLandUse(String text, {bool onMap = false}) {
    if (!_canEdit(onMap)) return;
    final editor = uiFor(onMap: onMap);
    _setUi(editor.copyWith(landUse: editor.criteria.values['type'] == 'land' ? text.trim() : ''), onMap: onMap);
    unawaited(submit(force: true, onMap: onMap, criteriaChange: true));
  }

  int enterMap({SmartSearchFilters? filters}) {
    if (!mounted) return 0;
    if (_mapActive) return _mapJourney;
    _mapActive = true;
    final token = ++_mapJourney;
    final initial = map.constrainFilters(filters ?? _filters(text: state.draftQuery));
    final editor = filters == null
      ? MarketplaceSearchUi(draftQuery: state.draftQuery, submittedQuery: state.draftQuery.trim(),
          criteria: state.criteria, landUse: state.landUse, active: true)
      : MarketplaceSearchUi(draftQuery: initial.values['search']?.toString() ?? '',
          submittedQuery: initial.values['search']?.toString() ?? '', active: true,
          criteria: SmartSearchFilters.fromMap(Map<String, dynamic>.from(initial.values)
            ..removeWhere((key, _) => SmartSearchFilters.mapFields.contains(key) ||
                key == 'search' || (map.lockedGovernorateCode != null &&
                    const ['governorate', 'governorate_code'].contains(key)))));
    state = state.copyWith(mapOpen: true, mapEditor: editor);
    _lastMapSubmit = initial.signature;
    // A settled Home result with exactly these criteria is already the first
    // map snapshot. A native camera change will still fetch its actual bounds.
    _mapResultsJourney = map.beginJourney(entryFilters: initial,
      initialResults: filters == null ? home.snapshot : null);
    return token;
  }
  void leaveMap([int? token]) {
    if (!mounted || !_mapActive || (token != null && token != _mapJourney)) return;
    final ended = _mapJourney;
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final editor = uiFor(onMap: true);
    final applied = _filters(text: editor.submittedQuery, onMap: true, preferMapScope: true);
    final rows = map.snapshot.filters.sameAs(applied) ? map.snapshot.rows : const <PropertySummary>[];
    _mapActive = false;
    _lastMapSubmit = '';
    map.endJourney(_mapResultsJourney);
    // Widget disposal cannot mutate provider state during the framework's
    // unmount. Invalidate transfers immediately, publish the UI reset safely.
    scheduleMicrotask(() {
      if (!mounted || _mapActive || ended != _mapJourney || epoch != Stage6SecureSessionStore.instance.sessionEpoch) return;
      final criteria = Map<String, dynamic>.from(applied.values)
        ..remove('search');
      state = editor.copyWith(criteria: SmartSearchFilters.fromMap(criteria),
        active: true, editing: false, mapOpen: false, clearMapEditor: true);
      _lastSubmit = applied.signature;
      if (!home.snapshot.filters.sameAs(applied) || home.snapshot.resultsError != null) {
        unawaited(home.replaceManually(applied, retainedRows: rows));
      }
    });
  }
  Future<void> refresh({bool onMap = false}) {
    if (!_canEdit(onMap)) return Future.value();
    return onMap ? map.search() : home.search();
  }
  Future<void> refreshActiveScopes() async {
    if (!mounted) return;
    final work = <Future<void>>[];
    if (state.active || home.snapshot.started) work.add(home.search(revalidate: true));
    if (_mapActive) work.add(map.search(revalidate: true));
    await Future.wait(work);
  }
  @override
  void dispose() {
    if (_mapActive) map.endJourney(_mapResultsJourney);
    _mapActive = false;
    super.dispose();
  }
}

final marketplaceSearchControllerProvider = StateNotifierProvider<MarketplaceSearchController, MarketplaceSearchUi>((ref) {
  final controller = MarketplaceSearchController(ref.watch(homeSearchResultsProvider.notifier),
    ref.watch(marketplaceMapResultsProvider.notifier), () => ref.read(homeLocationProvider),
    refreshLocation: () => ref.read(discoveryLocationCoordinatorProvider).refreshForSearch());
  ref.listen(propertyDataRevisionProvider, (_, __) {
    if (controller.active) unawaited(controller.refreshActiveScopes());
  });
  return controller;
});

final scopedMarketplaceSearchControllerProvider =
    StateNotifierProvider.family<MarketplaceSearchController, MarketplaceSearchUi, String>((ref, code) {
  final map = ref.watch(scopedMarketplaceMapResultsProvider(code).notifier);
  final controller = MarketplaceSearchController(
    ref.watch(homeSearchResultsProvider.notifier), map, () => ref.read(homeLocationProvider));
  ref.listen(propertyDataRevisionProvider, (_, __) {
    if (controller.isMapJourneyCurrent(controller.mapJourneyToken)) {
      unawaited(map.search(revalidate: true));
    }
  });
  return controller;
});
