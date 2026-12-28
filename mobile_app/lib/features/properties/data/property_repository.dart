import 'dart:collection';
import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_client.dart';
import '../../../core/network/api_error_message.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/auth_repository.dart';
import '../../account/domain/auth_user.dart';
import '../domain/my_listings_page.dart';
import '../domain/category_property_facts.dart';
import '../domain/property_details.dart';
import '../domain/property_identity.dart';
import '../domain/property_marker.dart';
import '../domain/property_location_address.dart';
import '../domain/property_sai.dart';
import '../domain/property_price_reduction.dart';
import '../domain/listing_contact_policy.dart';

final propertyRepositoryProvider = Provider<PropertyRepository>((ref) {
  final repository = PropertyRepository(
    ref.watch(dioProvider),
    ref.watch(authRepositoryProvider),
  );
  return repository;
});

/// Incremented after a successful listing mutation so every dependent screen
/// refreshes without retaining stale family-provider results.
final propertyDataRevisionProvider = StateProvider<int>((ref) => 0);

String propertySaiErrorMessage(Object error) =>
    error is PropertySaiIssue ? error.message : friendlyApiError(error);

const _categorySpecificFilters = {
  'min_parking_spaces', 'has_separate_majlis', 'has_majlis_bathroom',
  'land_use', 'min_street_width', 'has_yard', 'min_office_rooms',
  'farm_water_source', 'farm_crop_type', 'has_section_elevator',
  'min_floors', 'min_total_units', 'min_shop_openings',
};

/// An older server may silently ignore an unknown array filter. Never present
/// its unscoped response as a successful multi-type search, including no rows.
void ensurePropertyFilterContract(Response response, Map<String, dynamic> filters, {bool requireAcknowledgement = false}) {
  if ((requireAcknowledgement || filters['types'] is List && (filters['types'] as List).length > 1) &&
      response.headers.value('x-aqer-filter-contract') != '2') {
    throw StateError('تعذّر تطبيق شروط البحث المختارة حاليًا. أعد المحاولة لاحقًا.');
  }
}

/// Immutable results from one page and the full matching count from the same response.
class PropertySearchPageRows extends UnmodifiableListView<PropertySummary> {
  PropertySearchPageRows(super.rows, this.total);
  final int total;
}

class PropertyRepository {
  PropertyRepository(this._dio, this._auth, {this.rankedDiscovery = const bool.fromEnvironment('AQER_RANKED_DISCOVERY')});
  final bool rankedDiscovery;

  final Map<int,String> _alternateContactPhones = {};
  String? alternateContactPhone(int propertyId) => _alternateContactPhones[propertyId];
  final Dio _dio;
  final AuthRepository _auth;
  Future<T> _publicRequest<T>(Future<T> Function() loader, {CancelToken? cancelToken}) async {
    if (cancelToken?.isCancelled == true) throw cancelToken!.cancelError!;
    final result = await loader();
    if (cancelToken?.isCancelled == true) throw cancelToken!.cancelError!;
    return result;
  }

  Future<int?> inventoryVersion() async {
    final response = await _dio.get<Map<String, dynamic>>('/marketplace/inventory-version');
    return (response.data?['data']?['revision'] as num?)?.toInt();
  }

  Future<(List<PropertySummary>, bool)> advertiserListings(int id, {int page = 1, String? purpose}) async {
    final response = await _dio.get<Map<String, dynamic>>('/properties', queryParameters: {'advertiser_id': id, 'page': page, 'per_page': 20, if (purpose != null) 'purpose': purpose});
    final rows = (response.data?['data'] as List? ?? const []).whereType<Map>().map((j) => PropertySummary.fromJson(Map<String, dynamic>.from(j))).toList();
    final meta = response.data?['meta'] as Map? ?? const {};
    return (rows, (meta['current_page'] as num? ?? 1) < (meta['last_page'] as num? ?? 1));
  }

