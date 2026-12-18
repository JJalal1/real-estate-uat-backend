import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_client.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/domain/access_models.dart';

final managerAdministrationRepositoryProvider =
    Provider<ManagerAdministrationRepository>((ref) {
  return ManagerAdministrationRepository(
    ref.watch(dioProvider),
    ref.watch(accountRequestScopeProvider),
  );
});

class AdministrationPage<T> {
  const AdministrationPage(this.items, this.page, this.lastPage);

  final List<T> items;
  final int page;
  final int lastPage;

  bool get hasNext => page < lastPage;
}

class ManagerAdministrationRepository {
  const ManagerAdministrationRepository(this._dio, this._scope);

  static const _workspace = '/admin/workspace/general-manager';
  final Dio _dio;
  final AccountRequestScope _scope;

  Future<AdministrationPage<AccessUserSummary>> accounts({
    String search = '',
    String? type,
    String? status,
    int? userId,
    int page = 1,
  }) =>
      _page(
        '/admin/access/users',
        {
          if (search.trim().isNotEmpty) 'search': search.trim(),
          if (type != null) 'type': type,
          if (status != null) 'status': status,
          if (userId != null) 'user_id': userId,
          'page': page,
        },
        AccessUserSummary.fromJson,
      );

  Future<AdministrationPage<ManagerAuditEvent>> audit({
    String? action,
    String? period,
    int? targetUserId,
    int page = 1,
    int perPage = 25,
  }) =>
      _page(
        '$_workspace/activity',
        {
          if (action != null) 'action': action,
          if (period != null) 'period': period,
          if (targetUserId != null) 'target_user_id': targetUserId,
          'page': page,
          'per_page': perPage,
        },
        ManagerAuditEvent.fromJson,
      );

  Future<AdministrationPage<ManagerRestriction>> restrictions({
    String search = '',
    String? scope,
    String? kind,
    int? userId,
    bool? active,
    int page = 1,
  }) =>
      _page(
        '$_workspace/restrictions',
        {
          if (search.trim().isNotEmpty) 'search': search.trim(),
          if (scope != null) 'scope': scope,
          if (kind != null) 'kind': kind,
          if (userId != null) 'user_id': userId,
          if (active != null) 'active': active ? 1 : 0,
          'page': page,
        },
        ManagerRestriction.fromJson,
      );

  Future<List<ManagerRestrictionReceivable>> eligibleReceivables(
      int userId) async {
    final result = await _page(
      '$_workspace/accounts/$userId/restriction-receivables',
      const {},
      ManagerRestrictionReceivable.fromJson,
    );
    return result.items;
  }

  Future<void> applyRestriction(
    int userId, {
    required String kind,
    required String reason,
    int? durationDays,
    int? receivableId,
  }) =>
      _post('$_workspace/accounts/$userId/restrictions', {
        'kind': kind,
        'reason': reason,
        if (durationDays != null) 'duration_days': durationDays,
        if (receivableId != null) 'receivable_id': receivableId,
      });

  Future<void> liftRestriction(int id, String reason) =>
      _post('$_workspace/restrictions/$id/lift', {'reason': reason});

  Future<void> _post(String path, Map<String, Object> body) async {
    await _dio.post<void>(path, data: body, options: await _scope.options());
    _scope.verify();
  }

  Future<AdministrationPage<T>> _page<T>(
    String path,
    Map<String, Object> query,
    T Function(Map<String, dynamic>) decode,
  ) async {
    final response = await _dio.get<Map<String, dynamic>>(
      path,
      queryParameters: query,
      options: await _scope.options(),
    );
    _scope.verify();
    final raw = response.data?['data'];
    if (raw is! List) throw StateError('Invalid management list');
    final meta = response.data?['meta'];
    return AdministrationPage(
      raw.whereType<Map<String, dynamic>>().map(decode).toList(growable: false),
      meta is Map && meta['current_page'] is int
          ? meta['current_page'] as int
          : 1,
      meta is Map && meta['last_page'] is int ? meta['last_page'] as int : 1,
    );
  }
}

class ManagerAuditEvent {
  const ManagerAuditEvent.fromJson(this._json);

  final Map<String, dynamic> _json;

  Object? get id => _json['id'];
  String get action => _json['action']?.toString() ?? '';
  String? get actor => _text(_json['actor']);
  String? get target => _text(_json['target_name']);
  String? get day => _text(_json['day_in_yemen'])?.split(' ').first;
  DateTime? get createdAt =>
      DateTime.tryParse(_json['created_at']?.toString() ?? '');
  Object? get before => _json['before'];
  Object? get after => _json['after'];
}

class ManagerRestriction {
  const ManagerRestriction.fromJson(this._json);

  final Map<String, dynamic> _json;

  int get id => _json['id'] as int;
  int get userId => _json['user_id'] as int;
  String get userName => _text(_json['user_name']) ?? 'حساب';
  String get kind => _text(_json['kind']) ?? '';
  String get scope => _text(_json['scope']) ?? '';
  String? get actor => _text(_json['actor_name']);
  String? get reason => _text(_json['reason']);
  String? get receivableReference => _text(_json['receivable_reference']);
  String? get receivableStatus => _text(_json['receivable_status']);
  bool get receivableAwaitingReview =>
      _json['receivable_awaiting_review'] == true;
  bool get receivablePartiallyPaid =>
      (num.tryParse(_text(_json['receivable_amount_paid']) ?? '') ?? 0) > 0 &&
      (num.tryParse(remainingAmount ?? '') ?? 0) > 0;
  int? get receivableId => _json['receivable_id'] as int?;
  String? get remainingAmount => _text(_json['receivable_remaining_amount']);
  String? get currency => _text(_json['receivable_currency']);
  DateTime? get createdAt =>
      DateTime.tryParse(_json['created_at']?.toString() ?? '');
  DateTime? get expiresAt =>
      DateTime.tryParse(_json['expires_at']?.toString() ?? '');
  DateTime? get liftedAt =>
      DateTime.tryParse(_json['lifted_at']?.toString() ?? '');
  String? get liftedBy => _text(_json['lifted_by_name']);
  String? get liftReason => _text(_json['lift_reason']);
  bool get active => _json['active'] == true;
  bool get automaticallyLifted =>
      _json['automatically_lifted'] == true ||
      liftReason == 'اعتُمد سداد كامل المستحق المرتبط بالإجراء.';
}

class ManagerRestrictionReceivable {
  const ManagerRestrictionReceivable.fromJson(this._json);

  final Map<String, dynamic> _json;

  int get id => _json['id'] as int;
  String? get reference => _text(_json['reference']);
  Object get remainingAmount => _json['remaining_amount'] ?? 0;
  String get currency => _text(_json['currency']) ?? '';
}

String? _text(Object? value) {
  final text = value?.toString().trim();
  return text == null || text.isEmpty ? null : text;
}
