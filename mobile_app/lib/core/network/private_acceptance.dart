import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:dio/io.dart';
import 'package:flutter/foundation.dart' show ChangeNotifier;
import 'package:flutter_riverpod/flutter_riverpod.dart';

const privateAcceptanceEnabled = bool.fromEnvironment('AQARI_PRIVATE_IAP');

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
      audience.isEmpty) {
    throw StateError('Invalid Aqari private acceptance configuration');
  }
  final transport = PrivateAcceptanceTransport(
    origin: origin,
    audience: audience,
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
    DateTime Function()? now,
  }) : _now = now ?? DateTime.now;

  static const noSnapshot = 'aqari_private_iap_request';
  static const _proxyAuthorization = 'Proxy-Authorization';
  final String origin;
  final String audience;
  final DateTime Function() _now;
  _Lease? _lease;
  int _generation = 0;
  String? _subject;
  Timer? _timer;

  bool get ready => _current(_lease);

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
    final token = input.trim();
    final pieces = token.split('.');
    if (token.length > 8192 ||
        pieces.length != 3 ||
        pieces.any((part) => !RegExp(r'^[A-Za-z0-9_-]+$').hasMatch(part))) {
      return false;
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
        return false;
      }
      final subject = claims['sub'] as String;
      final expires = DateTime.fromMillisecondsSinceEpoch(
        (claims['exp'] as int) * 1000,
        isUtc: true,
      );
      final lifetime = expires.difference(_now());
      if (subject.isEmpty ||
          (_subject != null && subject != _subject) ||
          lifetime <= Duration.zero ||
          lifetime > const Duration(minutes: 60)) {
        return false;
      }
      _clear();
      _subject = subject;
      _lease = _Lease(token, expires, ++_generation);
      _timer = Timer(lifetime, suspend);
      notifyListeners();
      return true;
    } on FormatException {
      return false;
    } on ArgumentError {
      return false;
    }
  }

  void _clear() {
    _timer?.cancel();
    _lease?.revoke();
    _lease = null;
  }

  void suspend() {
    if (_lease == null) return;
    _clear();
    notifyListeners();
  }

  void accountEnded() {
    _subject = null;
    suspend();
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
        onRequest: (options, handler) {
          options.headers.removeWhere(
            (key, _) => key.toLowerCase() == 'proxy-authorization',
          );
          if (allows(options.uri)) {
            options.extra[noSnapshot] = true;
            options.extra[_leaseKey] = _lease?.generation;
            if (!ready) return handler.reject(_unavailable(options));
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
    _clear();
    super.dispose();
  }
}

class _Lease {
  _Lease(this.token, this.expires, this.generation);
  String? token;
  final DateTime expires;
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
    final token = lease?.token;
    if (token == null ||
        !transport._current(lease) ||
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
    headers[PrivateAcceptanceTransport._proxyAuthorization] = 'Bearer $token';
    headers['Cache-Control'] = 'no-store';
    try {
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
        if (gateway && transport._current(activeLease)) transport.suspend();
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
