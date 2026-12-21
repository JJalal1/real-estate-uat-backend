import 'dart:developer' as developer;

import 'package:flutter/foundation.dart'
    show defaultTargetPlatform, kIsWeb, TargetPlatform;
import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../platform/uat_network_trace.dart';
import '../firebase/firebase_signals.dart';
import '../offline/offline_http.dart';
import '../offline/offline_store.dart';
import '../offline/offline_connection.dart';
import 'content_moderation_response.dart';
import 'ugc_policy.dart';
import 'ai_feature_quota.dart';
import 'ai_privacy.dart';
import 'private_acceptance.dart';

class ApiEnvironmentConfig {
  const ApiEnvironmentConfig._();

  static const environment = String.fromEnvironment(
    'APP_ENVIRONMENT',
    defaultValue: 'local',
  );

  static const configuredBaseUrl = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'http://127.0.0.1:8000/api',
  );
  static const configuredShareBaseUrl = String.fromEnvironment(
    'APP_SHARE_BASE_URL',
  );
  static const _productionOrigin = 'https://aqariye.com';
  static const androidPublicOrigin =
      'https://aqari-android-api-focs2w5m6q-ww.a.run.app';
  static const _androidPublicEntry =
      bool.fromEnvironment('AQARI_ANDROID_PUBLIC_API');
  static bool get isAndroidPublicEntry => _androidPublicEntry && !kIsWeb &&
      defaultTargetPlatform == TargetPlatform.android;

  static bool get isUat => environment.trim().toLowerCase() == 'uat';
  static bool get isProduction =>
      environment.trim().toLowerCase() == 'production';

  static String resolveBaseUrl({
    String? environmentOverride,
    String? baseUrlOverride,
  }) {
    final env = (environmentOverride ?? environment).trim().toLowerCase();
    final raw = (baseUrlOverride ?? configuredBaseUrl).trim();
    final uri = Uri.tryParse(raw);

    if (uri == null || !{'https', 'http'}.contains(uri.scheme) || uri.host.isEmpty ||
        uri.userInfo.isNotEmpty || uri.hasQuery || uri.hasFragment ||
        !{'/api', '/api/'}.contains(uri.path)) {
      throw StateError('API_BASE_URL is not a valid absolute URL.');
    }

    if (env == 'production') {
      final origin = isAndroidPublicEntry
          ? androidPublicOrigin
          : _productionOrigin;
      if (uri.origin != origin) {
        throw StateError('Production API origin does not match the reviewed application profile.');
      }
      return '$origin/api';
    }

    if (env != 'local') {
      final host = uri.host.toLowerCase().replaceFirst(RegExp(r'\.$'), '');
      final isLoopback = host == '127.0.0.1' ||
          host == 'localhost' ||
          host == '10.0.2.2' ||
          host == '::1';
      if (uri.scheme.toLowerCase() != 'https' || isLoopback) {
        throw StateError(
          'API_BASE_URL must be a non-loopback HTTPS URL for a remote build.',
        );
      }
    }

    return raw.endsWith('/') ? raw.substring(0, raw.length - 1) : raw;
  }

  static Uri resolveProductionShareOrigin([String? shareBaseUrlOverride]) {
    final origin = Uri.parse(_productionOrigin);
    final raw = (shareBaseUrlOverride ?? configuredShareBaseUrl).trim();
    if (raw.isEmpty) return origin;

    final uri = Uri.tryParse(raw);
    if (uri == null ||
        uri.scheme != 'https' ||
        uri.host.isEmpty ||
        uri.origin != _productionOrigin ||
        uri.userInfo.isNotEmpty ||
        uri.hasQuery ||
        uri.hasFragment ||
        !{'', '/'}.contains(uri.path)) {
      throw StateError('APP_SHARE_BASE_URL must be https://aqariye.com.');
    }
    return origin;
  }

  static Duration connectTimeoutFor([String? environmentOverride]) {
    final env = (environmentOverride ?? environment).trim().toLowerCase();
    // Free-tier UAT hosts may cold-start after inactivity.
    return env == 'uat'
        ? const Duration(seconds: 75)
        : const Duration(seconds: 15);
  }

  static Duration receiveTimeoutFor([String? environmentOverride]) {
    final env = (environmentOverride ?? environment).trim().toLowerCase();
    return env == 'uat'
        ? const Duration(seconds: 45)
        : const Duration(seconds: 15);
  }
}