  Future<void> recordView(int propertyId, String viewerKey) async {
    await _dio.post<void>('/properties/$propertyId/view', data: {'viewer_key': viewerKey}, options: await _auth.optionalAuthOptions());
  }

  Future<List<PropertyMarker>> nearby({
    required double latitude,
    required double longitude,
    double radiusKm = 30,
    String? purpose,
    String? type,
    double? minPrice,
    double? maxPrice,
    int? minBedrooms,
    int? minBathrooms,
    double? minArea,
    double? maxArea,
    String? search,
    double? south,
    double? west,
    double? north,
    double? east,
    CancelToken? cancelToken,
  }) async {
    final params = <String, dynamic>{
      'latitude': latitude,
      'longitude': longitude,
      'radius_km': radiusKm,
      if (purpose != null && purpose.isNotEmpty) 'purpose': purpose,
      if (type != null && type.isNotEmpty) 'type': type,
      if (minPrice != null) (purpose == 'rent' ? 'min_monthly_rent' : 'min_price'): minPrice,
      if (maxPrice != null) (purpose == 'rent' ? 'max_monthly_rent' : 'max_price'): maxPrice,
      if (minBedrooms != null) 'min_bedrooms': minBedrooms,
      if (minBathrooms != null) 'min_bathrooms': minBathrooms,
      if (minArea != null) 'min_area_m2': minArea,
      if (maxArea != null) 'max_area_m2': maxArea,
      if (search != null && search.trim().isNotEmpty) 'search': search.trim(),
      if (south != null && west != null && north != null && east != null) ...{
        'south': south,
        'west': west,
        'north': north,
        'east': east,
      },
    };
    return _publicRequest<List<PropertyMarker>>(() async {
      final response = await _dio.get<Map<String, dynamic>>(
        '/properties/nearby',
        queryParameters: params,
        cancelToken: cancelToken,
      );
      final rows = response.data?['data'] as List<dynamic>? ?? const <dynamic>[];
      return rows
          .whereType<Map<String, dynamic>>()
          .map(PropertyMarker.fromJson)
          .toList(growable: false);
    }, cancelToken: cancelToken);
  }

  Future<List<PropertyMarker>> nearbyFiltered(Map<String, dynamic> filters, {CancelToken? cancelToken}) async {
    final params = Map<String, dynamic>.from(filters);
    return _publicRequest<List<PropertyMarker>>(() async {
      final response = await _dio.get<Map<String, dynamic>>('/properties/nearby', queryParameters: params, cancelToken: cancelToken,
        options: Options(listFormat: ListFormat.multiCompatible));
      ensurePropertyFilterContract(response, params);
      final rows = response.data?['data'] as List? ?? const [];
      return rows.whereType<Map<String, dynamic>>().map(PropertyMarker.fromJson).toList(growable: false);
    }, cancelToken: cancelToken);
  }

  Future<ListingContactPolicy> listingContactPolicy() async {
    final response = await _dio.get<Map<String,dynamic>>('/listing-access', options: await _auth.requiredAuthOptions());
    final data = response.data?['data'];
    final policy = data is Map ? data['contact_phone_policy'] : null;
    final prefixes = policy is Map ? (policy['prefixes'] as List? ?? const []).whereType<String>().where((v) => RegExp(r'^7[0-9]$').hasMatch(v)).toList() : <String>[];
    return prefixes.isEmpty ? const ListingContactPolicy() : ListingContactPolicy(prefixes: prefixes);
  }

  Future<String> contactPhone(int propertyId) async {
    final response = await _dio.get<Map<String, dynamic>>('/properties/$propertyId/contact', options: await _auth.requiredAuthOptions());
    final data = response.data?['data'];
    final phone = data is Map ? data['phone']?.toString() ?? '' : '';
    _alternateContactPhones.remove(propertyId);
    final alternate = data is Map ? data['phone_alt']?.toString() ?? '' : '';
    if (RegExp(r'^7[0-9]{8}$').hasMatch(alternate) && alternate != phone) _alternateContactPhones[propertyId] = alternate;
    if (!RegExp(r'^\+?[0-9]{7,15}$').hasMatch(phone)) throw StateError('لم يتوفر رقم اتصال صالح لهذا الإعلان.');
    return phone;
  }

