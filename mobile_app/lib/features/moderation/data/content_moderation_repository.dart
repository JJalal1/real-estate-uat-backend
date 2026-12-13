import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/network/api_client.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/auth_controller.dart';
import '../domain/content_moderation_models.dart';

final contentModerationRepositoryProvider =
    Provider<ContentModerationRepository>((ref) {
  final actor = ref.watch(authControllerProvider).asData?.value;
  final signature = (
    actor?.id,
    actor?.isActive,
    actor?.permissions.toString(),
    actor?.isPlatformOwner
  );
  var alive = true;
  ref.onDispose(() => alive = false);
  ref.listen(authControllerProvider, (_, next) {
    final current = next.asData?.value;
    if (signature !=
        (
          current?.id,
          current?.isActive,
          current?.permissions.toString(),
          current?.isPlatformOwner
        )) {
      alive = false;
    }
  });
  return ContentModerationRepository(
      ref.watch(dioProvider), ref.watch(accountRequestScopeProvider),
      isCurrent: () => alive);
});

class ContentModerationRepository {
  ContentModerationRepository(this._dio, this._scope,
      {bool Function()? isCurrent})
      : _isCurrent = isCurrent ?? (() => true),
        _epoch = Stage6SecureSessionStore.instance.sessionEpoch;
  static const _base = '/admin/content-moderation';
  final Dio _dio;
  final AccountRequestScope _scope;
  final bool Function() _isCurrent;
  final int _epoch;
  bool get isCurrent =>
      _isCurrent() &&
      _scope.isCurrent &&
      _epoch == Stage6SecureSessionStore.instance.sessionEpoch;
  void verify() {
    if (!isCurrent) throw StateError('ACCOUNT_CHANGED');
  }

  Future<Map<String, dynamic>> _request(String method, String path,
      {Map<String, Object?>? query, Map<String, Object?>? data}) async {
    verify();
    final auth = await _scope.options();
    verify();
    final response = await _dio.request<Map<String, dynamic>>('$_base$path',
        options: auth.copyWith(method: method),
        queryParameters: query,
        data: data);
    verify();
    if (response.data is! Map<String, dynamic>) {
      throw const FormatException('Missing moderation response.');
    }
    return response.data!;
  }

  Future<ModerationWorkspace> workspace() async => ModerationWorkspace.fromJson(
      moderationMap((await _request('GET', '/workspace'))['data']));

  Future<Map<String, dynamic>> penaltySimulationProposal() async =>
      moderationMap((await _request('GET', '/penalty-simulation'))['data']);

  Future<Map<String, dynamic>> enforcement({String? records, int page = 1, int? userId}) async {
    if (records != null && !const {'violations', 'sanctions', 'appeals'}.contains(records)) {
      throw ArgumentError('Invalid enforcement records.');
    }
    final path = records == null ? '/enforcement' : '/enforcement/$records';
    return moderationMap((await _request('GET', path, query: {
      'page': page,
      if (records != null && userId != null) 'user_id': userId,
    }))['data']);
  }

  Future<void> saveEnforcement(Map<String, Object> values) async {
    await _request('PATCH', '/enforcement', data: values);
  }

  Future<void> setEnforcementEmergency(int revision, bool stopped, String reason) async {
    await _request('PATCH', '/enforcement/emergency', data: {
      'expected_revision': revision, 'stopped': stopped, 'reason': reason,
    });
  }

  Future<Map<String, dynamic>> simulatePenalties(
      List<Map<String, Object>> cases) async => moderationMap(
      (await _request('POST', '/penalty-simulation', data: {'cases': cases}))[
          'data']);

  Future<ModerationPage<ModerationRule>> rules(
      {required String kind,
      int page = 1,
      String query = '',
      String? category,
      String? language}) async {
    if (!moderationKindLabels.containsKey(kind) || page < 1) {
      throw ArgumentError('Invalid rule filter.');
    }
    final body = await _request('GET', '/rules', query: {
      'kind': kind,
      'page': page,
      'per_page': 30,
      if (query.trim().isNotEmpty) 'q': query.trim(),
      if (category != null) 'category': category,
      if (language != null) 'language': language
    });
    return ModerationPage.fromJson(body, page, ModerationRule.fromJson);
  }

  Future<ModerationRuleSnapshot> rule(int id) async {
    final data = moderationMap((await _request('GET', '/rules/$id'))['data']);
    if (data['revision'] is! int || data['rule'] is! Map) {
      throw const FormatException('Invalid rule revision.');
    }
    return ModerationRuleSnapshot(
        ModerationRule.fromJson(moderationMap(data['rule'])),
        data['revision'] as int);
  }

  Future<void> saveRule(
      {int? id,
      required int expectedRevision,
      required String kind,
      required String category,
      required String pattern,
      required String language,
      required List<String> surfaces,
      required bool enabled,
      required bool evasion}) async {
    await _request(
        id == null ? 'POST' : 'PATCH', id == null ? '/rules' : '/rules/$id',
        data: {
          'expected_revision': expectedRevision,
          'kind': kind,
          'category': category,
          'pattern': pattern,
          'language': language,
          'surfaces': surfaces,
          'enabled': enabled,
          'evasion': evasion,
        });
  }

  Future<void> deleteRule(int id, int expectedRevision) async {
    await _request('DELETE', '/rules/$id',
        data: {'expected_revision': expectedRevision});
  }

  Future<void> setSurface(
      String surface, bool enabled, int expectedRevision) async {
    await _request('PATCH', '/surfaces/${Uri.encodeComponent(surface)}',
        data: {'expected_revision': expectedRevision, 'enabled': enabled});
  }

  Future<void> setPolicies(
      List<ModerationPolicy> policies, int expectedRevision) async {
    await _request('PATCH', '/policies', data: {
      'expected_revision': expectedRevision,
      'policies': policies.map((p) => p.toJson()).toList(growable: false)
    });
  }

  Future<ModerationStatistics> statistics(
          {String? since, String? until}) async =>
      ModerationStatistics.fromJson(
          moderationMap((await _request('GET', '/statistics', query: {
        if (since != null) 'since': since,
        if (until != null) 'until': until,
      }))['data']));

  Future<ModerationPage<ModerationEvent>> events(
      {String? status, int page = 1}) async {
    final body = await _request('GET', '/events', query: {
      'page': page,
      'per_page': 30,
      if (status != null) 'status': status
    });
    return ModerationPage.fromJson(body, page, ModerationEvent.fromJson);
  }

  Future<ModerationEventDetail> event(int id) async =>
      ModerationEventDetail.fromJson(
          moderationMap((await _request('GET', '/events/$id'))['data']));

  Future<void> decide(int id,
      {required int revision,
      required String decision,
      required String reason,
      String? severity}) async {
    if (!const {'approve', 'reject'}.contains(decision) ||
        !moderationDecisionReasons.containsKey(reason)) {
      throw ArgumentError('Invalid moderation decision.');
    }
    if (severity != null &&
        (decision != 'reject' || reason != 'policy_violation' ||
            !moderationViolationSeverityLabels.containsKey(severity))) {
      throw ArgumentError('Invalid moderation violation severity.');
    }
    await _request('POST', '/events/$id/decision', data: {
      'expected_revision': revision,
      'decision': decision,
      'reason': reason,
      if (severity != null) 'severity': severity,
    });
  }
}
