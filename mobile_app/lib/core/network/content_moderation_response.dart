import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../local/stage6_secure_session_store.dart';
import 'ugc_policy.dart';

/// Only a safe receipt is retained; neither request text nor masked field values
/// enter this provider, diagnostics, or a second client-side moderation engine.
class ContentModerationNotice {
  const ContentModerationNotice({required this.sessionEpoch});
  final int sessionEpoch;
  String get message => 'قُبل النص مع إخفاء بعض العبارات وفق سياسة المحتوى.';
}

final contentModerationNoticeProvider =
    StateProvider<ContentModerationNotice?>((ref) => null);

class ContentModerationReviewNotice {
  const ContentModerationReviewNotice(
      {required this.eventId, required this.sessionEpoch});
  final int eventId, sessionEpoch;
}

final contentModerationReviewNoticeProvider =
    StateProvider<ContentModerationReviewNotice?>((ref) => null);

String? contentModerationFailureMessage(Object error) {
  if (error is! DioException) return null;
  final data = error.response?.data;
  if (data is! Map) return null;
  final fallback = switch (data['code']) {
    'ugc_policy_acceptance_required' => ugcPolicyRequiredMessage,
    'ugc_policy_unavailable' =>
      'تعذّر تحميل الإصدار الساري من شروط النشر. حاول لاحقًا.',
    'content_moderation_review_required' =>
      'أُرسل النص للمراجعة. لم يُحفظ المحتوى أو يُنشر؛ أعد المحاولة بعد الموافقة.',
    'content_moderation_private_review_required' =>
      'لم تُرسل الرسالة. عدّل النص أو استخدم البلاغ الصريح القائم عند الحاجة.',
    'content_moderation_blocked' =>
      'تعذر قبول النص وفق سياسة المحتوى. راجع العبارات المحددة وحاول مجددًا.',
    _ => null,
  };
  if (fallback == null) return null;
  final message = data['message'];
  // These three server-controlled messages never contain the submitted text.
  return message is String &&
          message.length <= 500 &&
          RegExp(r'[\u0600-\u06ff]').hasMatch(message)
      ? message
      : fallback;
}

class ContentModerationReviewException extends DioException {
  ContentModerationReviewException(Response<dynamic> response)
      : super(
            requestOptions: response.requestOptions,
            response: response,
            type: DioExceptionType.badResponse,
            message: 'CONTENT_MODERATION_REVIEW_PENDING');
}

class ContentModerationInterceptor extends Interceptor {
  ContentModerationInterceptor({required this.onMasked, this.onReview});
  final void Function(ContentModerationNotice notice) onMasked;
  final void Function(ContentModerationReviewNotice notice)? onReview;
  static const _epochKey = '_moderation_session_epoch';
  @override
  void onRequest(RequestOptions options, RequestInterceptorHandler handler) {
    options.extra[_epochKey] = Stage6SecureSessionStore.instance.sessionEpoch;
    handler.next(options);
  }

  @override
  void onResponse(
      Response<dynamic> response, ResponseInterceptorHandler handler) {
    final data = response.data;
    if (data is Map &&
        response.statusCode == 202 &&
        data['code'] == 'content_moderation_review_required') {
      final receipt = data['moderation'];
      final event = receipt is Map ? receipt['event_id'] : null;
      final epoch = response.requestOptions.extra[_epochKey];
      if (event is int &&
          event > 0 &&
          epoch is int &&
          epoch == Stage6SecureSessionStore.instance.sessionEpoch) {
        onReview?.call(
            ContentModerationReviewNotice(eventId: event, sessionEpoch: epoch));
      }
      // The API held this public write before domain mutation. Legacy parsers
      // must not treat a 2xx transport response as a successful save or send.
      handler.reject(ContentModerationReviewException(response));
      return;
    }
    final receipt = data is Map ? data['moderation'] : null;
    final epoch = response.requestOptions.extra[_epochKey];
    if (receipt is Map &&
        receipt['action'] == 'hide' &&
        const {'POST', 'PUT', 'PATCH'}
            .contains(response.requestOptions.method) &&
        (response.statusCode ?? 0) >= 200 &&
        (response.statusCode ?? 500) < 300 &&
        epoch is int &&
        epoch == Stage6SecureSessionStore.instance.sessionEpoch) {
      onMasked(ContentModerationNotice(sessionEpoch: epoch));
    }
    handler.next(response);
  }
}