  Future<PropertyLocationAddress> resolveLocationAddress({
    required double latitude, required double longitude, bool includeLandmarks = false,
  }) async {
    final key = '${latitude.toStringAsFixed(6)}:${longitude.toStringAsFixed(6)}:$includeLandmarks';
    final cached = _addressCache[key];
    if (cached != null) return cached;
    final pending = _addressRequests[key];
    if (pending != null) return pending;
    final future = _resolveAddress(latitude, longitude, includeLandmarks);
    _addressRequests[key] = future;
    try { final value = await future; if (value.isComplete && (!includeLandmarks || value.landmarks.isNotEmpty)) _addressCache[key] = value; return value; }
    finally { _addressRequests.remove(key); if (_addressCache.length > 20) _addressCache.remove(_addressCache.keys.first); }
  }
  final _addressCache = <String, PropertyLocationAddress>{};
  final _addressRequests = <String, Future<PropertyLocationAddress>>{};
  Future<PropertyLocationAddress> _resolveAddress(double latitude, double longitude, bool landmarks) async {
    final token = CancelToken();
    try {
      // Coordinates are in the HTTPS body, absent from URLs and access logs.
      // A short debounce coalesces UI requests; the shared server enforces the fleet budget.
      await Future<void>.delayed(const Duration(milliseconds: 300));
      final response = await _dio.post<Map<String, dynamic>>('/regions/reverse-address',
        data: {'latitude': latitude, 'longitude': longitude, 'include_landmarks': landmarks}, cancelToken: token,
        options: Options(sendTimeout: const Duration(seconds: 4), receiveTimeout: const Duration(seconds: 7)))
        .timeout(const Duration(seconds: 8), onTimeout: () { token.cancel('Address lookup deadline'); throw StateError('Address unavailable'); });
      final data = response.data?['data'];
      return data is Map<String, dynamic> ? PropertyLocationAddress.fromJson(data) : const PropertyLocationAddress();
    } catch (_) { return const PropertyLocationAddress(providerStatus: 'unavailable'); }
  }

  Future<PropertySaiEnvelope> saiForEditor(int propertyId) async {
    final response = await _dio.get<Map<String, dynamic>>('/properties/$propertyId/sai-management',
      options: await _auth.requiredAuthOptions());
    return PropertySaiEnvelope.fromResponse(response.data);
  }

  Future<PropertySaiManagement> saiPolicy(String purpose) async {
    final response = await _dio.get<Map<String, dynamic>>('/listing-sai-policy',
      queryParameters: {'purpose': purpose, 'sai_policy_version': 2}, options: await _auth.requiredAuthOptions());
    final data = response.data?['data'];
    if (data is! Map<String, dynamic>) throw PropertySaiIssue.invalidPolicy;
    final policy = PropertySaiManagement.fromJson(data);
    if (policy.policyVersion != 2) throw PropertySaiIssue.unsupportedPolicy;
    if (policy.purpose != purpose) throw PropertySaiIssue.invalidPolicy;
    return policy;
  }