final dioProvider = Provider<Dio>((ref) {
  final dio = Dio(
    BaseOptions(
      baseUrl: ApiEnvironmentConfig.resolveBaseUrl(),
      connectTimeout: ApiEnvironmentConfig.connectTimeoutFor(),
      receiveTimeout: ApiEnvironmentConfig.receiveTimeoutFor(),
      headers: {'Accept': 'application/json'},
    ),
  );
  ref.watch(privateAcceptanceProvider)?.install(dio);
  dio.interceptors.add(AiOperationInterceptor(Uri.parse(dio.options.baseUrl).origin));
  dio.interceptors.add(OfflineHttpInterceptor(ref.watch(offlineStoreProvider), ref.read(offlineConnectionProvider.notifier)));
  dio.interceptors.add(UgcPolicyInterceptor(dio, (prompt) {
    ref.read(ugcPolicyPromptProvider.notifier).state = prompt;
  }));
  dio.interceptors.add(AiPrivacyInterceptor(
    Uri.parse(dio.options.baseUrl).origin,
    (prompt) => ref.read(aiConsentNeededProvider.notifier).state = prompt,
    (reference, epoch) => ref.read(aiAnswerReceiptProvider.notifier).state =
        (reference: reference, epoch: epoch),
  ));
  dio.interceptors.add(ContentModerationInterceptor(onMasked: (notice) {
    ref.read(contentModerationNoticeProvider.notifier).state = notice;
  }, onReview: (notice) {
    ref.read(contentModerationReviewNoticeProvider.notifier).state = notice;
  }, onRestricted: (notice) {
    ref.read(accountRestrictionNoticeProvider.notifier).state = notice;
  }));
  if (FirebaseSignals.telemetry || FirebaseSignals.appCheck) {
    dio.interceptors.add(FirebaseSignalsInterceptor(Uri.parse(dio.options.baseUrl)));
  }
  dio.interceptors.add(_RequestTimingInterceptor());
  if (UatNetworkTrace.enabled) {
    dio.interceptors.add(PublicNetworkTraceInterceptor(Uri.parse(dio.options.baseUrl)));
  }
  ref.onDispose(() => dio.close(force: true));
  return dio;
});

class _RequestTimingInterceptor extends Interceptor {
  static const _startedAtKey = '_request_started_at_us';
  static const _slowRequestMs = 1500;

  @override
  void onRequest(RequestOptions options, RequestInterceptorHandler handler) {
    options.extra[_startedAtKey] = DateTime.now().microsecondsSinceEpoch;
    handler.next(options);
  }

  @override
  void onResponse(Response response, ResponseInterceptorHandler handler) {
    _report(
      response.requestOptions,
      statusCode: response.statusCode,
      requestId: response.headers.value('x-request-id'),
    );
    handler.next(response);
  }

  @override
  void onError(DioException err, ErrorInterceptorHandler handler) {
    _report(
      err.requestOptions,
      statusCode: err.response?.statusCode,
      requestId: err.response?.headers.value('x-request-id'),
      failed: true,
    );
    handler.next(err);
  }

  void _report(
    RequestOptions options, {
    int? statusCode,
    String? requestId,
    bool failed = false,
  }) {
    if (!ApiEnvironmentConfig.isUat) return;
    final startedAt = options.extra[_startedAtKey];
    if (startedAt is! int) return;
    final durationMs =
        ((DateTime.now().microsecondsSinceEpoch - startedAt) / 1000).round();
    if (!failed && durationMs < _slowRequestMs && (statusCode ?? 0) < 500) {
      return;
    }
    developer.log(
      'api_request method=${options.method} path=${options.path} '
      'status=${statusCode ?? 0} duration_ms=$durationMs '
      'request_id=${requestId ?? '-'}',
      name: 'real_estate.network',
      level: failed || (statusCode ?? 0) >= 500 ? 1000 : 900,
    );
  }
}
