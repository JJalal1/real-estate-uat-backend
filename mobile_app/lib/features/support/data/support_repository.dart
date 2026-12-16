import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_client.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/auth_repository.dart';
import '../domain/support_models.dart';

final supportRepositoryProvider = Provider<SupportRepository>((ref) {
  return SupportRepository(
    ref.watch(dioProvider),
    ref.watch(authRepositoryProvider),
    requestScope: ref.watch(accountRequestScopeProvider),
  );
});

typedef SupportCaseSnapshot = ({SupportCaseDetails details, String? etag});

class SupportRepository {
  SupportRepository(this._dio, this._auth,
      {AccountRequestScope? requestScope}) : _requestScope = requestScope;

  final Dio _dio;
  final AuthRepository _auth;
  final AccountRequestScope? _requestScope;

  Future<Options> _sessionOptions() async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    _verifySession(epoch);
    return options;
  }

  void _verifySession(int epoch) {
    _requestScope?.verify();
    if (epoch != Stage6SecureSessionStore.instance.sessionEpoch) {
      throw StateError('ACCOUNT_CHANGED');
    }
  }

  Future<SupportCasePage> mine({int page = 1, int perPage = 30}) =>
      _casePage('/support/cases/mine', page: page, perPage: perPage, maxPerPage: 50,
          filters: const {'view': 'conversations'});

  Future<SupportCaseSummary?> activeAssistantConversation() async {
    final result = await _casePage('/support/cases/mine',
        page: 1, perPage: 1, maxPerPage: 50,
        filters: const {'view': 'assistant'});
    final candidate = result.items.firstOrNull;
    // Older servers ignore the view flag and can return an unrelated support case.
    return candidate != null &&
            candidate.kind == 'support_ticket' &&
            candidate.targetType == null &&
            candidate.reasonCode == 'other' &&
            !candidate.isClosed
        ? candidate
        : null;
  }

  Future<SupportCaseDetails> details(int caseId) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final response = await _dio.get<Map<String, dynamic>>(
      '/support/cases/$caseId',
      options: await _sessionOptions(),
    );
    _verifySession(epoch);
    return _details(response.data);
  }

  Future<SupportCaseDetails> reply(int caseId, String body, {
    String? attachment,
    String? clientKey,
    bool deferAssistant = false,
  }) => _casePost('/support/cases/$caseId/messages', data: {
        'body': body.trim(),
        if (clientKey != null) 'client_key': clientKey,
        if (deferAssistant) 'defer_assistant': attachment == null ? true : 1,
      }, attachment: attachment);

  Future<SupportCaseDetails> openInteraction(String channel, String body, String clientKey, {
    String? attachment,
    bool deferAssistant = false,
  }) => _casePost('/support/interactions', data: {
        'channel': channel,
        'body': body.trim(),
        'client_key': clientKey,
        if (deferAssistant) 'defer_assistant': attachment == null ? true : 1,
      }, attachment: attachment);

  Future<SupportCaseDetails> assistantReply(int caseId, int messageId) =>
      _casePost('/support/cases/$caseId/assistant-reply',
          data: {'message_id': messageId},
          receiveTimeout: const Duration(seconds: 45));

  Future<SupportCaseDetails> answerHandoffOffer(
    int caseId, {
    required int offerMessageId,
    required bool accepted,
  }) =>
      _casePost('/support/cases/$caseId/handoff', data: {
        'offer_message_id': offerMessageId,
        'accepted': accepted,
      });


  Future<SupportCaseDetails> reviewListingDecision(
    int listingId, String body, String clientKey, {String? attachment}
  ) => _casePost('/support/listing-decisions/$listingId/review',
      data: {'body': body.trim(), 'client_key': clientKey}, attachment: attachment);

  Future<SupportCaseDetails> reviewPublicationHold(int caseId) =>
      _casePost('/support/publication-holds/$caseId/review');

  Future<Map<String, dynamic>> listingDecision(int listingId) =>
      _interactionData('/support/listing-decisions/$listingId');

  Future<Map<String, dynamic>> publicationHold(int caseId) =>
      _interactionData('/support/publication-holds/$caseId');

  Future<Map<String, dynamic>> moderationNotice(int id) =>
      _interactionData('/support/moderation/$id');

  Future<void> appealModeration(int id, String body) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await _sessionOptions();
    _verifySession(epoch);
    final response = await _dio.post<Map<String, dynamic>>('/support/moderation/$id/appeal',
      data: {'body': body.trim()}, options: options);
    _verifySession(epoch);
    if (response.data?['data'] case {'reference': final String ref} when ref.isNotEmpty) {
      return;
    }
    throw const FormatException('Invalid moderation appeal receipt.');
  }

  Future<void> decideModerationAppeal(int caseId, String decision, String reason, String clientKey) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await _sessionOptions();
    _verifySession(epoch);
    final response = await _dio.post<Map<String, dynamic>>('/admin/support/cases/$caseId/moderation-appeal',
      data: {'decision': decision, 'reason': reason.trim(), 'client_key': clientKey}, options: options);
    _verifySession(epoch);
    if (response.data?['data'] case {'saved': true}) return;
    throw const FormatException('Invalid appeal decision receipt.');
  }

  Future<void> restorePublication(int caseId, String reason) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await _sessionOptions();
    _verifySession(epoch);
    await _dio.post<void>('/admin/support/cases/$caseId/restore-publication',
      data: {'reason': reason.trim()}, options: options);
    _verifySession(epoch);
  }

  Future<Map<String, dynamic>> suggestReply(int caseId) =>
      _interactionData('/admin/support/cases/$caseId/suggestion');

  Future<Map<String, dynamic>> _interactionData(String path) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final response = await _dio.get<Map<String, dynamic>>(path, options: await _sessionOptions());
    _verifySession(epoch);
    final data = response.data?['data'];
    if (data is! Map<String, dynamic>) throw StateError('Invalid support response.');
    return data;
  }

  Future<List<Map<String, dynamic>>> help() async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final response = await _dio.get<Map<String, dynamic>>('/support/help', options: await _sessionOptions());
    _verifySession(epoch);
    return (response.data?['data'] as List? ?? const []).whereType<Map<String, dynamic>>().toList();
  }

  Future<List<int>> file(int caseId, int fileId, {required bool staff}) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final path = staff ? '/admin/support/cases' : '/support/cases';
    final response = await _dio.get<List<int>>('$path/$caseId/files/$fileId',
        options: (await _sessionOptions()).copyWith(responseType: ResponseType.bytes));
    _verifySession(epoch);
    return response.data ?? const [];
  }

  Future<SupportAdminSummary> adminSummary() async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    _verifySession(epoch);
    final response = await _dio.get<Map<String, dynamic>>(
      '/admin/support/summary',
      options: options,
    );
    _verifySession(epoch);
    final data = response.data?['data'];
    if (data is! Map<String, dynamic>) {
      throw StateError('Invalid support summary response.');
    }
    return SupportAdminSummary.fromJson(data);
  }

  Future<SupportCasePage> adminCases({
    int page = 1,
    int perPage = 40,
    String? kind,
    String? status,
    bool? escalated,
    bool assignedToMe = false,
    int? assignedToUserId,
  }) => _casePage('/admin/support/cases', page: page, perPage: perPage,
      maxPerPage: 100, filters: {
        if (kind != null && kind.isNotEmpty) 'kind': kind,
        if (status != null && status.isNotEmpty) 'status': status,
        if (escalated != null) 'escalated': escalated ? 1 : 0,
        if (assignedToMe) 'assigned_to_me': 1,
        if (assignedToUserId != null) 'assigned_to_user_id': assignedToUserId,
      });

  Future<SupportCasePage> _casePage(String path, {
    required int page, required int perPage, required int maxPerPage,
    Map<String, dynamic> filters = const {},
  }) async {
    if (page < 1 || perPage < 1 || perPage > maxPerPage) {
      throw ArgumentError('Invalid support case page.');
    }
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    _verifySession(epoch);
    final response = await _dio.get<Map<String, dynamic>>(path,
      queryParameters: {...filters, 'page': page, 'per_page': perPage},
      options: options);
    _verifySession(epoch);
    final rows = response.data?['data'];
    final meta = response.data?['meta'];
    if (rows is! List || meta is! Map ||
        meta['current_page'] is! int || meta['current_page'] != page ||
        meta['last_page'] is! int || (meta['last_page'] as int) < 1 ||
        meta['total'] is! int || (meta['total'] as int) < 0 ||
        rows.any((row) => row is! Map)) {
      throw StateError('Invalid support case page response.');
    }
    return SupportCasePage(
      items: rows.whereType<Map>().map((row) => SupportCaseSummary.fromJson(
        row.map((key, value) => MapEntry(key.toString(), value))))
          .toList(growable: false),
      currentPage: page, lastPage: meta['last_page'] as int,
      total: meta['total'] as int, unreadCount: (meta['unread_count'] as num?)?.toInt() ?? 0);
  }

  Future<SupportCaseDetails> adminDetails(int caseId) async =>
      (await adminSnapshot(caseId))!.details;

  Future<SupportCaseSnapshot?> adminSnapshot(int caseId, {String? etag}) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await _sessionOptions();
    final response = await _dio.get<Map<String, dynamic>>(
      '/admin/support/cases/$caseId',
      options: etag == null
          ? options
          : options.copyWith(
              headers: {...?options.headers, 'If-None-Match': etag},
              validateStatus: (status) =>
                  status == 304 || (status != null && status >= 200 && status < 300),
            ),
    );
    _verifySession(epoch);
    if (etag != null && response.statusCode == 304) return null;
    return (details: _details(response.data), etag: response.headers.value('etag'));
  }

  Future<SupportCaseDetails> start(int caseId) =>
      _casePost('/admin/support/cases/$caseId/start');

  Future<SupportCaseDetails> adminReply(int caseId, String body, {String? clientKey}) =>
      _casePost('/admin/support/cases/$caseId/reply',
          data: {'body': body.trim(), if (clientKey != null) 'client_key': clientKey});

  Future<SupportCaseDetails> internalNote(int caseId, String body) =>
      _casePost('/admin/support/cases/$caseId/note',
          data: {'body': body.trim()});

  Future<SupportCaseDetails> setStatus(int caseId, String status) async {
    final response = await _dio.patch<Map<String, dynamic>>(
      '/admin/support/cases/$caseId/status',
      data: {'status': status},
      options: await _sessionOptions(),
    );
    return _details(response.data);
  }

  Future<SupportCaseDetails> assign(int caseId, int userId) async {
    final response = await _dio.put<Map<String, dynamic>>(
      '/admin/support/cases/$caseId/assign',
      data: {'user_id': userId},
      options: await _sessionOptions(),
    );
    return _details(response.data);
  }

  Future<SupportCaseDetails> reopen(int caseId, String reason) =>
      _casePost('/admin/support/cases/$caseId/reopen',
          data: {'reason': reason.trim()});

  Future<SupportCaseDetails> escalate(int caseId, String reason) =>
      _casePost('/admin/support/cases/$caseId/escalate',
          data: {'reason': reason.trim()});

  Future<List<SupportAgentItem>> agents() async {
    final response = await _dio.get<Map<String, dynamic>>(
      '/admin/support/agents',
      options: await _sessionOptions(),
    );
    final rows = response.data?['data'] as List<dynamic>? ?? const [];
    return rows
        .whereType<Map<String, dynamic>>()
        .map(SupportAgentItem.fromJson)
        .toList(growable: false);
  }

  Future<SupportUserContext> userContext(int userId) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final response = await _dio.get<Map<String, dynamic>>(
      '/admin/support/users/$userId',
      options: await _sessionOptions(),
    );
    _verifySession(epoch);
    final data = response.data?['data'];
    if (data is! Map<String, dynamic>) {
      throw StateError('Invalid support user response.');
    }
    return SupportUserContext.fromJson(data);
  }

  Future<void> restoreFinancialHold(int userId, String reason) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    await _dio.post<Map<String, dynamic>>(
      '/admin/support/users/$userId/financial-hold/restore',
      data: {'reason': reason.trim()},
      options: await _sessionOptions(),
    );
    _verifySession(epoch);
  }

  Future<List<SupportWorkLogItem>> worklog({int? userId, int days = 14}) async {
    final response = await _dio.get<Map<String, dynamic>>(
      '/admin/support/worklog',
      queryParameters: {
        if (userId != null) 'user_id': userId,
        'days': days,
      },
      options: await _sessionOptions(),
    );
    final rows = response.data?['data'] as List<dynamic>? ?? const [];
    return rows
        .whereType<Map<String, dynamic>>()
        .map(SupportWorkLogItem.fromJson)
        .toList(growable: false);
  }

  Future<void> hideComment(int commentId, String reason) =>
      _moderate('/admin/community/comments/$commentId/hide', reason);
  Future<void> hideRating(int ratingId, String reason) =>
      _moderate('/admin/community/ratings/$ratingId/hide', reason);

  Future<void> restoreComment(int id) => _moderate('/admin/community/comments/$id/unhide');
  Future<void> restoreRating(int id) => _moderate('/admin/community/ratings/$id/unhide');

  Future<int> escalateOverdue() async {
    final response = await _dio.post<Map<String, dynamic>>(
      '/admin/support/escalate-overdue',
      options: await _sessionOptions(),
    );
    final data = response.data?['data'];
    if (data is Map<String, dynamic>) {
      final raw = data['escalated_count'];
      if (raw is num) return raw.toInt();
      return int.tryParse(raw?.toString() ?? '') ?? 0;
    }
    return 0;
  }

  Future<SupportCaseDetails> _casePost(String path,
      {Map<String, dynamic>? data, String? attachment, Duration? receiveTimeout}) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final payload = attachment == null
        ? data
        : FormData.fromMap({...?data, 'attachment': await MultipartFile.fromFile(attachment)});
    final options = (await _sessionOptions()).copyWith(receiveTimeout: receiveTimeout);
    _verifySession(epoch);
    final response = await _dio.post<Map<String, dynamic>>(
      path, data: payload, options: options,
    );
    _verifySession(epoch);
    return _details(response.data);
  }

  Future<void> _moderate(String path, [String? reason]) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await _sessionOptions();
    _verifySession(epoch);
    await _dio.post<void>(
      path,
      data: reason == null ? null : {'reason': reason.trim()},
      options: options,
    );
    _verifySession(epoch);
  }

  SupportCaseDetails _details(Map<String, dynamic>? body) {
    final data = body?['data'];
    if (data is! Map<String, dynamic>) {
      throw StateError('Invalid support case response.');
    }
    return SupportCaseDetails.fromJson(data);
  }
}