  Future<(List<PropertySummary>, bool)> searchListings(Map<String, dynamic> filters, {int page = 1, CancelToken? cancelToken, bool refresh = false}) async {
    if (cancelToken?.isCancelled == true) throw cancelToken!.cancelError!;
    // The polygon endpoint applies ST_Covers before counting and paginating.
    // Sections also require exact matches for filters the user picks manually.
    final ranked = rankedDiscovery && !filters.containsKey('area_polygon') &&
        filters['ranked_search'] != 0;
    final hasCategoryFilters = filters.keys.any(_categorySpecificFilters.contains);
    final params = <String, dynamic>{...filters, 'page': page, 'per_page': 20, 'sort': 'latest',
      if (ranked) ...{'ranked_search': 1, 'ranking_version': 2}};
    return _publicRequest<(List<PropertySummary>, bool)>(() async {
      final response = await _dio.get<Map<String, dynamic>>('/properties', queryParameters: params, cancelToken: cancelToken,
        options: Options(listFormat: ListFormat.multiCompatible));
      ensurePropertyFilterContract(response, params, requireAcknowledgement: filters.containsKey('area_polygon'));
      if (hasCategoryFilters && response.headers.value('x-aqer-category-filters') != '1') {
        throw StateError('تعذّر تطبيق شروط التصفية لهذا النوع من العقارات. أعد المحاولة لاحقًا.');
      }
      if (ranked && !const ['1', '2'].contains(response.headers.value('x-aqer-ranked-contract'))) {
        throw StateError('تعذّر تطبيق ترتيب البحث حاليًا. أعد المحاولة لاحقًا.');
      }
      final rows = (response.data?['data'] as List? ?? const []).whereType<Map>()
        .map((row) => PropertySummary.fromJson(Map<String, dynamic>.from(row))).toList(growable: false);
      if (ranked && rows.any((row) => row.discoveryMatch == null)) {
        throw const FormatException('Missing discovery classification.');
      }
      final meta = response.data?['meta'] as Map? ?? const {};
      if (ranked && (response.data?['data'] is! List || meta['current_page'] is! int || meta['current_page'] != page ||
          meta['last_page'] is! int || (meta['last_page'] as int) < 1 ||
          meta['total'] is! int || (meta['total'] as int) < 0 ||
          meta['exact_total'] is! int || (meta['exact_total'] as int) < 0 ||
          meta['alternative_total'] is! int || (meta['alternative_total'] as int) < 0 ||
          (meta['exact_total'] as int) + (meta['alternative_total'] as int) != meta['total'])) {
        throw const FormatException('Invalid ranked pagination metadata.');
      }
      final total = meta['total'];
      final List<PropertySummary> pageRows = total is int && total >= rows.length
        ? PropertySearchPageRows(rows, total) : rows;
      return (pageRows, (meta['current_page'] as num? ?? 1) < (meta['last_page'] as num? ?? 1));
    }, cancelToken: cancelToken);
  }

  Future<Set<int>> publiclyVisibleIds(Iterable<int> propertyIds) async {
    final ids = propertyIds.where((id) => id > 0).toSet().toList()..sort();
    if (ids.isEmpty) return const {};
    final response = await _dio.get<Map<String, dynamic>>(
      '/properties/visible',
      queryParameters: {'ids': ids},
      options: Options(listFormat: ListFormat.multiCompatible),
    );
    final data = response.data?['data'];
    final visible = data is Map ? data['property_ids'] : null;
    if (visible is! List || visible.any((id) => id is! int || !ids.contains(id))) {
      throw const FormatException('Invalid public listing visibility response.');
    }
    return visible.cast<int>().toSet();
  }

  Future<PropertyDetails> details(int propertyId) async {
    final response = await _dio.get<Map<String, dynamic>>(
      '/properties/$propertyId',
      options: await _auth.optionalAuthOptions(),
    );
    return _detailsFromResponse(response);
  }

  Future<PropertySaiEnvelope> sai(int propertyId) async {
    final response = await _dio.get<Map<String, dynamic>>(
      '/properties/$propertyId/sai',
      options: await _auth.optionalAuthOptions(),
    );
    return PropertySaiEnvelope.fromResponse(response.data);
  }

