import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:dio/io.dart';
import 'package:flutter/foundation.dart' show ChangeNotifier;
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../firebase/firebase_debug_app_check.dart';
import '../firebase/firebase_signals.dart';
import 'private_google_identity.dart';

const privateAcceptanceEnabled = bool.fromEnvironment('AQARI_PRIVATE_IAP');
const privateGoogleEnabled = bool.fromEnvironment('AQARI_PRIVATE_IAP_GOOGLE');

final privateAcceptanceProvider = Provider<PrivateAcceptanceTransport?>((ref) {
  if (!privateAcceptanceEnabled) return null;
  const environment = String.fromEnvironment('APP_ENVIRONMENT');
  const endpoint = String.fromEnvironment('API_BASE_URL');
  const origin = String.fromEnvironment('AQARI_PRIVATE_IAP_ORIGIN');
  const audience = String.fromEnvironment('AQARI_PRIVATE_IAP_AUDIENCE');
  final api = Uri.tryParse(endpoint);
  if (environment != 'uat' ||
      api == null ||
      api.scheme != 'https' ||
      !api.hasAuthority ||
      api.origin != origin ||
      api.userInfo.isNotEmpty ||
      !const {'/api', '/api/'}.contains(api.path) ||
      api.hasQuery ||
      api.hasFragment ||
      audience.isEmpty ||
      (privateGoogleEnabled &&
          (!(Platform.isAndroid || Platform.isIOS) ||
              !RegExp(
                r'^[A-Za-z0-9_-]+\.apps\.googleusercontent\.com$',
              ).hasMatch(audience)))) {
    throw StateError('Invalid Aqari private acceptance configuration');
  }
  final transport = PrivateAcceptanceTransport(
    origin: origin,
    audience: audience,
    google: privateGoogleEnabled ? GoogleSignInIdentity(audience) : null,
    debugAppCheck: FirebaseSignals.debugAppCheck
        ? FirebaseDebugAppCheck(
            loadConfiguration: FirebaseSignals.loadDebugConfiguration,
          )
        : null,
  );
  ref.onDispose(transport.dispose);
  return transport;
});

/// The gateway verifies the signature. The app only checks scope and lifetime
/// before it attempts to use the operator-supplied, in-memory credential.
class PrivateAcceptanceTransport extends ChangeNotifier {
  PrivateAcceptanceTransport({
    required this.origin,
    required this.audience,
    PrivateGoogleIdentity? google,
    this.debugAppCheck,
    DateTime Function()? now,
  }) : _google = google,
       _now = now ?? DateTime.now;

  static const noSnapshot = 'aqari_private_iap_request';
  static const _proxyAuthorization = 'Proxy-Authorization';
  static const _renewalDeadline = Duration(seconds: 8);
  final String origin;
  final String audience;
  final FirebaseDebugAppCheck? debugAppCheck;
  final PrivateGoogleIdentity? _google;
  final DateTime Function() _now;
  _Lease? _lease;
  int _generation = 0;
  int _revision = 0;
  String? _subject;
  Timer? _timer;
  Timer? _renewal;
  Future<bool>? _googleAuthentication;
  Future<bool>? _googleSignOut;
  bool _renewing = false;
  bool _disposed = false;

  bool get ready => _current(_lease);
  bool get showApp => ready || _renewing;
  bool get usesGoogle => _google != null;
  bool get hasGoogleSession => usesGoogle && _subject != null;
  int get sessionRevision => _revision;

  Future<bool> ensureReady() async {
    if (ready) return true;
    final revision = _revision;
    if (_lease != null && hasGoogleSession) _expire();
    if (_renewing) {
      await _googleAuthentication?.timeout(
        _renewalDeadline,
        onTimeout: () => false,
      );
    }
    return ready && revision == _revision;
  }

  bool allows(Uri uri) =>
      uri.hasAuthority &&
      uri.scheme == 'https' &&
      uri.origin == origin &&
      uri.userInfo.isEmpty &&
      !uri.hasFragment;

  bool _current(_Lease? lease) =>
      lease != null &&
      identical(_lease, lease) &&
      lease.expires.isAfter(_now());

  bool accept(String input) {
    if (usesGoogle) return false;
    final credential = _credential(input);
    return credential != null && _install(credential, extend: false);
  }

