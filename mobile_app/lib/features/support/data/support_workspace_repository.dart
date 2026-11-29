import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_client.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/auth_repository.dart';
import '../../regions/domain/region_models.dart';
import '../domain/support_workspace_models.dart';

final supportWorkspaceRepositoryProvider =
    Provider<SupportWorkspaceRepository>((ref) {
  return SupportWorkspaceRepository(
    ref.watch(dioProvider),
    ref.watch(authRepositoryProvider),
    requestScope: ref.watch(accountRequestScopeProvider),
  );
});

final supportWorkspaceRevisionProvider = StateProvider<int>((_) => 0);

class SupportWorkspaceRepository {
  SupportWorkspaceRepository(this._dio, this._auth,
      {AccountRequestScope? requestScope}) : _requestScope = requestScope;

  final Dio _dio;
  final AuthRepository _auth;
  final AccountRequestScope? _requestScope;

  Future<Map<String, dynamic>> statistics(String from, String to) async =>
      (await _workspaceData('GET', '/admin/workspace/team-statistics', query: {'from': from, 'to': to})) as Map<String, dynamic>;

  Future<List<SupportStaffContact>> staffContacts() async {
    final rows = await _workspaceData('GET', '/admin/workspace/staff-contacts', query: {'directory': 1});
    return (rows as List).whereType<Map<String, dynamic>>().map(SupportStaffContact.fromJson).toList(growable: false);
  }

  Future<List<SupportStaffThread>> staffThreads() async {
    final rows = await _workspaceData('GET', '/admin/workspace/staff-messages');
    return (rows as List? ?? const []).whereType<Map<String, dynamic>>()
        .map(SupportStaffThread.fromJson).toList(growable: false);
  }

  Future<SupportStaffThread> openStaffThread({int? memberId, int? teamId, String? channel}) async =>
      SupportStaffThread.fromJson(await _workspaceData('POST', '/admin/workspace/staff-messages', body: {
        'channel': channel ?? (memberId == null ? 'executive' : 'team'),
        if (memberId != null) 'member_id': memberId,
        if (teamId != null) 'team_id': teamId,
      }) as Map<String, dynamic>);

  Future<SupportStaffThread> staffThread(int id, {int? before}) async =>
      SupportStaffThread.fromJson(await _workspaceData('GET', '/admin/workspace/staff-messages/$id',
        query: {if (before != null) 'before': before}) as Map<String, dynamic>);

  Future<SupportStaffThread> sendStaffMessage(int id, String body, String clientKey, {int? taskId}) async =>
      SupportStaffThread.fromJson(await _workspaceData('POST', '/admin/workspace/staff-messages/$id', body: {
        'body': body, 'client_key': clientKey, if (taskId != null) 'task_id': taskId,
      }) as Map<String, dynamic>);

  Future<SupportWorkspaceDashboard> dashboard() async {
    return _dashboard();
  }

  Future<SupportWorkspaceDashboard> agentDashboard() =>
      _dashboard(actingAsAgent: true);

