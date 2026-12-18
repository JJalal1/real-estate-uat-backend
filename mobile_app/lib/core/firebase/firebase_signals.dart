import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

enum FirebaseSignal {
  startup('aqer_startup'),
  inbox('aqer_notification_inbox'),
  opened('aqer_notification_opened'),
  availability('aqer_availability_update'),
  frameworkFailure('aqer_framework_failure'),
  platformFailure('aqer_platform_failure'),
  acceptanceSmoke('aqer_uat_smoke');

  const FirebaseSignal(this.label);
  final String label;
}

/// Only fixed names and durations cross this channel. Exception objects,
/// network URLs, account identifiers and request/response bodies stay out.
class FirebaseSignals {
  static const telemetry = bool.fromEnvironment('AQER_FIREBASE_TELEMETRY');
  static const appCheck = bool.fromEnvironment('AQER_FIREBASE_APP_CHECK');
  static const _privateUat =
      bool.fromEnvironment('AQARI_PRIVATE_IAP') &&
      String.fromEnvironment('APP_ENVIRONMENT') == 'uat';
  static const debugAppCheck =
      _privateUat &&
      appCheck &&
      bool.fromEnvironment('AQER_FIREBASE_APP_CHECK_DEBUG');
  static const acceptanceSmoke =
      _privateUat &&
      telemetry &&
      bool.fromEnvironment('AQER_FIREBASE_ACCEPTANCE_SMOKE');
  static const _bridge = MethodChannel('real_estate/firebase_signals');
  static final _reported = <FirebaseSignal>{};
  static Future<String?>? _proofInFlight;

  static void installErrorHandlers() {
    if (!telemetry || kIsWeb) return;
    final previous = FlutterError.onError;
    FlutterError.onError = (details) {
      _error(FirebaseSignal.frameworkFailure);
      previous?.call(details);
    };
    final previousPlatform = PlatformDispatcher.instance.onError;
    PlatformDispatcher.instance.onError = (error, stack) {
      _error(FirebaseSignal.platformFailure);
      return previousPlatform?.call(error, stack) ?? false;
    };
  }

  static void event(FirebaseSignal signal) {
    if (telemetry && !kIsWeb) {
      unawaited(_invoke('event', {'signal': signal.label}));
    }
  }

  static void elapsed(FirebaseSignal signal, int milliseconds) {
    if (telemetry && !kIsWeb && milliseconds >= 0) {
      unawaited(
        _invoke('trace', {
          'signal': signal.label,
          'milliseconds': milliseconds.clamp(0, 120000),
        }),
      );
    }
  }

  static void _error(FirebaseSignal signal) {
    if (_reported.add(signal)) {
      unawaited(_invoke('error', {'signal': signal.label}));
    }
  }

  static Future<String?> proof() async {
    if (!appCheck || debugAppCheck || kIsWeb) return null;
    final pending = _proofInFlight ??= _requestProof();
    try {
      return await pending;
    } finally {
      if (identical(_proofInFlight, pending)) _proofInFlight = null;
    }
  }

  static Future<Map<Object?, Object?>?> loadDebugConfiguration() async {
    if (!debugAppCheck || kIsWeb) return null;
    final value = await _invoke('appCheckDebugConfig', const {});
    return value is Map ? value : null;
  }

  static Future<({bool analytics, bool crashlytics, bool performance})?>
  runAcceptanceSmoke() async {
    if (!acceptanceSmoke || kIsWeb) return null;
    final name = FirebaseSignal.acceptanceSmoke.label;
    final result = await Future.wait([
      _invoke('event', {'signal': name}),
      _invoke('error', {'signal': name}),
      _invoke('trace', {'signal': name, 'milliseconds': 1}),
    ]);
    return (
      analytics: result[0] == true,
      crashlytics: result[1] == true,
      performance: result[2] == true,
    );
  }

  static Future<String?> _requestProof() async {
    final token = await _invoke('appCheckToken', const {});
    return token is String &&
            token.length <= 8192 &&
            RegExp(
              r'^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$',
            ).hasMatch(token)
        ? token
        : null;
  }

  static Future<Object?> _invoke(
    String method,
    Map<String, Object> arguments,
  ) async {
    try {
      return await _bridge
          .invokeMethod<Object?>(method, arguments)
          .timeout(const Duration(seconds: 3));
    } catch (_) {
      return null;
    }
  }
}

class FirebaseSignalsInterceptor extends Interceptor {
  FirebaseSignalsInterceptor(this.api);
  final Uri api;
  static const _start = 'aqer_firebase_elapsed';

  static FirebaseSignal? classify(String method, String path) {
    if (method == 'GET' && path == '/notifications') {
      return FirebaseSignal.inbox;
    }
    if (method == 'POST' &&
        RegExp(r'^/notifications/[1-9][0-9]*/open$').hasMatch(path)) {
      return FirebaseSignal.opened;
    }
    if (method == 'POST' && path == '/broker/listings/availability') {
      return FirebaseSignal.availability;
    }
    return null;
  }

  static String? apiPath(Uri api, Uri request) {
    if (!request.hasAuthority ||
        request.scheme != api.scheme ||
        request.origin != api.origin ||
        request.userInfo.isNotEmpty ||
        request.hasFragment ||
        !request.path.startsWith('${api.path}/')) {
      return null;
    }
    return request.path.substring(api.path.length);
  }

  static bool usesAppCheck(String method, String? path) =>
      method == 'POST' &&
      path != null &&
      (path == '/push/devices' ||
          path == '/app-check/verify' ||
          classify(method, path) != null);

  @override
  void onRequest(
    RequestOptions options,
    RequestInterceptorHandler handler,
  ) async {
    final path = apiPath(api, options.uri);
    if (path != null &&
        classify(options.method, path) != null &&
        FirebaseSignals.telemetry) {
      options.extra[_start] = Stopwatch()..start();
    }
    if (api.scheme == 'https' && usesAppCheck(options.method, path)) {
      final token = await FirebaseSignals.proof();
      if (token != null) {
        options.followRedirects = false;
        options.headers['X-Firebase-AppCheck'] = token;
      }
    }
    handler.next(options);
  }

  @override
  void onResponse(
    Response<dynamic> response,
    ResponseInterceptorHandler handler,
  ) {
    _finish(response.requestOptions);
    handler.next(response);
  }

  @override
  void onError(DioException err, ErrorInterceptorHandler handler) {
    _finish(err.requestOptions);
    handler.next(err);
  }

  void _finish(RequestOptions options) {
    final path = apiPath(api, options.uri);
    final timer = options.extra.remove(_start);
    if (path == null || timer is! Stopwatch) return;
    final signal = classify(options.method, path);
    if (signal != null) {
      FirebaseSignals.elapsed(signal, timer.elapsedMilliseconds);
    }
  }
}