  ({String token, String subject, DateTime expires})? _credential(
    String input,
  ) {
    final token = input.trim();
    final pieces = token.split('.');
    if (token.length > 8192 ||
        pieces.length != 3 ||
        pieces.any((part) => !RegExp(r'^[A-Za-z0-9_-]+$').hasMatch(part))) {
      return null;
    }
    try {
      final claims = jsonDecode(
        utf8.decode(base64Url.decode(base64Url.normalize(pieces[1]))),
      );
      if (claims is! Map ||
          claims['aud'] != audience ||
          !const {
            'https://accounts.google.com',
            'accounts.google.com',
          }.contains(claims['iss']) ||
          claims['sub'] is! String ||
          claims['exp'] is! int) {
        return null;
      }
      final subject = claims['sub'] as String;
      final expires = DateTime.fromMillisecondsSinceEpoch(
        (claims['exp'] as int) * 1000,
        isUtc: true,
      );
      final lifetime = expires.difference(_now());
      if (subject.isEmpty ||
          lifetime <= Duration.zero ||
          lifetime > const Duration(minutes: 60)) {
        return null;
      }
      return (token: token, subject: subject, expires: expires);
    } on FormatException {
      return null;
    } on ArgumentError {
      return null;
    }
  }

  bool _install(
    ({String token, String subject, DateTime expires}) credential, {
    required bool extend,
  }) {
    final lifetime = credential.expires.difference(_now());
    if (lifetime <= Duration.zero ||
        (_subject != null && credential.subject != _subject)) {
      return false;
    }
    final lease = _lease;
    final sameLease = extend && _current(lease);
    if (sameLease) {
      if (!credential.expires.isAfter(lease!.expires)) return false;
      lease.token = credential.token;
      lease.expires = credential.expires;
    } else {
      _clear();
      _lease = _Lease(credential.token, credential.expires, ++_generation);
    }
    _subject = credential.subject;
    _timer?.cancel();
    _renewal?.cancel();
    _timer = Timer(lifetime, _expire);
    const ahead = Duration(minutes: 1);
    if (usesGoogle && lifetime > ahead) {
      _renewal = Timer(lifetime - ahead, () => unawaited(_renew()));
    }
    if (!sameLease) notifyListeners();
    return true;
  }

  Future<bool> signInGoogle(Future<bool> Function() prepareNewSession) async {
    final google = _google;
    if (google == null || ready || _disposed) return false;
    final revision = _revision;
    final signingOut = _googleSignOut;
    if (signingOut != null && !await signingOut) {
      if (revision != _revision || !await _signOutGoogle(google)) return false;
    }
    if (revision != _revision || _disposed) return false;
    return _runGoogle(google.signIn, prepareNewSession: prepareNewSession);
  }

  Future<bool> _renew() {
    final google = _google;
    if (google == null || _subject == null || _disposed) {
      return Future.value(false);
    }
    return _runGoogle(google.renew);
  }

  Future<bool> _runGoogle(
    Future<String?> Function() operation, {
    Future<bool> Function()? prepareNewSession,
  }) {
    final pending = _googleAuthentication;
    if (pending != null) return pending;
    final revision = _revision;
    _renewing = prepareNewSession == null;
    bool current() => !_disposed && revision == _revision;
    return _googleAuthentication = Future<bool>(() async {
      try {
        if (!current()) return false;
        final value = await operation();
        final credential = value == null ? null : _credential(value);
        if (!current() || credential == null) return false;
        if (_subject != null && credential.subject != _subject) {
          if (_renewing) suspend();
          return false;
        }
        if (_subject == null &&
            (prepareNewSession == null || !await prepareNewSession())) {
          return false;
        }
        return current() && _install(credential, extend: _renewing);
      } catch (_) {
        return false;
      } finally {
        _googleAuthentication = null;
        if (current() && _renewing) {
          _renewing = false;
          if (!ready) {
            _timer?.cancel();
            notifyListeners();
          }
        }
      }
    });
  }

  void _expire() {
    if (!hasGoogleSession) {
      suspend();
      return;
    }
    _clear();
    unawaited(_renew());
    _timer = Timer(_renewalDeadline, suspend);
    notifyListeners();
  }

  void _clear() {
    _timer?.cancel();
    _renewal?.cancel();
    _lease?.revoke();
    _lease = null;
  }