  Future<PropertySaiEnvelope> configureSai(
    int propertyId, {
    required String payer,
    double? brokerRatePercent,
    String? platformTermsDecision,
    bool deferPlatformTerms = false,
    String amountType = 'percentage',
    double? fixedAmount,
    String? choiceBasis,
  }) async {
    final basis = choiceBasis?.split('|');
    if (basis == null || basis.length != 3) throw PropertySaiIssue.invalidBasis;
    final amount = double.tryParse(basis[2]);
    if (listingSaiBasis(basis[0], basis[1], amount) != choiceBasis) {
      throw PropertySaiIssue.invalidBasis;
    }
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    // Earlier servers accept the PUT but ignore the version and selection fields.
    // Verify the current server's capability before it can store older terms.
    await saiPolicy(basis[0]);
    final options = await _auth.requiredAuthOptions();
    if (Stage6SecureSessionStore.instance.sessionEpoch != epoch) {
      throw StateError('ACCOUNT_CHANGED');
    }
    final response = await _dio.put<Map<String, dynamic>>(
      '/properties/$propertyId/sai',
      data: <String, dynamic>{
        'sai_policy_version': 2,
        'sai_choice_basis': choiceBasis,
        'sai_payer': payer,
        'sai_amount_type': amountType,
        if (amountType == 'fixed' && fixedAmount != null) 'fixed_sai_amount': fixedAmount,
        if (deferPlatformTerms) 'defer_platform_terms': true,
        if (brokerRatePercent != null)
          'broker_sai_rate_percent': brokerRatePercent,
        if (platformTermsDecision != null)
          'platform_terms_decision': platformTermsDecision,
      },
      options: options,
    );
    if (Stage6SecureSessionStore.instance.sessionEpoch != epoch) {
      throw StateError('ACCOUNT_CHANGED');
    }
    final result = PropertySaiEnvelope.fromResponse(response.data);
    final saved = result.management;
    final value = amountType == 'fixed' ? fixedAmount : brokerRatePercent;
    if (saved != null && saved.policyVersion != 2) throw PropertySaiIssue.unsupportedPolicy;
    if (saved == null || !saved.confirmedFor(basis[0], basis[1], amount) ||
        saved.selectionAmountType != amountType || saved.selectedValue != value) {
      throw PropertySaiIssue.confirmationMismatch;
    }
    return result;
  }

  /// Workspace paging is separate from the complete-list draft recovery API.
  Future<MyListingsPage> myListingsPage({int page = 1, int perPage = 50,
      AccountRequestScope? requestScope}) async {
    if (page < 1 || perPage < 1 || perPage > 50) {
      throw ArgumentError('Invalid listing workspace page.');
    }
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    void verifySession() {
      requestScope?.verify();
      if (epoch != Stage6SecureSessionStore.instance.sessionEpoch) {
        throw StateError('ACCOUNT_CHANGED');
      }
    }
    final options = await (requestScope?.options() ?? _auth.requiredAuthOptions());
    verifySession();
    final response = await _dio.get<Map<String, dynamic>>('/properties/mine/list',
      queryParameters: {'page': page, 'per_page': perPage, 'view': 'workspace', 'collection': 'active'},
      options: options);
    verifySession();
    final rows = response.data?['data'];
    final meta = response.data?['meta'];
    if (rows is! List || meta is! Map ||
        meta['current_page'] is! int || meta['current_page'] != page ||
        meta['last_page'] is! int || (meta['last_page'] as int) < 1 ||
        meta['total'] is! int || (meta['total'] as int) < 0 ||
        rows.any((row) => row is! Map)) {
      throw StateError('Invalid listing workspace page response.');
    }
    return MyListingsPage(
      items: rows.whereType<Map>().map((row) => PropertyDetails.fromJson(
        Map<String, dynamic>.from(row))).toList(growable: false),
      currentPage: page, lastPage: meta['last_page'] as int,
      total: meta['total'] as int);
  }

