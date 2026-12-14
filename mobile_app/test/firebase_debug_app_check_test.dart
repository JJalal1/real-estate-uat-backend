import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/firebase/firebase_debug_app_check.dart';
import 'package:real_estate_mobile/core/network/private_acceptance.dart';

const _secret = '00000000-0000-4000-8000-000000000001';
const _proof = 'test.proof.synthetic';
const _config = {
  'projectId': 'isolated-fake',
  'appId': '1:123456:android:abcd',
  'apiKey': 'synthetic-key-fixture',
  'androidPackage': 'dev.test.fixture',
  'androidCert': 'SYNTHETIC',
};

class _Headers implements HttpHeaders {
  final values = <String, String>{};

  @override
  ContentType? contentType;

  @override
  void set(String name, Object value, {bool preserveHeaderCase = false}) =>
      values[name] = value.toString();

  @override
  dynamic noSuchMethod(Invocation invocation) => super.noSuchMethod(invocation);
}

class _Response extends Stream<List<int>> implements HttpClientResponse {
  _Response(this.statusCode);

  @override
  final int statusCode;

  @override
  StreamSubscription<List<int>> listen(
    void Function(List<int>)? onData, {
    Function? onError,
    void Function()? onDone,
    bool? cancelOnError,
  }) => Stream.value(utf8.encode(jsonEncode({'token': _proof, 'ttl': '60s'})))
      .listen(
        onData,
        onError: onError,
        onDone: onDone,
        cancelOnError: cancelOnError,
      );

  @override
  dynamic noSuchMethod(Invocation invocation) => super.noSuchMethod(invocation);
}

class _ExchangeRequest implements HttpClientRequest {
  _ExchangeRequest(this.result);

  final Future<HttpClientResponse> result;
  Object? body;

  @override
  final _Headers headers = _Headers();

  @override
  bool followRedirects = true;

  @override
  void write(Object? object) => body = object;

  @override
  Future<HttpClientResponse> close() => result;

  @override
  dynamic noSuchMethod(Invocation invocation) => super.noSuchMethod(invocation);
}

class _Exchange implements HttpClient {
  _Exchange(Future<HttpClientResponse> response)
    : request = _ExchangeRequest(response);

  final _ExchangeRequest request;
  final urls = <Uri>[];
  String Function(Uri)? proxy;
  bool closed = false;

  @override
  Duration? connectionTimeout;

  @override
  set findProxy(String Function(Uri)? value) => proxy = value;

  @override
  Future<HttpClientRequest> postUrl(Uri url) async {
    urls.add(url);
    return request;
  }

  @override
  void close({bool force = false}) => closed = true;

  @override
  dynamic noSuchMethod(Invocation invocation) => super.noSuchMethod(invocation);
}

class _Wire implements HttpClientAdapter {
  final requests = <RequestOptions>[];

  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? requestStream,
    Future<void>? cancelFuture,
  ) async {
    requests.add(options);
    return ResponseBody.fromString('{}', 200);
  }

  @override
  void close({bool force = false}) {}
}

