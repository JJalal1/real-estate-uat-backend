import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/network/api_client.dart';
import '../../../core/network/ai_feature_quota.dart';
import '../../account/data/auth_controller.dart';
import '../../account/data/auth_repository.dart';
import '../../properties/domain/arabic_price_words.dart';
import '../domain/governorate_search.dart';

final aiRepositoryProvider = Provider<AiRepository>((ref) => AiRepository(
  ref.watch(dioProvider),
  ref.watch(authRepositoryProvider),
  hasAccount: () => ref.read(authControllerProvider).asData?.value != null,
));

class AiRepository {
  AiRepository(this._dio, this._auth, {bool Function()? hasAccount}) : _hasAccount = hasAccount;
  static const _cancelKey = #aqerAiCancelToken;

  static Future<T> withCancellation<T>(CancelToken token, Future<T> Function() request) =>
      runZoned(request, zoneValues: {_cancelKey: token});

  final Dio _dio;
  final AuthRepository _auth;
  final bool Function()? _hasAccount;
  final Map<String, Future<Map<String, dynamic>>> _descriptions = {};
  ({int epoch, DateTime until})? _descriptionCooldown;

  DateTime? get descriptionRetryAt {
    final cooldown = _descriptionCooldown;
    return cooldown?.epoch == Stage6SecureSessionStore.instance.sessionEpoch ? cooldown?.until : null;
  }

  Future<Map<String, dynamic>> _post(String path, Map<String, dynamic> data, {bool private = false, Options? authOptions}) async {
    var auth = authOptions;
    if (auth == null && private) {
      auth = await _auth.requiredAuthOptions();
    } else if (auth == null && _hasAccount?.call() == true) {
      auth = await _auth.optionalAuthOptions();
    }
    final response = await _dio.post<Map<String, dynamic>>(path, data: data,
      cancelToken: Zone.current[_cancelKey] as CancelToken?,
      options: (auth ?? Options()).copyWith(receiveTimeout: const Duration(seconds: 45)));
    final body = response.data?['data'];
    if (body is! Map) throw StateError('Invalid assistant response.');
    return Map<String, dynamic>.from(body);
  }

  Future<Map<String, dynamic>> refine(String message, Map<String, dynamic> filters, int revision) async {
    final result = await _post('/ai/search', {'message': message.trim(), 'filters': filters, 'revision': revision});
    final updated = result['filters'];
    if (updated is! Map) return result;
    final next = Map<String, dynamic>.from(updated);
    final keyword = next['search'] as String?;
    final interpretedPlace = GovernorateSearch.canonical(keyword);
    final place = GovernorateSearch.inRequest(message);
    // A confirmed location from this request uses the spatial province key,
    // never a match against a listing title mentioning the place.
    if (place != null) {
      final sameProvince = filters['governorate_code'] == place.filters['governorate_code'] ||
          GovernorateSearch.canonical(filters['governorate'] as String?) == place.name;
      place.applyTo(next);
      if (interpretedPlace != null || (!sameProvince && keyword == filters['search'])) next.remove('search');
    } else if (interpretedPlace != null && keyword != filters['search']) {
      // Ignore an invented province; ordinary text still inherits the actual
      // location instead of searching a city suggested by the interpreter.
      if (filters['search'] == null) {
        next.remove('search');
      } else {
        next['search'] = filters['search'];
      }
    }
    return {...result, 'filters': next};
  }

  // A legacy listing can use an additional currency which the assistant cannot
  // price. Keep its monetary facts together in the editor until the user
  // explicitly selects a supported currency.
  Map<String, dynamic> _listingFacts(Map<String, dynamic> facts) {
    final currency = facts['currency'];
    if (currency == null || listingCurrencyPhrases.containsKey(currency)) return facts;
    return Map.of(facts)..removeWhere((key, value) =>
        const {'currency', 'price', 'monthly_rent', 'fixed_sai_amount'}.contains(key) ||
        key == 'sai_amount_type' && value == 'fixed');
  }

