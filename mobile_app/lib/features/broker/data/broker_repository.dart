import '../domain/broker_achievement_details.dart';
import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../../../core/network/api_client.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/private_collection.dart';
import '../../account/data/auth_repository.dart';
import '../../account/data/auth_controller.dart';
import '../domain/broker_models.dart';

final brokerRepositoryProvider = Provider<BrokerRepository>((ref) => BrokerRepository(ref.watch(dioProvider), ref.watch(authRepositoryProvider), requestScope: ref.watch(accountRequestScopeProvider)));
final brokerGovernorateProvider = StateProvider<String?>((ref) => 'صنعاء');
final brokerDirectoryProvider = FutureProvider.autoDispose<List<BrokerProfile>>((ref) async =>
  (await ref.watch(brokerRepositoryProvider).directory(governorate: ref.watch(brokerGovernorateProvider), perPage: 5)).items);
final brokerProfileProvider = FutureProvider.autoDispose.family<BrokerProfile, int>((ref, id) => ref.watch(brokerRepositoryProvider).profile(id));
typedef ConversationParticipantProfile = ({BrokerProfile profile, bool hasPublicAdvertiserProfile});

final conversationParticipantProfileProvider = FutureProvider.autoDispose.family<ConversationParticipantProfile, int>((ref, threadId) =>
  ref.watch(brokerRepositoryProvider).conversationParticipantProfile(threadId));
final brokerWorkspaceProvider = FutureProvider.autoDispose<Map<String, dynamic>>((ref) {
  ref.watch(authControllerProvider.select((state) => state.asData?.value?.id));
  return ref.watch(brokerRepositoryProvider).workspace();
});
final brokerAvailabilityProvider = FutureProvider.autoDispose<List<BrokerAvailability>>((ref) {
  ref.watch(authControllerProvider.select((state) => state.asData?.value?.id));
  return ref.watch(brokerRepositoryProvider).availability();
});
final brokerAvailabilityPagesProvider = StateNotifierProvider.autoDispose.family<
    PrivateCollectionController<BrokerAvailability>, PrivateCollectionState<BrokerAvailability>, bool>((ref, onlyDue) {
  final repository = ref.watch(brokerRepositoryProvider);
  return accountCollection(ref, load: (page) => repository.availabilityPage(page: page, onlyDue: onlyDue),
    idOf: (BrokerAvailability item) => item.id);
});
final brokerFinanceProvider = FutureProvider.autoDispose<Map<String, dynamic>>((ref) {
  ref.watch(authControllerProvider.select((state) => state.asData?.value?.id));
  return ref.watch(brokerRepositoryProvider).finance();
});
final brokerDealProvider = FutureProvider.autoDispose.family<BrokerDeal, int>((ref, id) {
  ref.watch(authControllerProvider.select((state) => state.asData?.value?.id));
  return ref.watch(brokerRepositoryProvider).deal(id);
});
final brokerThreadDealProvider = FutureProvider.autoDispose.family<BrokerDeal?, int>((ref, id) async {
  ref.watch(authControllerProvider.select((state) => state.asData?.value?.id));
  final rows = await ref.watch(brokerRepositoryProvider).activity(threadId: id);
  return rows.items.isEmpty ? null : rows.items.first;
});