  Future<MyListingsPage> completedListingsPage({String completion = 'all', int page = 1, int perPage = 50,
      AccountRequestScope? requestScope}) async {
    if (!const ['all', 'sold', 'rented'].contains(completion)) {
      throw ArgumentError.value(completion, 'completion');
    }
    if (page < 1 || perPage < 1 || perPage > 50) {
      throw ArgumentError('Invalid listing workspace page.');
    }
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    void verifySession() {
      requestScope?.verify();
      if (epoch != Stage6SecureSessionStore.instance.sessionEpoch) {
        throw StateError('ACCOUNT_CHANGED');
      }
    }
    final options = await (requestScope?.options() ?? _auth.requiredAuthOptions());
    verifySession();
    final response = await _dio.get<Map<String, dynamic>>('/properties/mine/list',
      queryParameters: {'page': page, 'per_page': perPage, 'view': 'workspace',
        'collection': 'completed', 'completion': completion},
      options: options);
    verifySession();
    final rows = response.data?['data'];
    final meta = response.data?['meta'];
    if (rows is! List || meta is! Map ||
        meta['collection'] != 'completed' || meta['completion'] != completion ||
        meta['current_page'] is! int || meta['current_page'] != page ||
        meta['last_page'] is! int || (meta['last_page'] as int) < 1 ||
        meta['total'] is! int || (meta['total'] as int) < 0 ||
        rows.any((row) => row is! Map)) {
      throw StateError('Invalid listing workspace page response.');
    }
    final completed = rows.whereType<Map>().map((row) => PropertyDetails.fromJson(
      Map<String, dynamic>.from(row))).toList(growable: false);
    if (completed.any((item) => !item.isCompleted ||
        (completion != 'all' && item.availabilityStatus != completion))) {
      throw const FormatException('Completed collection response does not match its filter.');
    }
    return MyListingsPage(
      items: completed,
      currentPage: page, lastPage: meta['last_page'] as int,
      total: meta['total'] as int);
  }

  Future<List<PropertyDetails>> myListings() async {
    final options = await _auth.requiredAuthOptions();
    final listings = <PropertyDetails>[];
    var page = 1;
    var lastPage = 1;

    do {
      final response = await _dio.get<Map<String, dynamic>>(
        '/properties/mine/list',
        queryParameters: {'page': page, 'per_page': 50, 'view': 'workspace', 'collection': 'all'},
        options: options,
      );
      final rows =
          response.data?['data'] as List<dynamic>? ?? const <dynamic>[];
      listings.addAll(
        rows.whereType<Map<String, dynamic>>().map(PropertyDetails.fromJson),
      );

      final meta = response.data?['meta'];
      lastPage = meta is Map<String, dynamic>
          ? _positiveInt(meta['last_page'], fallback: page)
          : page;
      page++;
    } while (page <= lastPage && page <= 100);

    return List<PropertyDetails>.unmodifiable(listings);
  }

  Future<PropertyDetails> createListing(
    PropertyListingInput input, {
    List<String> imagePaths = const <String>[],
    bool submitForReview = false,
    List<String> proofPaths = const <String>[],
    String? ownerIdFrontPath,
    String? ownerIdBackPath,
    String? ownerSelfiePath,
    String? ownershipProofPath,
    String? editorDraftKey, int? editorDraftRevision,
  }) async {
    final form = await _listingForm(
      input,
      imagePaths: imagePaths,
      submitForReview: submitForReview,
      proofPaths: proofPaths,
      ownerIdFrontPath: ownerIdFrontPath,
      ownerIdBackPath: ownerIdBackPath,
      ownerSelfiePath: ownerSelfiePath,
      ownershipProofPath: ownershipProofPath,
      editorDraftKey: editorDraftKey, editorDraftRevision: editorDraftRevision,
    );
    final response = await _dio.post<Map<String, dynamic>>(
      '/properties',
      data: form,
      options: await _listingUploadOptions(),
    );
    return _detailsFromResponse(response);
  }