  Future<Map<String, dynamic>> listingFields(String message, Map<String, dynamic> facts, {int? propertyId, String? draftKey}) =>
    _post('/ai/listing-fields', {'sai_policy_version': 2, 'supports_sale_currencies': true, 'message': message.trim(), 'facts': _listingFacts(facts), if (propertyId != null) 'property_id': propertyId, if (draftKey != null) 'editor_draft_key': draftKey}, private: true);

  Future<Map<String, dynamic>> prepareListing(String message, Map<String, dynamic> facts, {int? propertyId, String? draftKey}) =>
    _post('/ai/listing-draft', {'sai_policy_version': 2, 'supports_sale_currencies': true, 'mode': 'prepare', 'message': message.trim(), 'facts': _listingFacts(facts),
      if (propertyId != null) 'property_id': propertyId, if (draftKey != null) 'editor_draft_key': draftKey}, private: true);

  Future<Map<String, dynamic>> listingCopy(Map<String, dynamic> facts, {int? propertyId, String? draftKey}) =>
    _post('/ai/listing-draft', {'sai_policy_version': 2, 'supports_sale_currencies': true, 'mode': 'copy', 'facts': _listingFacts(facts),
      if (propertyId != null) 'property_id': propertyId, if (draftKey != null) 'editor_draft_key': draftKey}, private: true);

  Future<Map<String, dynamic>> description(Map<String, dynamic> facts, {int? propertyId, String? draftKey, String sourceDescription = ''}) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final auth = await _auth.requiredAuthOptions();
    if (epoch != Stage6SecureSessionStore.instance.sessionEpoch) throw StateError('ACCOUNT_CHANGED');
    final input = {'facts': _listingFacts(facts), if (sourceDescription.trim().isNotEmpty) 'description': sourceDescription.trim(),
      if (propertyId != null) 'property_id': propertyId, if (draftKey != null) 'editor_draft_key': draftKey};
    // In-memory only; requests from different authenticated sessions never coalesce.
    final key = jsonEncode([epoch, auth.headers, input]);
    final pending = _descriptions[key];
    if (pending != null) return pending;
    if (descriptionRetryAt?.isAfter(DateTime.now()) == true) return Future.error(DescriptionRateLimit(descriptionRetryAt!));
    final request = _description(input, auth, epoch).whenComplete(() { _descriptions.remove(key); });
    _descriptions[key] = request;
    return request;
  }

  Future<Map<String, dynamic>> _description(Map<String, dynamic> input, Options auth, int epoch) async {
    try { return await _post('/ai/listing-description', input, authOptions: auth); }
    on DioException catch (error) {
      if (error.response?.statusCode == 429 && aiFeatureQuotaMessage(error) == null
          && epoch == Stage6SecureSessionStore.instance.sessionEpoch) {
        final raw = error.response?.headers.value('retry-after');
        int? seconds = int.tryParse(raw ?? '');
        if (seconds == null && raw != null) {
          try { seconds = HttpDate.parse(raw).difference(DateTime.now().toUtc()).inSeconds; } catch (_) {}
        }
        final data = error.response?.data;
        if (seconds == null && data is Map && data['retry_after_seconds'] is num) seconds = (data['retry_after_seconds'] as num).toInt();
        final until = DateTime.now().add(Duration(seconds: (seconds ?? 60).clamp(1, 86400).toInt()));
        _descriptionCooldown = (epoch: epoch, until: until);
        throw DescriptionRateLimit(until);
      }
      rethrow;
    }
  }

  Future<Map<String, dynamic>> rentalConditions(List<Map<String, dynamic>> conditions, {int? propertyId, String? draftKey}) =>
    _post('/ai/rental-conditions', {'rental_conditions': conditions, if (propertyId != null) 'property_id': propertyId, if (draftKey != null) 'editor_draft_key': draftKey}, private: true);

  Future<Map<String, dynamic>> question(int id, String question) => _post('/properties/$id/ask', {'question': question.trim()});
}

class DescriptionRateLimit implements Exception {
  const DescriptionRateLimit(this.retryAt);
  final DateTime retryAt;
}