class BrokerRepository {
  BrokerRepository(this._dio, this._auth, {AccountRequestScope? requestScope}) : _requestScope = requestScope;
  final Dio _dio;
  final AuthRepository _auth;
  final AccountRequestScope? _requestScope;
  Future<Map<String, dynamic>> _get(String path, {Map<String, dynamic>? query, bool public = false}) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    void verify() {
      if (public) { return; }
      _requestScope?.verify();
      if (epoch != Stage6SecureSessionStore.instance.sessionEpoch) { throw StateError('ACCOUNT_CHANGED'); }
    }
    verify();
    final options = public ? await _auth.optionalAuthOptions()
      : await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    verify();
    final r = await _dio.get<Map<String, dynamic>>(path, queryParameters: query, options: options);
    verify();
    return r.data ?? const {};
  }
  Future<Map<String, dynamic>> _post(String path, Map<String, dynamic> data) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    void verify() {
      _requestScope?.verify();
      if (epoch != Stage6SecureSessionStore.instance.sessionEpoch) {
        throw StateError('ACCOUNT_CHANGED');
      }
    }

    verify();
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    verify();
    final response = await _dio.post<Map<String, dynamic>>(path, data: data, options: options);
    verify();
    return response.data ?? const {};
  }
  BrokerPage<T> _page<T>(Map<String, dynamic> body, T Function(Map<String, dynamic>) parse) {
    final meta = brokerMap(body['meta']);
    return BrokerPage(items: brokerRows(body['data']).map(parse).toList(), page: brokerInt(meta['current_page']) == 0 ? 1 : brokerInt(meta['current_page']),
      lastPage: brokerInt(meta['last_page']) == 0 ? 1 : brokerInt(meta['last_page']),
      customerStageClassificationV2: meta['customer_stage_classification_v2'] == true);
  }
  Future<BrokerPage<BrokerProfile>> directory({String? governorate, int page = 1, int perPage = 15, bool regionOnly = false, String? search, String? accountType, double? minRating}) async =>
    _page(await _get('/brokers', public: true, query: {'page': page, 'per_page': perPage, if (governorate != null) 'governorate': governorate, if (regionOnly) 'region_only': 1,
      if (search?.trim().isNotEmpty == true) 'search': search!.trim(),
      if (accountType != null) 'account_type': accountType, if (minRating != null) 'min_rating': minRating}), BrokerProfile.fromJson);
  Future<BrokerProfile> profile(int id) async => BrokerProfile.fromJson(brokerMap((await _get('/advertisers/$id/profile', public: true))['data']));
  Future<ConversationParticipantProfile> conversationParticipantProfile(int threadId) async {
    final body = await _get('/messages/threads/$threadId/profile');
    final profile = BrokerProfile.fromJson(brokerMap(body['data']));
    if (profile.id <= 0) throw const FormatException('Invalid conversation participant profile.');
    return (profile: profile, hasPublicAdvertiserProfile: brokerMap(body['meta'])['has_public_advertiser_profile'] == true);
  }
  Future<Map<String, dynamic>> workspace() async => brokerMap((await _get('/broker/workspace'))['data']);
  Future<BrokerRatingSnapshot> achievementRatings() async {
    final body = await _get('/broker/achievements/ratings');
    final data = brokerMap(body['data']);
    if (data['average'] is! num || data['count'] is! int || data['latest'] is! List) {
      throw const FormatException('Invalid achievement ratings response.');
    }
    return BrokerRatingSnapshot.fromJson(data);
  }

  Future<BrokerInquiriesPage> achievementInquiries({String? month, int page = 1}) async {
    if (page < 1 || (month != null && !RegExp(r'^\d{4}-(0[1-9]|1[0-2])$').hasMatch(month))) {
      throw ArgumentError('Invalid inquiry period or page.');
    }
    final body = await _get('/broker/achievements/inquiries', query: {
      'page': page, if (month != null) 'month': month,
    });
    final meta = brokerMap(body['meta']);
    final serverMonth = meta['month'];
    if (body['data'] is! List || serverMonth is! String ||
        !RegExp(r'^\d{4}-(0[1-9]|1[0-2])$').hasMatch(serverMonth) ||
        (month != null && serverMonth != month) || meta['timezone'] != 'Asia/Aden' ||
        meta['period_basis'] != 'first_customer_inquiry' || meta['current_page'] != page ||
        meta['last_page'] is! int || (meta['last_page'] as int) < 1) {
      throw const FormatException('Invalid achievement inquiries response.');
    }
    final items = brokerRows(body['data']).map(BrokerInquiry.fromJson).toList(growable: false);
    if (items.any((item) => item.threadId <= 0 || item.propertyId <= 0 || item.messageId <= 0)) {
      throw const FormatException('Invalid achievement inquiry reference.');
    }
    return BrokerInquiriesPage(items: items, month: serverMonth,
      currentPage: page, lastPage: meta['last_page'] as int);
  }

  Future<BrokerPage<BrokerCustomer>> customers({String? stage, int? propertyId, int page = 1, String? filter,
      bool includeOtherThreads = false}) async =>
    _page(await _get('/broker/customers', query: {'page': page, if (stage != null) 'stage': stage, if (propertyId != null) 'property_id': propertyId,
      if (filter != null && filter != 'all') 'filter': filter,
      if (includeOtherThreads && propertyId == null) ...{'include_other_threads': 1, 'unified': 1}}), BrokerCustomer.fromJson);
  Future<Map<String, dynamic>> followup(int threadId) async => brokerMap((await _get('/broker/customers/$threadId/followup'))['data']);
  Future<void> saveFollowup(int threadId, {String? note, DateTime? remindAt, bool updateReminder = true}) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    _requestScope?.verify();
    if (epoch != Stage6SecureSessionStore.instance.sessionEpoch) {
      throw StateError('ACCOUNT_CHANGED');
    }
    await _dio.patch<void>('/broker/customers/$threadId/followup', data: {if (note != null) 'private_note': note.trim(),
        if (updateReminder) 'remind_at': remindAt?.toUtc().toIso8601String()},
      options: options);
    _requestScope?.verify();
    if (epoch != Stage6SecureSessionStore.instance.sessionEpoch) {
      throw StateError('ACCOUNT_CHANGED');
    }
  }
  Future<void> updateCustomer(int threadId, String stage) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    void verify() {
      _requestScope?.verify();
      if (epoch != Stage6SecureSessionStore.instance.sessionEpoch) { throw StateError('ACCOUNT_CHANGED'); }
    }
    verify();
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    verify();
    await _dio.patch<void>('/broker/customers/$threadId/stage', data: {'stage': stage}, options: options);
    verify();
  }
  Future<List<BrokerAvailability>> availability() async => brokerRows((await _get('/broker/listings/availability'))['data']).map(BrokerAvailability.fromJson).toList();
  Future<PrivateCollectionPage<BrokerAvailability>> availabilityPage({int page = 1, bool onlyDue = false}) async {
    if (page < 1) throw ArgumentError.value(page, 'page');
    return PrivateCollectionPage.parse(await _get('/broker/listings/availability',
      query: {'page': page, 'per_page': 50, 'only_due': onlyDue ? 1 : 0}),
      requestedPage: page, parse: BrokerAvailability.fromJson);
  }
  Future<void> updateAvailability(List<int> ids, String state) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    void verify() {
      _requestScope?.verify();
      if (epoch != Stage6SecureSessionStore.instance.sessionEpoch) { throw StateError('ACCOUNT_CHANGED'); }
    }
    verify();
    await _dio.post<void>('/broker/listings/availability', data: {'property_ids': ids, 'state': state}, options: options);
    verify();
  }
  Future<BrokerDeal> reportDeal(int threadId, {double? amount}) async => BrokerDeal.fromJson(brokerMap((await _post('/broker/customers/$threadId/completed-deal', {if (amount != null) 'basis_amount': amount}))['data']));
  Future<BrokerDeal> previewDeal(int threadId, {double? amount}) async =>
      BrokerDeal.fromJson(brokerMap((await _post(
        '/broker/threads/$threadId/deal-preview',
        {if (amount != null) 'basis_amount': amount},
      ))['data']));
  Future<BrokerPage<BrokerDeal>> activity({int? threadId, int page = 1}) async =>
    _page(await _get('/broker/activity', query: {'page': page, if (threadId != null) 'thread_id': threadId}), BrokerDeal.fromJson);
  Future<BrokerDeal> deal(int id) async => BrokerDeal.fromJson(brokerMap((await _get('/broker/deals/$id'))['data']));
  Future<void> markDealSeen(int id, int revision) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    _requestScope?.verify();
    if (epoch != Stage6SecureSessionStore.instance.sessionEpoch) {
      throw StateError('ACCOUNT_CHANGED');
    }
    await _dio.post<void>('/broker/deals/$id/seen',
      data: {'revision': revision}, options: options);
  }
  Future<BrokerDeal> decide(int id, bool confirmed) async => BrokerDeal.fromJson(brokerMap((await _post('/broker/deals/$id/decision', {'confirmed': confirmed}))['data']));
  Future<Map<String, dynamic>> finance() async => brokerMap((await _get('/broker/finance'))['data']);
  Future<void> updateProfile({String? bio, String? governorate, bool? isOffice, String? officeName}) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    _verifyProfileSession(epoch);
    await _dio.patch<void>('/broker/profile', options: options, data: {
      if (bio != null) 'bio': bio.trim().isEmpty ? null : bio.trim(),
      if (governorate != null) 'governorate': governorate,
      if (isOffice != null) 'is_office': isOffice,
      if (isOffice == true) 'office_name': officeName?.trim(),
    });
    _verifyProfileSession(epoch);
  }
  Future<void> uploadPhoto(String path) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    final photo = await MultipartFile.fromFile(path);
    _verifyProfileSession(epoch);
    await _dio.post<void>('/broker/profile/photo',
      data: FormData.fromMap({'photo': photo}), options: options);
    _verifyProfileSession(epoch);
  }
  void _verifyProfileSession(int epoch) {
    _requestScope?.verify();
    if (epoch != Stage6SecureSessionStore.instance.sessionEpoch) {
      throw StateError('ACCOUNT_CHANGED');
    }
  }
  Future<void> resolveSupport(int taskId, String decision, String note, {bool actingAsAgent = false}) async {
    await _post('/broker/support/tasks/$taskId/resolution', {'decision': decision, 'note': note, 'acting_as_agent': actingAsAgent});
  }
}