  Future<SupportWorkspaceDashboard> _dashboard({bool actingAsAgent = false}) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    _verifyTaskSession(epoch);
    final response = await _dio.get<Map<String, dynamic>>(
      '/admin/workspace/dashboard',
      queryParameters: {
        'workspace_v2': 1,
        if (actingAsAgent) 'acting_as_agent': 1,
      },
      options: options,
    );
    _verifyTaskSession(epoch);
    final data = response.data?['data'];
    if (data is! Map) {
      throw StateError('Invalid workspace dashboard response.');
    }
    return SupportWorkspaceDashboard.fromJson(
      data.map((key, value) => MapEntry(key.toString(), value)),
    );
  }

  Future<SupportTaskPage> tasks({
    int page = 1,
    int perPage = 40,
    String scope = 'inbox',
    String? type,
    String? category,
    String? status,
    String? priority,
    String? severity,
    int? assigneeId,
    DateTime? createdFrom,
    DateTime? createdTo,
    bool overdue = false,
    bool actingAsAgent = false,
  }) async {
    if (page < 1 || perPage < 1 || perPage > 100) {
      throw ArgumentError('Invalid support task page.');
    }
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    _verifyTaskSession(epoch);
    final response = await _dio.get<Map<String, dynamic>>(
      '/admin/workspace/tasks',
      queryParameters: {
        'scope': scope,
        if (type != 'account_verification') 'workspace_v2': 1,
        if (type != null && type.isNotEmpty) 'type': type,
        if (category != null && category.isNotEmpty) 'category': category,
        if (status != null && status.isNotEmpty) 'status': status,
        if (priority != null && priority.isNotEmpty) 'priority': priority,
        if (severity != null && severity.isNotEmpty) 'severity': severity,
        if (assigneeId != null) 'assignee_id': assigneeId,
        if (createdFrom != null) 'created_from': createdFrom.toIso8601String(),
        if (createdTo != null) 'created_to': createdTo.toIso8601String(),
        if (overdue) 'overdue': 1,
        if (actingAsAgent) 'acting_as_agent': 1,
        'page': page,
        'per_page': perPage,
      },
      options: options,
    );
    _verifyTaskSession(epoch);
    return _page(response.data, page);
  }

  SupportTaskPage _page(Map<String, dynamic>? body, int page) {
    final rows = body?['data'];
    final meta = body?['meta'];
    if (rows is! List || meta is! Map ||
        meta['current_page'] is! int || meta['current_page'] != page ||
        meta['last_page'] is! int || (meta['last_page'] as int) < 1 ||
        meta['total'] is! int || (meta['total'] as int) < 0 ||
        rows.any((row) => row is! Map)) {
      throw StateError('Invalid support task page response.');
    }
    final items = rows
        .whereType<Map>()
        .map(
          (row) => SupportTaskItem.fromJson(
            row.map((key, value) => MapEntry(key.toString(), value)),
          ),
        )
        .toList(growable: false);
    return SupportTaskPage(items: items, currentPage: page,
      lastPage: _intValue(meta['last_page']), total: _intValue(meta['total']));
  }

  Future<SupportTaskItem> claim(int taskId, {bool actingAsAgent = false}) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    _verifyTaskSession(epoch);
    final response = await _dio.post<Map<String, dynamic>>(
      '/admin/workspace/tasks/$taskId/claim',
      data: {if (actingAsAgent) 'acting_as_agent': true},
      options: options,
    );
    _verifyTaskSession(epoch);
    return _task(response.data);
  }

  Future<SupportTaskItem> task(int taskId) async {
    return _loadTask(taskId);
  }

  Future<SupportTaskItem> agentTask(int taskId) =>
      _loadTask(taskId, actingAsAgent: true);

  Future<SupportTaskItem> _loadTask(int taskId, {bool actingAsAgent = false}) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    _verifyTaskSession(epoch);
    final response = await _dio.get<Map<String, dynamic>>(
      '/admin/workspace/tasks/$taskId',
      queryParameters: {if (actingAsAgent) 'acting_as_agent': 1},
      options: options,
    );
    _verifyTaskSession(epoch);
    final item = _task(response.data);
    if (item.id != taskId) throw StateError('Invalid support task response.');
    return item;
  }

  void _verifyTaskSession(int epoch) {
    _requestScope?.verify();
    if (epoch != Stage6SecureSessionStore.instance.sessionEpoch) {
      throw StateError('ACCOUNT_CHANGED');
    }
  }

  Future<SupportTaskItem> release(int taskId) =>
      _taskPost('/admin/workspace/tasks/$taskId/release');

  Future<SupportTaskItem> assign(int taskId, int userId) async {
    final response = await _dio.put<Map<String, dynamic>>(
      '/admin/workspace/tasks/$taskId/assign',
      data: {'user_id': userId},
      options: await _auth.requiredAuthOptions(),
    );
    return _task(response.data);
  }

  Future<SupportTaskItem> classify(
    int taskId, {
    required String priority,
    String? severity,
    String? category,
    bool actingAsAgent = false,
  }) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    _verifyTaskSession(epoch);
    final response = await _dio.patch<Map<String, dynamic>>(
      '/admin/workspace/tasks/$taskId/classification',
      data: {
        'priority': priority,
        if (severity != null) 'severity': severity,
        if (category != null) 'category': category,
        if (actingAsAgent) 'acting_as_agent': true,
      },
      options: options,
    );
    _verifyTaskSession(epoch);
    return _task(response.data);
  }

  Future<SupportTaskPage> messages({required int page, bool actingAsAgent = false}) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    _verifyTaskSession(epoch);
    final response = await _dio.get<Map<String, dynamic>>(
      '/admin/workspace/support-messages',
      queryParameters: {'page': page, if (actingAsAgent) 'acting_as_agent': 1},
      options: options,
    );
    _verifyTaskSession(epoch);
    return _page(response.data, page);
  }

  Future<List<SupportTeamCandidate>> teamCandidates(String query) async {
    final data = await _workspaceData(
      'GET', '/admin/workspace/teams/candidates', query: {'q': query},
    );
    return _rows(data).map(SupportTeamCandidate.fromJson).toList(growable: false);
  }

  Future<List<GovernorateModel>> teamGovernorates() async {
    final data = await _workspaceData('GET', '/admin/workspace/teams/governorates');
    return GovernorateModel.fromRows(_rows(data));
  }

  Future<List<SupportTeamMembership>> teamMemberships(int teamId) async {
    final data = await _workspaceData('GET', '/admin/workspace/teams/$teamId/members');
    return _rows(data).map(SupportTeamMembership.fromJson).toList(growable: false);
  }

  Future<void> createTeam({required int governorateId, required String name}) async {
    await _workspaceData('POST', '/admin/workspace/teams', body: {
      'governorate_id': governorateId,
      'name': name,
    });
  }

  Future<void> setTeamMembership(int teamId, int userId, {
    required bool agent,
    required bool manager,
    required bool reviewPayments,
    required bool reviewListings,
    bool reviewReports = true,
  }) async {
    await _workspaceData('PUT', '/admin/workspace/teams/$teamId/membership/$userId', body: {
      'agent': agent,
      'manager': manager,
      if (agent) 'review_payments': reviewPayments,
      if (agent) 'review_listings': reviewListings,
      if (agent) 'review_reports': reviewReports,
    });
  }

  Future<dynamic> _workspaceData(
    String method,
    String path, {
    Map<String, dynamic>? query,
    Map<String, dynamic>? body,
  }) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    _verifyTaskSession(epoch);
    final response = await _dio.request<Map<String, dynamic>>(
      path,
      options: options.copyWith(method: method),
      queryParameters: query,
      data: body,
    );
    _verifyTaskSession(epoch);
    return response.data?['data'];
  }

  Iterable<Map<String, dynamic>> _rows(dynamic data) {
    if (data is! List) throw StateError('Invalid support workspace response.');
    return data.whereType<Map>().map(
      (row) => row.map((key, value) => MapEntry(key.toString(), value)),
    );
  }

  Future<SupportTaskItem> setOperationalStatus(
    int taskId,
    String status, {
    bool actingAsAgent = false,
  }) async {
    final response = await _dio.patch<Map<String, dynamic>>(
      '/admin/workspace/tasks/$taskId/operational-status',
      data: {'status': status, if (actingAsAgent) 'acting_as_agent': true},
      options: await _auth.requiredAuthOptions(),
    );
    return _task(response.data);
  }

  Future<SupportTaskItem> escalate(
    int taskId,
    String reason, {
    bool actingAsAgent = false,
  }) async {
    final response = await _dio.post<Map<String, dynamic>>(
      '/admin/workspace/tasks/$taskId/escalate',
      data: {
        'reason': reason,
        if (actingAsAgent) 'acting_as_agent': true,
      },
      options: await _auth.requiredAuthOptions(),
    );
    return _task(response.data);
  }

  Future<SupportTaskItem> resolveEscalation(int taskId, String note) async {
    final response = await _dio.post<Map<String, dynamic>>(
      '/admin/workspace/tasks/$taskId/resolve-escalation',
      data: {'note': note},
      options: await _auth.requiredAuthOptions(),
    );
    return _task(response.data);
  }

  Future<void> forwardToExecutive(int taskId, String reason) async {
    await _workspaceData('POST', '/admin/workspace/tasks/$taskId/forward-to-executive',
      body: {'reason': reason});
  }

  Future<SupportTaskItem> reopen(int taskId) =>
      _taskPost('/admin/workspace/tasks/$taskId/reopen');

  Future<SupportTaskItem> requestDocuments(
    int taskId,
    String note, {
    bool actingAsAgent = false,
  }) async {
    final response = await _dio.post<Map<String, dynamic>>(
      '/admin/workspace/tasks/$taskId/request-documents',
      data: {'note': note, if (actingAsAgent) 'acting_as_agent': true},
      options: await _auth.requiredAuthOptions(),
    );
    return _task(response.data);
  }

  Future<SupportTaskItem> rejectVerification(
    int taskId,
    String reason, {
    bool actingAsAgent = false,
  }) async {
    final response = await _dio.post<Map<String, dynamic>>(
      '/admin/workspace/tasks/$taskId/reject-verification',
      data: {'reason': reason, if (actingAsAgent) 'acting_as_agent': true},
      options: await _auth.requiredAuthOptions(),
    );
    return _task(response.data);
  }

  Future<List<SupportTaskEventItem>> taskEvents(int taskId) async {
    final response = await _dio.get<Map<String, dynamic>>(
      '/admin/workspace/tasks/$taskId/events',
      options: await _auth.requiredAuthOptions(),
    );
    final rows = response.data?['data'];
    if (rows is! List) return const <SupportTaskEventItem>[];
    return rows
        .whereType<Map>()
        .map(
          (row) => SupportTaskEventItem.fromJson(
            row.map((key, value) => MapEntry(key.toString(), value)),
          ),
        )
        .toList(growable: false);
  }

  Future<List<SupportTeamMember>> team() => teamActivity();

  Future<List<SupportTeamMember>> teamActivity({String? period}) async {
    final rows = await _workspaceData('GET', '/admin/workspace/team',
      query: {if (period != null) 'period': period});
    return (rows as List).whereType<Map>().map((row) => SupportTeamMember.fromJson(
      Map<String, dynamic>.from(row),
    )).toList(growable: false);
  }

  Future<List<SupportTeamSummary>> teams() async {
    final response = await _dio.get<Map<String, dynamic>>(
      '/admin/workspace/teams',
      options: await _auth.requiredAuthOptions(),
    );
    final rows = response.data?['data'];
    if (rows is! List) return const <SupportTeamSummary>[];
    return rows.whereType<Map>().map((row) => SupportTeamSummary.fromJson(
      row.map((key, value) => MapEntry(key.toString(), value)),
    )).toList(growable: false);
  }

  Future<void> updateTeamMember(
    int userId, {
    required int teamId,
    required bool isAvailable,
    required int capacity,
  }) async {
    await _dio.put<Map<String, dynamic>>(
      '/admin/workspace/team/members/$userId',
      data: {
        'team_id': teamId,
        'is_available': isAvailable,
        'capacity': capacity,
      },
      options: await _auth.requiredAuthOptions(),
    );
  }

  Future<int> redistributeMember(int userId) async {
    final response = await _dio.post<Map<String, dynamic>>(
      '/admin/workspace/team/members/$userId/redistribute',
      options: await _auth.requiredAuthOptions(),
    );
    final data = response.data?['data'];
    if (data is Map) return _intValue(data['released_tasks']);
    return 0;
  }

  Future<SupportTaskItem> _taskPost(String path) async {
    final response = await _dio.post<Map<String, dynamic>>(
      path,
      options: await _auth.requiredAuthOptions(),
    );
    return _task(response.data);
  }

  SupportTaskItem _task(Map<String, dynamic>? body) {
    final data = body?['data'];
    if (data is! Map) throw StateError('Invalid support task response.');
    return SupportTaskItem.fromJson(
      data.map((key, value) => MapEntry(key.toString(), value)),
    );
  }

  int _intValue(dynamic value) {
    if (value is num) return value.toInt();
    return int.tryParse(value?.toString() ?? '') ?? 0;
  }
}
