import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_client.dart';
import '../../../core/network/report_receipt.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../account/data/auth_repository.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/auth_controller.dart';
import '../domain/community_models.dart';

final communityRepositoryProvider = Provider<CommunityRepository>((ref) {
  final actor = ref.watch(authControllerProvider).asData?.value?.id;
  var alive = true;
  ref.onDispose(() => alive = false);
  return CommunityRepository(
    ref.watch(dioProvider),
    ref.watch(authRepositoryProvider), requestScope: ref.watch(accountRequestScopeProvider), actorId: actor, currentActor: () => alive ? actor : null,
  );
});

class CommunityRepository {
  CommunityRepository(this._dio, this._auth, {int? actorId, int? Function()? currentActor, AccountRequestScope? requestScope}): _actorId = actorId, _currentActor = currentActor, _requestScope = requestScope;

  final Dio _dio;
  final AuthRepository _auth;
  final AccountRequestScope? _requestScope;
  final int? _actorId;
  final int? Function()? _currentActor;
  final int _epoch = Stage6SecureSessionStore.instance.sessionEpoch;
  void _verify() {
    _requestScope?.verify();
    if (_epoch != Stage6SecureSessionStore.instance.sessionEpoch ||
        (_currentActor != null && (_actorId == null || _currentActor() != _actorId))) {
      throw StateError('ACCOUNT_CHANGED');
    }
  }
  Future<Options> _sessionOptions() async {
    _verify();
    final options = await (_requestScope?.options() ?? _auth.requiredAuthOptions());
    _verify();
    return options;
  }


  Future<List<ListingCommentItem>> comments(int propertyId) async {
    final response = await _dio.get<Map<String, dynamic>>(
      '/properties/$propertyId/comments',
      options: await _auth.optionalAuthOptions(),
    );
    final rows = response.data?['data'] as List<dynamic>? ?? const <dynamic>[];
    return rows
        .whereType<Map<String, dynamic>>()
        .map(ListingCommentItem.fromJson)
        .toList(growable: false);
  }

  Future<ListingCommentItem> addComment(int propertyId, String body) async {
    final response = await _dio.post<Map<String, dynamic>>(
      '/properties/$propertyId/comments',
      data: {'body': body.trim()},
      options: await _sessionOptions(),
    );
    return _comment(response.data);
  }

  Future<ListingCommentItem> updateComment(int commentId, String body) async {
    final response = await _dio.patch<Map<String, dynamic>>(
      '/comments/$commentId',
      data: {'body': body.trim()},
      options: await _sessionOptions(),
    );
    return _comment(response.data);
  }

  Future<void> deleteComment(int commentId) async {
    await _dio.delete<void>(
      '/comments/$commentId',
      options: await _sessionOptions(),
    );
  }

  Future<AdvertiserRatingSummary> ratingSummary(int advertiserId) async {
    final response = await _dio.get<Map<String, dynamic>>(
      '/advertisers/$advertiserId/ratings/summary',
      options: await _auth.optionalAuthOptions(),
    );
    return _ratingSummary(response.data);
  }

  Future<AdvertiserRatingSummary> rateAdvertiser({
    required int advertiserId,
    required int rating,
    required int propertyId,
    String? comment,
  }) async {
    final response = await _dio.put<Map<String, dynamic>>(
      '/advertisers/$advertiserId/rating',
      data: {
        'rating': rating,
        'property_id': propertyId,
        if (comment != null && comment.trim().isNotEmpty)
          'comment': comment.trim(),
      },
      options: await _sessionOptions(),
    );
    _verify();
    return _ratingSummary(response.data);
  }

  Future<void> deleteRating(int advertiserId) async {
    await _dio.delete<void>(
      '/advertisers/$advertiserId/rating',
      options: await _sessionOptions(),
    );
  }

  Future<ReportReceipt> report({
    required String targetType, required int targetId, required String reason, required String details,
    String? attachment, int? propertyId, int? conversationId,
  }) => _sendReport(targetType: targetType, targetId: targetId, reason: reason, details: details,
      attachment: attachment, propertyId: propertyId, conversationId: conversationId);

  Future<ReportReceipt> reportVideo(int propertyId, String id, String reason, String details, String? attachment) =>
      _sendReport(targetType: 'listing_video', targetId: propertyId, videoId: id, reason: reason,
        details: details, attachment: attachment);

  Future<ReportReceipt> _sendReport({
    required String targetType, required int targetId, required String reason, required String details,
    String? attachment, int? propertyId, int? conversationId, String? videoId,
  }) async {
    ReportReceipt receipt;
    try {
      final fields = {
        'target_type': targetType, 'target_id': targetId, 'reason': reason, 'details': details.trim(),
        if (propertyId != null) 'property_id': propertyId,
        if (conversationId != null) 'conversation_id': conversationId,
        if (videoId != null) 'video_id': videoId,
      };
      final data = attachment == null ? fields
          : FormData.fromMap({...fields, 'attachment': await MultipartFile.fromFile(attachment)});
      final response = await _dio.post<Map<String, dynamic>>('/reports', data: data, options: await _sessionOptions());
      receipt = ReportReceipt.fromJson(response.data);
    } on DioException catch (error) {
      final data = error.response?.data;
      if (error.response?.statusCode != 409 || data is! Map<String, dynamic> || data['code'] != 'report_already_received') rethrow;
      receipt = ReportReceipt.fromJson(data, alreadyReceived: true);
    }
    _verify();
    return receipt;
  }

  Future<String?> reportStatus(String reference) async {
    final response = await _dio.get<Map<String, dynamic>>(
      '/reports/${Uri.encodeComponent(reference)}/status', options: await _sessionOptions(),
    );
    _verify();
    final status = (response.data?['data'] as Map?)?['status'];
    return status is String ? status : null;
  }

  ListingCommentItem _comment(Map<String, dynamic>? body) {
    _verify();
    final data = body?['data'];
    if (data is! Map<String, dynamic>) {
      throw StateError('Invalid comment response.');
    }
    return ListingCommentItem.fromJson(data);
  }

  AdvertiserRatingSummary _ratingSummary(Map<String, dynamic>? body) {
    final data = body?['data'];
    if (data is! Map<String, dynamic>) {
      throw StateError('Invalid advertiser rating response.');
    }
    return AdvertiserRatingSummary.fromJson(data);
  }
}