void main() {
  test(
    'debug exchange is direct, confined, single-flight and renewed in memory',
    () async {
      var now = DateTime.utc(2026, 12, 14);
      final exchanges = <_Exchange>[];
      final provider = FirebaseDebugAppCheck(
        loadConfiguration: () async => _config,
        createClient: () {
          final exchange = _Exchange(Future.value(_Response(HttpStatus.ok)));
          exchanges.add(exchange);
          return exchange;
        },
        now: () => now,
      );
      expect(provider.configure('invalid'), isFalse);
      expect(await provider.proof(), isNull);
      expect(provider.configure(_secret), isTrue);
      expect(await Future.wait([provider.proof(), provider.proof()]), [
        _proof,
        _proof,
      ]);
      final exchange = exchanges.single;
      final url = exchange.urls.single;
      expect(url.scheme, 'https');
      expect(url.host, 'firebaseappcheck.googleapis.com');
      expect(
        url.path,
        '/v1/projects/isolated-fake/apps/1:123456:android:abcd:exchangeDebugToken',
      );
      expect(exchange.proxy!(url), 'DIRECT');
      expect(exchange.request.followRedirects, isFalse);
      expect(exchange.request.headers.values.keys.toSet(), {
        'X-Android-Package',
        'X-Android-Cert',
      });
      expect(jsonDecode(exchange.request.body! as String), {
        'debugToken': _secret,
      });
      expect(exchange.closed, isTrue);
      expect(await provider.proof(), _proof);
      expect(exchanges, hasLength(1));
      now = now.add(const Duration(seconds: 31));
      expect(await provider.proof(), _proof);
      expect(exchanges, hasLength(2));
      provider.clear();
      expect(await provider.proof(), isNull);
    },
  );

  test(
    'redirects, unapproved configuration and post-logout responses yield no proof',
    () async {
      final response = Completer<HttpClientResponse>();
      final started = Completer<void>();
      final exchange = _Exchange(response.future);
      final provider = FirebaseDebugAppCheck(
        loadConfiguration: () async => _config,
        createClient: () {
          started.complete();
          return exchange;
        },
      );
      expect(provider.configure(_secret), isTrue);
      final pending = provider.proof();
      await started.future;
      provider.clear();
      response.complete(_Response(HttpStatus.ok));
      expect(await pending, isNull);
      expect(exchange.closed, isTrue);
      final redirect = _Exchange(
        Future.value(_Response(HttpStatus.temporaryRedirect)),
      );
      final redirected = FirebaseDebugAppCheck(
        loadConfiguration: () async => _config,
        createClient: () => redirect,
      );
      expect(redirected.configure(_secret), isTrue);
      expect(await redirected.proof(), isNull);
      expect(redirect.urls, hasLength(1));
      expect(redirect.request.followRedirects, isFalse);
      final invalid = FirebaseDebugAppCheck(
        loadConfiguration: () async => {
          ..._config,
          'projectId': 'project/../foreign',
        },
        createClient: () => throw StateError('Must remain local'),
      );
      expect(invalid.configure(_secret), isTrue);
      expect(await invalid.proof(), isNull);
    },
  );

  test(
    'only the proof reaches the private verify route and stays out of request receipts',
    () async {
      final proof = FirebaseDebugAppCheck(
        loadConfiguration: () async => _config,
        createClient: () => _Exchange(Future.value(_Response(HttpStatus.ok))),
      );
      expect(proof.configure(_secret), isTrue);
      final transport = PrivateAcceptanceTransport(
        origin: 'https://private.fixture',
        audience: 'test-audience',
        debugAppCheck: proof,
      );
      final payload = base64Url
          .encode(
            utf8.encode(
              jsonEncode({
                'iss': 'https://accounts.google.com',
                'sub': 'synthetic',
                'aud': 'test-audience',
                'exp':
                    DateTime.now()
                        .add(const Duration(minutes: 5))
                        .millisecondsSinceEpoch ~/
                    1000,
              }),
            ),
          )
          .replaceAll('=', '');
      expect(transport.accept('test.$payload.synthetic'), isTrue);
      final dio = Dio(BaseOptions(baseUrl: 'https://private.fixture/api'));
      final wire = _Wire();
      transport.install(dio, delegate: wire);
      addTearDown(transport.dispose);
      addTearDown(() => dio.close(force: true));
      final verified = await dio.post(
        '/app-check/verify',
        options: Options(headers: {'Authorization': 'Bearer laravel-fixture'}),
      );
      expect(wire.requests.single.headers['X-Firebase-AppCheck'], _proof);
      expect(
        wire.requests.single.headers['Authorization'],
        'Bearer laravel-fixture',
      );
      expect(wire.requests.single.data, isNull);
      expect(
        verified.requestOptions.headers.containsKey('X-Firebase-AppCheck'),
        isFalse,
      );
      await dio.get('/app-check/verify');
      await dio.post('/listing-documents/1');
      await dio.post(
        'https://foreign.fixture/api/app-check/verify',
        options: Options(headers: {'X-Firebase-AppCheck': _proof}),
      );
      expect(
        wire.requests
            .skip(1)
            .every(
              (request) => !request.headers.containsKey('X-Firebase-AppCheck'),
            ),
        isTrue,
      );
      expect(
        wire.requests.last.headers.containsKey('Proxy-Authorization'),
        isFalse,
      );
      transport.accountEnded();
      expect(await proof.proof(), isNull);
    },
  );
}