  void suspend() {
    _revision++;
    _renewing = false;
    _clear();
    if (!_disposed) notifyListeners();
  }

  void accountEnded() {
    _subject = null;
    debugAppCheck?.clear();
    suspend();
    final google = _google;
    if (google != null) unawaited(_signOutGoogle(google));
  }

  Future<bool> _signOutGoogle(PrivateGoogleIdentity google) {
    final pending = _googleAuthentication;
    final signingOut = _googleSignOut;
    return _googleSignOut = () async {
      await pending;
      await signingOut;
      try {
        await google.signOut();
        return true;
      } catch (_) {
        return false;
      }
    }();
  }

  Future<Uint8List> image(Dio dio, Uri uri, CancelToken cancel) async {
    const maximum = 8 * 1024 * 1024;
    if (!allows(uri)) throw StateError('Invalid private image origin');
    final response = await dio
        .get<List<int>>(
          uri.toString(),
          cancelToken: cancel,
          options: Options(responseType: ResponseType.bytes),
          onReceiveProgress: (received, total) {
            if (received > maximum || total > maximum) {
              cancel.cancel('Image size limit');
            }
          },
        )
        .timeout(
          const Duration(seconds: 25),
          onTimeout: () {
            cancel.cancel('Image deadline');
            throw TimeoutException('Image unavailable');
          },
        );
    final bytes = response.data;
    if (cancel.isCancelled ||
        bytes == null ||
        bytes.isEmpty ||
        bytes.length > maximum ||
        response.headers
                .value(Headers.contentTypeHeader)
                ?.startsWith('image/') !=
            true) {
      throw const FormatException('Invalid private image response');
    }
    return bytes is Uint8List ? bytes : Uint8List.fromList(bytes);
  }

  void install(Dio dio, {HttpClientAdapter? delegate}) {
    // Do not let a configured HTTP proxy receive Proxy-Authorization on its
    // CONNECT request. TLS goes directly to the approved gateway.
    final direct =
        delegate ??
        IOHttpClientAdapter(
          createHttpClient: () => HttpClient()..findProxy = (_) => 'DIRECT',
        );
    dio.httpClientAdapter = _AcceptanceAdapter(this, direct);
    dio.interceptors.insert(
      0,
      InterceptorsWrapper(
        onRequest: (options, handler) async {
          options.headers.removeWhere(
            (key, _) => key.toLowerCase() == 'proxy-authorization',
          );
          if (allows(options.uri)) {
            options.extra[noSnapshot] = true;
            final revision = _revision;
            final authorized = ready || await ensureReady();
            options.extra[_leaseKey] = _lease?.generation;
            if (!authorized ||
                !ready ||
                revision != _revision ||
                options.cancelToken?.isCancelled == true) {
              return handler.reject(_unavailable(options));
            }
          }
          handler.next(options);
        },
        onResponse: (response, handler) {
          final options = response.requestOptions;
          if (options.extra[noSnapshot] == true &&
              (!ready || options.extra[_leaseKey] != _lease?.generation)) {
            return handler.reject(_unavailable(options));
          }
          handler.next(response);
        },
        onError: (error, handler) {
          final options = error.requestOptions;
          if (options.extra[noSnapshot] == true &&
              (!ready || options.extra[_leaseKey] != _lease?.generation)) {
            return handler.reject(_unavailable(options));
          }
          handler.next(error);
        },
      ),
    );
  }

  static DioException _unavailable(RequestOptions options) => DioException(
    requestOptions: options,
    type: DioExceptionType.cancel,
    message: 'Private acceptance access is unavailable.',
  );

  static const _leaseKey = 'aqari_private_iap_lease';

  @override
  void dispose() {
    _disposed = true;
    debugAppCheck?.clear();
    _clear();
    super.dispose();
  }
}

class _Lease {
  _Lease(this.token, this.expires, this.generation);
  String? token;
  DateTime expires;
  final int generation;
  final active = <Completer<void>>{};

  void revoke() {
    token = null;
    for (final request in active) {
      if (!request.isCompleted) request.complete();
    }
    active.clear();
  }
}

class _AcceptanceAdapter implements HttpClientAdapter {
  _AcceptanceAdapter(this.transport, this.delegate);

