import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/network/api_client.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/auth_controller.dart';
import '../domain/content_moderation_models.dart';

final contentModerationSubmissionRepositoryProvider = Provider((ref) {
  ref.watch(authControllerProvider);
  return ContentModerationSubmissionRepository(
      ref.watch(dioProvider), ref.watch(accountRequestScopeProvider));
});

class ContentModerationSubmissionStatus {
  const ContentModerationSubmissionStatus(
      {required this.id,
      required this.surface,
      required this.status,
      required this.canRetry,
      required this.message});
  final int id;
  final String surface, status, message;
  final bool canRetry;
}

/// The author's status endpoint returns metadata only. It never shares a
/// reviewer's permission, held text, or a private-message identifier.
class ContentModerationSubmissionRepository {
  ContentModerationSubmissionRepository(this._dio, this._scope)
      : _epoch = Stage6SecureSessionStore.instance.sessionEpoch;
  final Dio _dio;
  final AccountRequestScope _scope;
  final int _epoch;
  bool get isCurrent =>
      _scope.isCurrent &&
      _epoch == Stage6SecureSessionStore.instance.sessionEpoch;
  void _verify() {
    if (!isCurrent) throw StateError('ACCOUNT_CHANGED');
  }

  Future<ContentModerationSubmissionStatus> read(int id) async {
    if (id < 1) throw ArgumentError('Invalid moderation receipt.');
    _verify();
    final options = await _scope.options();
    _verify();
    final response = await _dio.get<Map<String, dynamic>>(
        '/content-moderation/submissions/$id',
        options: options);
    _verify();
    final data = moderationMap(response.data?['data']);
    final surface = data['surface'], status = data['status'];
    if (data['id'] != id ||
        !moderationPublicFields.containsKey(surface) ||
        !const {'pending', 'approved', 'rejected', 'applied', 'blocked'}
            .contains(status)) {
      throw const FormatException('Invalid moderation receipt.');
    }
    final message = data['message'];
    return ContentModerationSubmissionStatus(
        id: id,
        surface: surface as String,
        status: status as String,
        canRetry: data['can_retry'] == true && status == 'approved',
        message: message is String &&
                message.length <= 500 &&
                RegExp(r'[\u0600-\u06ff]').hasMatch(message)
            ? message
            : (moderationStatusLabels[status] ?? 'راجع حالة النص.'));
  }
}