  Future<PropertyDetails> updateListing(
    int propertyId,
    PropertyListingInput input, {
    List<String> imagePaths = const <String>[],
    bool replaceImages = false,
    bool submitForReview = false,
    List<String> proofPaths = const <String>[],
    String? ownerIdFrontPath,
    String? ownerIdBackPath,
    String? ownerSelfiePath,
    String? ownershipProofPath,
    String? editorDraftKey, int? editorDraftRevision,
  }) async {
    final form = await _listingForm(
      input,
      imagePaths: imagePaths,
      submitForReview: submitForReview,
      proofPaths: proofPaths,
      replaceImages: replaceImages,
      ownerIdFrontPath: ownerIdFrontPath,
      ownerIdBackPath: ownerIdBackPath,
      ownerSelfiePath: ownerSelfiePath,
      ownershipProofPath: ownershipProofPath,
      editorDraftKey: editorDraftKey, editorDraftRevision: editorDraftRevision,
    );
    final response = await _dio.post<Map<String, dynamic>>(
      '/properties/$propertyId',
      data: form,
      options: await _listingUploadOptions(),
    );
    return _detailsFromResponse(response);
  }

  Future<PropertyPriceReduction> quotePriceReduction(int propertyId, String amount) async {
    final response = await _dio.post<Map<String, dynamic>>('/properties/$propertyId/price-reduction/quote',
      data: {'new_price': amount}, options: await _auth.requiredAuthOptions());
    final data = response.data?['data'];
    if (data is! Map<String, dynamic>) throw const FormatException('Missing price preview');
    final quote = PropertyPriceReduction.fromJson(data);
    if (quote.propertyId != propertyId) throw const FormatException('Price preview scope mismatch');
    return quote;
  }

  Future<PropertyPriceReductionReceipt> reducePrice(int propertyId, PropertyPriceReduction quote) async {
    if (quote.propertyId != propertyId) throw const FormatException('Price preview scope mismatch');
    final response = await _dio.patch<Map<String, dynamic>>('/properties/$propertyId/price-reduction',
      data: quote.toSaveRequest(), options: await _auth.requiredAuthOptions());
    final data = response.data?['data'];
    if (data is! Map<String, dynamic>) throw const FormatException('Missing price receipt');
    return PropertyPriceReductionReceipt.fromJson(data, quote);
  }

  Future<void> deleteListing(int propertyId) async {
    await _dio.delete<void>(
      '/properties/$propertyId',
      options: await _auth.requiredAuthOptions(),
    );
  }

  Future<PropertyIdentityResult> checkPropertyIdentity(int propertyId) async {
    final response = await _dio.post<Map<String, dynamic>>(
      '/properties/$propertyId/identity/check',
      options: await _auth.requiredAuthOptions(),
    );
    final data = response.data?['data'];
    if (data is! Map<String, dynamic>) {
      throw StateError('Invalid property identity response.');
    }
    return PropertyIdentityResult.fromJson(data);
  }

  Future<PropertyIdentityResult> selfVerifyPropertyIdentity(
    int propertyId, {
    required String differenceType,
    required String differenceNote,
  }) async {
    final response = await _dio.post<Map<String, dynamic>>(
      '/properties/$propertyId/identity/self-verify',
      data: <String, dynamic>{
        'assert_different': true,
        'difference_type': differenceType,
        'difference_note': differenceNote.trim(),
      },
      options: await _auth.requiredAuthOptions(),
    );
    final data = response.data?['data'];
    if (data is! Map<String, dynamic>) {
      throw StateError('Invalid property identity response.');
    }
    return PropertyIdentityResult.fromJson(data);
  }

  Future<PropertyDetails> submitListing(int propertyId) async =>
      _detailsFromResponse(await _publish(propertyId, upgradeToBroker: false));

