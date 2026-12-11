import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_client.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/auth_repository.dart';
import '../../support/domain/support_workspace_models.dart';
import '../domain/general_manager_insights.dart';

final generalManagerRepositoryProvider = Provider<GeneralManagerRepository>((ref) {
  return GeneralManagerRepository(
    ref.watch(dioProvider),
    ref.watch(authRepositoryProvider),
    requestScope: ref.watch(accountRequestScopeProvider),
  );
});

class GeneralManagerRepository {
  GeneralManagerRepository(this._dio, this._auth, {AccountRequestScope? requestScope})
      : _requestScope = requestScope;

  final Dio _dio;
  final AuthRepository _auth;
  final AccountRequestScope? _requestScope;

  static const _path = '/admin/workspace/general-manager';

  Future<GeneralManagerOperations> operations(String period, {int? governorateId}) async {
    final result = await _request('GET', '$_path/operations', query: {
      'period': period,
      if (governorateId != null) 'governorate_id': governorateId,
    });
    return GeneralManagerOperations.fromJson(_map(result['data']));
  }

  Future<Map<String, dynamic>> records(String metric, String period, int page,
      {int? governorateId, String? type}) =>
      _request('GET', '$_path/records', query: {
        'metric': metric, 'period': period, 'page': page,
        if (governorateId != null) 'governorate_id': governorateId,
        if (type != null) 'type': type,
      });

  Future<Map<String, dynamic>> professionalVerificationRecords(int page,
          {int? governorateId, String? state, String? search}) =>
      _request('GET', '$_path/records', query: {
        'metric': 'verifications',
        'page': page,
        if (governorateId != null) 'governorate_id': governorateId,
        if (state != null) 'state': state,
        if (search != null && search.isNotEmpty) 'search': search,
      });

  Future<SupportTaskPage> decisions({int? governorateId, int page = 1}) async {
    final result = await _request('GET', '$_path/decisions', query: {
      'page': page,
      if (governorateId != null) 'governorate_id': governorateId,
    });
    final meta = _map(result['meta']);
    return SupportTaskPage(
      items: (result['data'] as List).map((row) => SupportTaskItem.fromJson(_map(row))).toList(),
      currentPage: meta['current_page'] as int,
      lastPage: meta['last_page'] as int,
      total: meta['total'] as int,
    );
  }

  Future<SupportTaskItem> decision(int id) async {
    final result = await _request('GET', '$_path/decisions/$id');
    return SupportTaskItem.fromJson(_map(result['data']));
  }

  Future<void> resolveDecision(int id, String note) async {
    await _request('POST', '$_path/decisions/$id/resolve', data: {'note': note});
  }

  Future<Map<String, dynamic>> _request(String method, String path,
      {Map<String, dynamic>? query, Object? data}) async {
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    final response = await _dio.request<Map<String, dynamic>>(
      path, queryParameters: query, data: data, options: options.copyWith(method: method),
    );
    _requestScope?.verify();
    return _map(response.data);
  }

  static Map<String, dynamic> _map(Object? value) {
    if (value is! Map) throw StateError('Invalid general manager response.');
    return Map<String, dynamic>.from(value);
  }

  Future<GeneralManagerInsights> insights() async {
    final result = await _request('GET', '$_path/insights');
    return GeneralManagerInsights.fromJson(_map(result['data']));
  }

  Future<GeneralManagerInsights> market() => _loadMarket();

  Future<GeneralManagerInsights> filteredMarket(String period,
          {int? governorateId}) =>
      _loadMarket(query: {
        'period': period,
        if (governorateId != null) 'governorate_id': governorateId,
      });

  Future<GeneralManagerInsights> _loadMarket({Map<String, dynamic>? query}) async {
    final result = await _request('GET', '$_path/market', query: query);
    return GeneralManagerInsights.fromJson({'market': _map(result['data'])});
  }

  Future<List<Map<String, dynamic>>> activity() async {
    final result = await _request('GET', '$_path/activity');
    return (result['data'] as List).map(_map).toList(growable: false);
  }

  Future<List<GeneralManagerPlaceResult>> searchPlaces(String query) async {
    final q = query.trim();
    if (q.length < 2) return const <GeneralManagerPlaceResult>[];
    final response = await _request('GET', '$_path/place-search', query: {'q': q});
    final data = response['data'];
    if (data is! List) return const <GeneralManagerPlaceResult>[];
    return data
        .whereType<Map>()
        .map((item) => GeneralManagerPlaceResult.fromJson(
              item.map((key, value) => MapEntry(key.toString(), value)),
            ))
        .toList(growable: false);
  }

  Stream<Map<String, dynamic>> assistant({
    required String question,
    String? period,
    required bool compare,
    required CancelToken cancelToken,
  }) async* {
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    final response = await _dio.post<ResponseBody>('$_path/assistant',
      data: {'question': question, if (period != null) 'period': period, 'compare': compare},
      cancelToken: cancelToken,
      options: options.copyWith(responseType: ResponseType.stream,
        headers: {...?options.headers, 'Accept': 'application/x-ndjson'},
        receiveTimeout: const Duration(seconds: 20)));
    final body = response.data;
    if (body == null || !(response.headers.value('content-type')?.contains('application/x-ndjson') ?? false)) {
      throw const FormatException('Invalid assistant stream.');
    }
    var expected = 'ready';
    await for (final line in utf8.decoder.bind(body.stream).transform(const LineSplitter())) {
      _requestScope?.verify();
      if (cancelToken.isCancelled) return;
      if (line.trim().isEmpty) continue;
      if (line.length > 32000) throw const FormatException('Invalid assistant stream.');
      final frame = _map(jsonDecode(line));
      final event = frame['event'];
      if ((event != expected && !(event == 'error' && expected != 'ready')) || frame['data'] is! Map) {
        throw const FormatException('Invalid assistant frame.');
      }
      yield frame;
      if (event == 'complete' || event == 'error') return;
      expected = event == 'ready' ? 'facts' : 'complete';
    }
    if (!cancelToken.isCancelled) throw const FormatException('Incomplete assistant stream.');
  }
}