  final PrivateAcceptanceTransport transport;
  final HttpClientAdapter delegate;

  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? requestStream,
    Future<void>? cancelFuture,
  ) async {
    final headers = Map<String, dynamic>.of(options.headers)
      ..removeWhere((key, _) => key.toLowerCase() == 'proxy-authorization');
    if (!transport.allows(options.uri)) {
      headers.removeWhere(
        (key, _) => key.toLowerCase() == 'x-firebase-appcheck',
      );
      if (headers.keys.any(
        (key) => const {'authorization', 'cookie'}.contains(key.toLowerCase()),
      )) {
        throw PrivateAcceptanceTransport._unavailable(options);
      }
      return delegate.fetch(
        options.copyWith()..headers = headers,
        requestStream,
        cancelFuture,
      );
    }
    final lease = transport._lease;
    if (!transport._current(lease) ||
        options.extra[PrivateAcceptanceTransport._leaseKey] !=
            lease?.generation) {
      throw PrivateAcceptanceTransport._unavailable(options);
    }
    final activeLease = lease!;
    final stopped = Completer<void>();
    activeLease.active.add(stopped);
    void finish() => activeLease.active.remove(stopped);
    void stop() {
      if (!stopped.isCompleted) stopped.complete();
    }

    cancelFuture?.then((_) => stop());
    try {
      final debug = transport.debugAppCheck;
      if (debug != null) {
        headers.removeWhere(
          (key, _) => key.toLowerCase() == 'x-firebase-appcheck',
        );
      }
      if (debug != null &&
          FirebaseSignalsInterceptor.usesAppCheck(
            options.method,
            FirebaseSignalsInterceptor.apiPath(
              Uri.parse('${transport.origin}/api'),
              options.uri,
            ),
          )) {
        final proof = await Future.any([
          debug.proof(),
          stopped.future.then((_) => null),
        ]);
        if (proof != null) headers['X-Firebase-AppCheck'] = proof;
      }
      final token = activeLease.token;
      if (!transport._current(activeLease) ||
          token == null ||
          stopped.isCompleted) {
        throw PrivateAcceptanceTransport._unavailable(options);
      }
      headers[PrivateAcceptanceTransport._proxyAuthorization] = 'Bearer $token';
      headers['Cache-Control'] = 'no-store';
      final response = await delegate.fetch(
        options.copyWith(
          headers: headers,
          followRedirects: false,
          maxRedirects: 0,
        ),
        requestStream,
        stopped.future,
      );
      final gateway = response.headers.entries.any(
        (header) =>
            header.key.toLowerCase() == 'x-goog-iap-generated-response' &&
            header.value.any((value) => value.toLowerCase() == 'true'),
      );
      final redirect =
          response.statusCode >= 300 &&
          response.statusCode < 400 &&
          response.statusCode != 304;
      if (!transport._current(activeLease) || gateway || redirect) {
        stop();
        await response.stream.listen(null, onError: (Object _) {}).cancel();
        if (gateway &&
            transport._current(activeLease) &&
            activeLease.token == token) {
          transport.suspend();
        }
        throw PrivateAcceptanceTransport._unavailable(options);
      }
      final stream = response.stream;
      var listened = false;
      Stream<Uint8List> guarded() async* {
        listened = true;
        try {
          await for (final chunk in stream) {
            if (!transport._current(activeLease)) {
              throw PrivateAcceptanceTransport._unavailable(options);
            }
            yield chunk;
          }
          if (!transport._current(activeLease)) {
            throw PrivateAcceptanceTransport._unavailable(options);
          }
        } finally {
          finish();
        }
      }

      return ResponseBody(
        guarded(),
        response.statusCode,
        statusMessage: response.statusMessage,
        headers: {
          ...response.headers,
          'cache-control': ['private, no-store'],
        },
        onClose: () {
          finish();
          stop();
          if (!listened) {
            unawaited(stream.listen(null, onError: (Object _) {}).cancel());
          }
        },
      )..extra.addAll(response.extra);
    } on DioException catch (error) {
      finish();
      // IO errors carry the wire RequestOptions, which must stay inside the adapter.
      throw DioException(
        requestOptions: options,
        type: error.type,
        message: 'Private acceptance request failed.',
      );
    } catch (_) {
      finish();
      throw DioException(
        requestOptions: options,
        message: 'Private acceptance request failed.',
      );
    }
  }

  @override
  void close({bool force = false}) => delegate.close(force: force);
}