  Future<({PropertyDetails listing, AuthUser? user})> submitWithBrokerUpgrade(
      int propertyId, {required int expectedUserId}) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final response = await _publish(propertyId, upgradeToBroker: true);
    final session = response.data?['session'];
    final rawUser = session is Map ? session['user'] : null;
    final user = rawUser is Map<String, dynamic>
        ? await _auth.acceptSubmissionUser(rawUser, expectedUserId: expectedUserId, epoch: epoch)
        : null;
    return (listing: _detailsFromResponse(response), user: user);
  }

  Future<Response<Map<String, dynamic>>> _publish(int propertyId, {required bool upgradeToBroker}) async {
    final response = await _dio.post<Map<String, dynamic>>(
      '/properties/$propertyId/submit',
      data: {'publish_now': true, if (upgradeToBroker) 'upgrade_to_broker': true},
      options: await _auth.requiredAuthOptions(),
    );
    return response;
  }

  Future<PropertyDetails> uploadProofDocuments(
    int propertyId,
    List<String> proofPaths,
  ) async {
    final form = FormData();
    for (final path in proofPaths.take(5)) {
      form.files.add(
        MapEntry('proof_documents[]', await MultipartFile.fromFile(path)),
      );
    }
    final response = await _dio.post<Map<String, dynamic>>(
      '/properties/$propertyId/proof-documents',
      data: form,
      options: await _listingUploadOptions(),
    );
    return _detailsFromResponse(response);
  }

  Future<Options> _listingUploadOptions() async {
    final authOptions = await _auth.requiredAuthOptions();
    return authOptions.copyWith(
      sendTimeout: const Duration(minutes: 2),
      receiveTimeout: const Duration(minutes: 2),
    );
  }

  PropertyDetails _detailsFromResponse(
      Response<Map<String, dynamic>> response) {
    final data = response.data?['data'];
    if (data is! Map<String, dynamic>) {
      throw StateError('Invalid property details response.');
    }
    return PropertyDetails.fromJson(data);
  }

  Future<FormData> _listingForm(
    PropertyListingInput input, {
    required List<String> imagePaths,
    bool submitForReview = false,
    List<String> proofPaths = const <String>[],
    bool replaceImages = false,
    String? ownerIdFrontPath,
    String? ownerIdBackPath,
    String? ownerSelfiePath,
    String? ownershipProofPath,
    String? editorDraftKey, int? editorDraftRevision,
  }) async {
    final fields = Map<String, dynamic>.from(input.toMap());
    if (editorDraftKey != null) { fields['editor_draft_key'] = editorDraftKey; fields['editor_draft_revision'] = editorDraftRevision; }
    if (submitForReview) {
      fields['submit_for_review'] = 1;
    }
    if (replaceImages) {
      fields['replace_images'] = 1;
    }

    // The validator expects multipart booleans as 1 or 0. An empty value
    // explicitly clears a nullable fact on a listing that is being edited.
    for (final key in const {
      'has_parking', 'has_elevator', 'unit_occupies_entire_floor',
      ...CategoryPropertyFacts.booleanKeys,
    }) {
      final value = fields[key];
      if (value is bool) fields[key] = value ? 1 : 0;
    }
    for (final key in CategoryPropertyFacts.keys) {
      if (fields.containsKey(key) && fields[key] == null) fields[key] = '';
    }
    final form = FormData.fromMap(fields);
    for (final path in imagePaths.take(12)) {
      form.files.add(
        MapEntry('images[]', await MultipartFile.fromFile(path)),
      );
    }
    for (final path in proofPaths.take(5)) {
      form.files.add(
        MapEntry('proof_documents[]', await MultipartFile.fromFile(path)),
      );
    }
    for (final entry in <String, String?>{
      'owner_id_front': ownerIdFrontPath,
      'owner_id_back': ownerIdBackPath,
      'owner_selfie': ownerSelfiePath,
      'ownership_proof': ownershipProofPath,
    }.entries) {
      final path = entry.value;
      if (path != null && path.trim().isNotEmpty) {
        form.files.add(MapEntry(entry.key, await MultipartFile.fromFile(path)));
      }
    }

    return form;
  }



  int _positiveInt(dynamic value, {required int fallback}) {
    final parsed =
        value is num ? value.toInt() : int.tryParse(value?.toString() ?? '');
    return parsed != null && parsed > 0 ? parsed : fallback;
  }
}
