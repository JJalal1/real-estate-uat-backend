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

String? moderationScopeLabel(Object? scope) => switch (scope) {
      'comments' => 'التعليقات والتقييمات',
      'messaging' => 'إرسال الرسائل',
      'publication' => 'نشر الإعلانات',
      'account' => 'الحساب وإعلاناته',
      'listing' => 'الإعلان المعني',
      'image' => 'الصورة المعنية',
      'video' => 'الفيديو المعني',
      'comment' => 'التعليق المعني',
      'rating' => 'التقييم المعني',
      'warning' => 'تنبيه بشأن المحتوى',
      _ => null,
    };

class AccountRestrictionNotice {
  const AccountRestrictionNotice({
    required this.noticeId,
    required this.scope,
    required this.sessionEpoch,
  });

  final int noticeId;
  final String scope;
  final int sessionEpoch;

  String get message => scope == 'account'
      ? 'يوجد قرار تقييد على حسابك. اطّلع على تفاصيله.'
      : 'هذا الإجراء غير متاح بسبب قيد على ${moderationScopeLabel(scope)}.';

  static AccountRestrictionNotice? fromFailure(Object error, int epoch) {
    if (error is! DioException || error.response?.statusCode != 403) return null;
    final data = error.response?.data;
    if (data is! Map || data['code'] != 'ACCOUNT_MODERATED') return null;
    final scope = data['scope'];
    final id = data['notice_id'];
    if (scope is! String ||
        moderationScopeLabel(scope) == null ||
        id is! int ||
        id < 1 ||
        id > 999999999999) {
      return null;
    }
    return AccountRestrictionNotice(
        noticeId: id, scope: scope, sessionEpoch: epoch);
  }
}

final accountRestrictionNoticeProvider =
    StateProvider<AccountRestrictionNotice?>((ref) => null);

String? contentModerationFailureMessage(Object error) {
  if (error is! DioException) return null;
  final restriction = AccountRestrictionNotice.fromFailure(error, 0);
  if (restriction != null) return restriction.message;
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
  ContentModerationInterceptor(
      {required this.onMasked, this.onReview, this.onRestricted});
  final void Function(ContentModerationNotice notice) onMasked;
  final void Function(ContentModerationReviewNotice notice)? onReview;
  final void Function(AccountRestrictionNotice notice)? onRestricted;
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

  @override
  void onError(DioException err, ErrorInterceptorHandler handler) {
    final request = err.requestOptions;
    final epoch = request.extra[_epochKey];
    final base = Uri.tryParse(request.baseUrl);
    final uri = request.uri;
    const webSchemes = {'http', 'https'};
    if (onRestricted != null &&
        epoch is int &&
        epoch == Stage6SecureSessionStore.instance.sessionEpoch &&
        base != null &&
        base.hasAuthority &&
        webSchemes.contains(base.scheme) &&
        uri.hasAuthority &&
        webSchemes.contains(uri.scheme) &&
        uri.origin == base.origin &&
        request.headers.keys
            .any((name) => name.toLowerCase() == 'authorization')) {
      final receipt = AccountRestrictionNotice.fromFailure(err, epoch);
      if (receipt != null) onRestricted?.call(receipt);
    }
    handler.next(err);
  }
}
