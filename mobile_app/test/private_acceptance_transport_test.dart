import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:dio/dio.dart';
import 'package:dio/io.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:google_sign_in/google_sign_in.dart';
import 'package:real_estate_mobile/core/network/private_acceptance.dart';
import 'package:real_estate_mobile/core/network/private_acceptance_gate.dart';
import 'package:real_estate_mobile/core/network/private_google_identity.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/properties/data/private_acceptance_video.dart';

const audience = 'synthetic-acceptance-client';
const video =
    '/api/listing-videos/12345678-1234-1234-1234-123456789abc/economy';
const _codec = StandardMethodCodec();

String testToken(
  DateTime expires, {
  String subject = 'approved-tester',
  String recipient = audience,
  DateTime? issuedAt,
}) {
  String encode(Object item) =>
      base64Url.encode(utf8.encode(jsonEncode(item))).replaceAll('=', '');
  final claims = encode({
    'iss': 'https://accounts.google.com',
    'aud': recipient,
    'sub': subject,
    'iat':
        (issuedAt ?? expires.subtract(const Duration(hours: 1)))
            .millisecondsSinceEpoch ~/
        1000,
    'exp': expires.millisecondsSinceEpoch ~/ 1000,
  });
  return '${encode({'alg': 'test'})}.$claims.synthetic';
}

class _LocalHttp extends HttpOverrides {}

class _Google implements PrivateGoogleIdentity {
  String? credential;
  GoogleSignInException? signInError;
  Future<String?> Function()? renewal;
  var renewals = 0;
  var signOuts = 0;

  @override
  Future<String?> signIn() async {
    if (signInError case final error?) throw error;
    return credential;
  }

  @override
  Future<String?> renew() async {
    renewals++;
    return await renewal?.call();
  }

  @override
  Future<void> signOut() async => signOuts++;
}

class _Accounts extends AuthController {
  var logouts = 0;

  @override
  Future<AuthUser?> build() async => null;

  @override
  Future<void> logout() async {
    logouts++;
    state = const AsyncData(null);
  }

  @override
  Future<void> preparePrivateAcceptanceSession() => logout();

  void loading() => state = const AsyncLoading();

  void changeTo(int id) => state = AsyncData(AuthUser.fromJson({'id': id}));
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  late Directory directory;
  late SecurityContext serverContext, clientContext;
  late HttpServer api, foreign;
  late Dio dio;
  late PrivateAcceptanceTransport gate;
  late DateTime now;
  late String accepted;
  late List<Map<String, String?>> hits;
  late List<Map<String, String?>> foreignHits;
  late Uint8List clip;
  late Completer<void> pending, finishPending;
  var transient = false;
  var deferRange = false;
  var timeoutRange = false;
  int? iapStatus;

  String origin(HttpServer server) => 'https://127.0.0.1:${server.port}';
  IOHttpClientAdapter localAdapter() => IOHttpClientAdapter(
    createHttpClient: () =>
        _LocalHttp().createHttpClient(clientContext)
          ..findProxy = (_) => 'DIRECT',
  );

  setUpAll(() async {
    directory = await Directory.systemTemp.createTemp(
      'aqari-private-iap-test-',
    );
    final certificate = '${directory.path}/cert.pem',
        key = '${directory.path}/key.pem';
    final openssl = await Process.run('openssl', [
      'req',
      '-x509',
      '-newkey',
      'rsa:2048',
      '-nodes',
      '-days',
      '1',
      '-subj',
      '/CN=127.0.0.1',
      '-addext',
      'subjectAltName=IP:127.0.0.1',
      '-keyout',
      key,
      '-out',
      certificate,
    ]);
    expect(
      openssl.exitCode,
      0,
      reason: 'Generate a disposable loopback certificate',
    );
    serverContext = SecurityContext()
      ..useCertificateChain(certificate)
      ..usePrivateKey(key);
    clientContext = SecurityContext()..setTrustedCertificates(certificate);
  });

  tearDownAll(() async => directory.delete(recursive: true));

  setUp(() async {
    now = DateTime.now();
    accepted = testToken(now.add(const Duration(minutes: 25)));
    hits = [];
    foreignHits = [];
    transient = false;
    deferRange = false;
    timeoutRange = false;
    iapStatus = null;
    pending = Completer<void>();
    finishPending = Completer<void>();
    clip = Uint8List.fromList(List.generate(640, (index) => index % 256));
    api = await HttpServer.bindSecure(
      InternetAddress.loopbackIPv4,
      0,
      serverContext,
    );
    foreign = await HttpServer.bindSecure(
      InternetAddress.loopbackIPv4,
      0,
      serverContext,
    );

    Map<String, String?> observed(HttpRequest r) => {
      'path': r.uri.path,
      'gateway': r.headers.value('Proxy-Authorization'),
      'account': r.headers.value(HttpHeaders.authorizationHeader),
      'cookie': r.headers.value(HttpHeaders.cookieHeader),
      'range': r.headers.value('Range'),
    };
    foreign.listen((request) async {
      foreignHits.add(observed(request));
      request.response.write('external test fixture');
      await request.response.close();
    });
    api.listen((request) async {
      final row = observed(request);
      hits.add(row);
      final response = request.response;
      response.headers.contentType = ContentType.json;
      if (request.uri.path == '/api/default') {
        response.write('{"status":"ok"}');
      } else if (row['gateway'] != 'Bearer $accepted') {
        response.statusCode = iapStatus ?? HttpStatus.unauthorized;
        response.headers.set('X-Goog-IAP-Generated-Response', 'true');
      } else if (request.uri.path == '/api/redirect') {
        response.statusCode = HttpStatus.temporaryRedirect;
        response.headers.set(HttpHeaders.locationHeader, origin(foreign));
      } else if (request.uri.path == '/api/hold') {
        pending.complete();
        await finishPending.future;
      } else if (request.uri.path == '/api/property-media/4') {
        response.headers.contentType = ContentType('image', 'jpeg');
        response.add([1, 2, 3]);
      } else if (request.uri.path == '/api/listing-documents/12') {
        if (row['account'] == 'Bearer laravel-owner' ||
            row['account'] == 'Bearer laravel-reviewer') {
          response.headers.contentType = ContentType('application', 'pdf');
          response.write('%PDF-fixture');
        } else {
          response.statusCode = row['account'] == null ? 401 : 403;
        }
      } else if (request.uri.path == video) {
        final waitForCancel = deferRange;
        final waitForTimeout = timeoutRange;
        deferRange = false;
        timeoutRange = false;
        if (waitForCancel) {
          pending.complete();
          await finishPending.future;
        }
        if (waitForTimeout) {
          await Future<void>.delayed(const Duration(milliseconds: 900));
        }
        if (row['account'] != 'Bearer laravel-owner' &&
            row['cookie'] != 'aqari_video_preview=reviewer') {
          response.statusCode = HttpStatus.notFound;
        } else if (transient) {
          transient = false;
          response.statusCode = HttpStatus.serviceUnavailable;
        } else {
          final range = RegExp(
            r'^bytes=(\d+)-(\d+)$',
          ).firstMatch(row['range'] ?? '')!;
          final first = int.parse(range[1]!);
          final last = int.parse(range[2]!).clamp(0, clip.length - 1);
          if (first > last) {
            response.statusCode = HttpStatus.requestedRangeNotSatisfiable;
            response.headers.set('Content-Range', 'bytes */${clip.length}');
          } else {
            response.statusCode = HttpStatus.partialContent;
            response.headers.contentType = ContentType('video', 'mp4');
            response.headers.set(
              'Content-Range',
              'bytes $first-$last/${clip.length}',
            );
            response.add(clip.sublist(first, last + 1));
          }
        }
      } else {
        response.write('{"status":"ok"}');
      }
      try {
        await response.close();
      } on SocketException {
        /* Deliberate cancellation. */
      }
    });
    dio = Dio(
      BaseOptions(
        baseUrl: '${origin(api)}/api',
        connectTimeout: const Duration(seconds: 2),
        receiveTimeout: const Duration(seconds: 2),
      ),
    );
    gate = PrivateAcceptanceTransport(
      origin: origin(api),
      audience: audience,
      now: () => now,
    );
    gate.install(dio, delegate: localAdapter());
  });

  tearDown(() async {
    if (!finishPending.isCompleted) finishPending.complete();
    dio.close(force: true);
    gate.dispose();
    await api.close(force: true);
    await foreign.close(force: true);
  });

  Future<dynamic> nativeCall(int id, String method, Object? arguments) async {
    final reply = Completer<ByteData?>();
    await TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .handlePlatformMessage(
          'aqari/private-video/$id',
          _codec.encodeMethodCall(MethodCall(method, arguments)),
          reply.complete,
        );
    final response = await reply.future;
    if (response == null) throw MissingPluginException();
    return _codec.decodeEnvelope(response);
  }

  void useGoogle(_Google google) {
    final options = dio.options;
    dio.close(force: true);
    gate.dispose();
    dio = Dio(options);
    gate = PrivateAcceptanceTransport(
      origin: origin(api),
      audience: audience,
      google: google,
      now: () => now,
    );
    gate.install(dio, delegate: localAdapter());
  }

  test(
    'Google diagnoses SDK, JWT, clock and local cleanup without a network request',
    () async {
      final google = _Google();
      useGoogle(google);
      var prepared = 0;
      Future<bool> prepare() async {
        prepared++;
        return true;
      }

      google.signInError = const GoogleSignInException(
        code: GoogleSignInExceptionCode.interrupted,
        description: 'synthetic account and payload details',
      );
      expect(await gate.signInGoogle(prepare), isFalse);
      expect(gate.diagnosticCode, 'googleSdk.interrupted');
      google.signInError = null;
      expect(await gate.signInGoogle(prepare), isFalse);
      expect(gate.diagnosticCode, 'googleMissingIdToken');
      for (final (token, code) in [
        ('bad-token', 'jwtFormat'),
        (
          testToken(
            now.add(const Duration(minutes: 20)),
            recipient: 'unexpected',
          ),
          'jwtAudience',
        ),
        (testToken(now.subtract(const Duration(seconds: 1))), 'jwtExpired'),
        (
          testToken(now.add(const Duration(minutes: 61)), issuedAt: now),
          'jwtLifetime',
        ),
        (
          testToken(now.add(const Duration(hours: 1, seconds: 90))),
          'jwtClockSkew',
        ),
      ]) {
        google.credential = token;
        expect(await gate.signInGoogle(prepare), isFalse);
        expect(gate.diagnosticCode, code);
      }
      expect(prepared, 0);
      google.credential = testToken(
        now.add(const Duration(hours: 1, seconds: 30)),
      );
      expect(await gate.signInGoogle(() async => false), isFalse);
      expect(gate.diagnosticCode, 'laravelSessionNotCleared');
      expect(await gate.signInGoogle(prepare), isTrue);
      expect(gate.diagnosticCode, isNull);
      expect(prepared, 1);
      expect(hits, isEmpty);
      now = now.add(const Duration(hours: 1, seconds: 1));
      expect(
        gate.ready,
        isFalse,
        reason: 'the local lease is still capped at an hour',
      );
    },
  );

  test(
    'expired background access renews for the same identity on resume',
    () async {
      final google = _Google()..credential = accepted;
      useGoogle(google);
      expect(await gate.signInGoogle(() async => true), isTrue);
      final revision = gate.sessionRevision;
      gate.setGoogleForeground(false);
      now = now.add(const Duration(minutes: 26));
      await expectLater(dio.get('/health'), throwsA(isA<DioException>()));
      expect(google.renewals, 0);
      expect(hits, isEmpty);
      accepted = testToken(now.add(const Duration(minutes: 25)));
      google.renewal = () async => accepted;
      gate.setGoogleForeground(true);
      expect((await dio.get('/health')).statusCode, 200);
      expect(google.renewals, 1);
      expect(gate.sessionRevision, revision);
    },
  );

  test(
    'an IAP authentication response renews once without replaying a write',
    () async {
      final google = _Google()..credential = accepted;
      useGoogle(google);
      expect(await gate.signInGoogle(() async => true), isTrue);
      final old = accepted;
      accepted = testToken(now.add(const Duration(minutes: 30)));
      google.renewal = () async => accepted;
      await expectLater(
        dio.post('/write', data: {'fixture': true}),
        throwsA(isA<DioException>()),
      );
      expect(await gate.ensureReady(), isTrue);
      expect(google.renewals, 1);
      expect(hits.single['path'], '/api/write');
      expect(hits.single['gateway'], 'Bearer $old');
      expect((await dio.get('/health')).statusCode, 200);
      expect(hits.last['gateway'], 'Bearer $accepted');
    },
  );

  test(
    'a second IAP challenge locks access and rejects the latest declined credential',
    () async {
      final google = _Google()..credential = accepted;
      useGoogle(google);
      expect(await gate.signInGoogle(() async => true), isTrue);
      final fresh = testToken(now.add(const Duration(minutes: 27)));
      google.renewal = () async => fresh;
      accepted = testToken(now.add(const Duration(minutes: 30)));
      await expectLater(dio.get('/health'), throwsA(isA<DioException>()));
      expect(await gate.ensureReady(), isTrue);
      await expectLater(dio.get('/health'), throwsA(isA<DioException>()));
      expect(gate.diagnosticCode, 'iapAuthenticationRequired');
      expect(gate.ready, isFalse);
      expect(google.renewals, 1);
      google.credential = fresh;
      expect(await gate.signInGoogle(() async => true), isFalse);
      expect(gate.diagnosticCode, 'iapCredentialUnchanged');
      expect(hits, hasLength(2));
    },
  );

  test(
    'IAP refusal, infrastructure errors and a repeated credential stay distinct',
    () async {
      final google = _Google()..credential = accepted;
      useGoogle(google);
      expect(await gate.signInGoogle(() async => true), isTrue);
      final old = accepted;
      accepted = testToken(now.add(const Duration(minutes: 30)));
      iapStatus = HttpStatus.serviceUnavailable;
      await expectLater(dio.get('/health'), throwsA(isA<DioException>()));
      expect(gate.ready, isTrue);
      expect(google.renewals, 0);
      iapStatus = HttpStatus.forbidden;
      await expectLater(dio.get('/health'), throwsA(isA<DioException>()));
      expect(gate.diagnosticCode, 'iapAccessDenied');
      expect(gate.ready, isFalse);
      expect(google.renewals, 0);
      expect(
        await gate.signInGoogle(
          () async => fail('the same account requires no cleanup'),
        ),
        isTrue,
      );
      google.renewal = () async => old;
      iapStatus = HttpStatus.unauthorized;
      await expectLater(dio.get('/health'), throwsA(isA<DioException>()));
      expect(await gate.ensureReady(), isFalse);
      expect(gate.diagnosticCode, 'iapCredentialUnchanged');
      expect(google.renewals, 1);
    },
  );

  test(
    'Google account switch keeps the old identity fenced until Laravel cleanup succeeds',
    () async {
      final google = _Google()..credential = accepted;
      useGoogle(google);
      expect(await gate.signInGoogle(() async => true), isTrue);
      gate.suspend(issue: PrivateAcceptanceIssue.iapAccessDenied);
      expect(await gate.switchGoogleAccount(() async => false), isFalse);
      expect(gate.hasGoogleSession, isTrue);
      final replacement = testToken(
        now.add(const Duration(minutes: 30)),
        subject: 'other-tester',
      );
      google.credential = replacement;
      expect(await gate.signInGoogle(() async => true), isFalse);
      expect(gate.diagnosticCode, 'googleAccountChanged');
      final cleanup = Completer<bool>();
      final switching = gate.switchGoogleAccount(() => cleanup.future);
      expect(await gate.signInGoogle(() async => true), isFalse);
      cleanup.complete(true);
      expect(await switching, isTrue);
      accepted = replacement;
      expect(await gate.signInGoogle(() async => true), isTrue);
      expect(google.signOuts, 1);
      expect((await dio.get('/health')).statusCode, 200);
    },
  );

  test(
    'Google renews once across video, images and Laravel requests',
    () async {
      final google = _Google()..credential = accepted;
      useGoogle(google);
      expect(gate.accept(accepted), isFalse);
      expect(await gate.signInGoogle(() async => false), isFalse);
      google.credential = testToken(
        now.add(const Duration(minutes: 20)),
        recipient: 'foreign',
      );
      expect(await gate.signInGoogle(() async => true), isFalse);
      google.credential = accepted;
      var preparations = 0;
      expect(
        await gate.signInGoogle(() async {
          preparations++;
          return true;
        }),
        isTrue,
      );
      final playback = PrivateAcceptanceVideo(
        dio: dio,
        transport: gate,
        uri: Uri.parse('${origin(api)}$video'),
        credentials: (_) async => {'Cookie': 'aqari_video_preview=reviewer'},
        isCurrent: () => true,
      );
      addTearDown(playback.close);
      await playback.open();
      hits.clear();

      now = now.add(const Duration(minutes: 26));
      accepted = testToken(now.add(const Duration(minutes: 25)));
      final renewal = Completer<String?>();
      final starting = Completer<void>();
      google.renewal = () {
        starting.complete();
        return renewal.future;
      };
      final range = nativeCall(playback.id, 'read', {
        'request': 1,
        'offset': 12,
        'length': 8,
      });
      await starting.future;
      final image = gate.image(
        dio,
        Uri.parse('${origin(api)}/api/property-media/4'),
        CancelToken(),
      );
      final document = dio.get(
        '/listing-documents/12',
        options: Options(headers: {'Authorization': 'Bearer laravel-owner'}),
      );
      expect(hits, isEmpty);
      renewal.complete(accepted);
      expect(await range, clip.sublist(12, 20));
      expect(await image, [1, 2, 3]);
      expect((await document).statusCode, 200);
      expect(google.renewals, 1);
      expect(preparations, 1);
      expect(hits.every((hit) => hit['gateway'] == 'Bearer $accepted'), isTrue);
      expect(
        hits.singleWhere((hit) => hit['range'] == 'bytes=12-19')['cookie'],
        'aqari_video_preview=reviewer',
      );
      expect(
        hits.singleWhere(
          (hit) => hit['path']!.contains('documents'),
        )['account'],
        'Bearer laravel-owner',
      );
      await dio.put(origin(foreign), data: 'synthetic GCS upload');
      expect(foreignHits.single['gateway'], isNull);
    },
  );

  test(
    'Google refresh cannot switch principals or revive a logged-out scope',
    () async {
      final google = _Google()..credential = accepted;
      useGoogle(google);
      expect(await gate.signInGoogle(() async => true), isTrue);
      now = now.add(const Duration(minutes: 26));
      final different = testToken(
        now.add(const Duration(minutes: 25)),
        subject: 'new-tester',
      );
      google.renewal = () async => different;
      await expectLater(dio.get('/health'), throwsA(isA<DioException>()));
      expect(hits, isEmpty);
      expect(gate.showApp, isFalse);
      google.credential = different;
      expect(await gate.signInGoogle(() async => true), isFalse);
      gate.accountEnded();
      expect(await gate.signInGoogle(() async => true), isTrue);
      expect(google.signOuts, 1);

      now = now.add(const Duration(minutes: 26));
      final starting = Completer<void>();
      final renewal = Completer<String?>();
      google.renewal = () {
        starting.complete();
        return renewal.future;
      };
      final request = expectLater(
        dio.get('/health'),
        throwsA(isA<DioException>()),
      );
      await starting.future;
      gate.accountEnded();
      renewal.complete(
        testToken(now.add(const Duration(minutes: 25)), subject: 'new-tester'),
      );
      await request;
      expect(gate.ready, isFalse);
      expect(hits, isEmpty);
      google.credential = accepted = testToken(
        now.add(const Duration(minutes: 25)),
      );
      expect(await gate.signInGoogle(() async => true), isTrue);
      expect(google.signOuts, 2);
      expect((await dio.get('/health')).statusCode, 200);
    },
  );

  test(
    'approved TLS carries separate credentials and rejects a foreign redirect or account request',
    () async {
      expect(gate.accept(accepted), isTrue);
      final response = await dio.get(
        '/health',
        options: Options(headers: {'Authorization': 'Bearer laravel-owner'}),
      );
      expect(response.data['status'], 'ok');
      expect(
        response.requestOptions.headers.containsKey('Proxy-Authorization'),
        isFalse,
      );
      expect(hits.last['gateway'], 'Bearer $accepted');
      expect(hits.last['account'], 'Bearer laravel-owner');
      await expectLater(dio.get('/redirect'), throwsA(isA<DioException>()));
      await expectLater(
        dio.get(
          origin(foreign),
          options: Options(headers: {'Authorization': 'Bearer laravel-owner'}),
        ),
        throwsA(isA<DioException>()),
      );
      await expectLater(
        dio.get(
          origin(foreign),
          options: Options(headers: {'Cookie': 'aqari_video_preview=fixture'}),
        ),
        throwsA(isA<DioException>()),
      );
      expect(foreignHits, isEmpty);
      await dio.get(origin(foreign));
      expect(foreignHits.single['gateway'], isNull);
    },
  );

  test(
    'missing, wrong-audience and expired credentials stay local; renewal and switch work',
    () async {
      await expectLater(dio.get('/health'), throwsA(isA<DioException>()));
      expect(
        gate.accept(
          testToken(now.add(const Duration(minutes: 1)), recipient: 'foreign'),
        ),
        isFalse,
      );
      expect(hits, isEmpty);
      expect(gate.accept(accepted), isTrue);
      now = now.add(const Duration(minutes: 26));
      await expectLater(dio.get('/health'), throwsA(isA<DioException>()));
      expect(hits, isEmpty);
      accepted = testToken(now.add(const Duration(minutes: 20)));
      expect(gate.accept(accepted), isTrue);
      expect((await dio.get('/health')).statusCode, 200);
      final other = testToken(
        now.add(const Duration(minutes: 20)),
        subject: 'different-tester',
      );
      expect(gate.accept(other), isFalse);
      final delayed = expectLater(
        dio.get('/hold'),
        throwsA(isA<DioException>()),
      );
      await pending.future;
      gate.accountEnded();
      await delayed;
      await expectLater(dio.get('/health'), throwsA(isA<DioException>()));
      accepted = other;
      expect(gate.accept(other), isTrue);
      expect((await dio.get('/health')).statusCode, 200);
    },
  );

  test(
    'gateway rejection is distinct from Laravel denial and leaves no credential in errors',
    () async {
      expect(gate.accept(accepted), isTrue);
      for (final (token, status) in [
        (null, 401),
        ('laravel-other', 403),
        ('laravel-owner', 200),
        ('laravel-reviewer', 200),
      ]) {
        final reply = await dio.get(
          '/listing-documents/12',
          options: Options(
            responseType: ResponseType.bytes,
            validateStatus: (_) => true,
            headers: {if (token != null) 'Authorization': 'Bearer $token'},
          ),
        );
        expect(reply.statusCode, status);
        expect(gate.ready, isTrue);
      }
      final image = await gate.image(
        dio,
        Uri.parse('${origin(api)}/api/property-media/4'),
        CancelToken(),
      );
      expect(image, [1, 2, 3]);
      accepted = testToken(now.add(const Duration(minutes: 19)));
      await expectLater(
        dio.get('/health'),
        throwsA(
          isA<DioException>()
              .having(
                (e) => e.response?.statusCode,
                'gateway is separate',
                isNull,
              )
              .having(
                (e) => e.requestOptions.headers['Proxy-Authorization'],
                'outgoing header is private',
                isNull,
              ),
        ),
      );
      expect(gate.ready, isFalse);
    },
  );

  test(
    'native channel consumes bounded 206 and EOF 416 for owner and preview-cookie reviewer',
    () async {
      expect(gate.accept(accepted), isTrue);
      for (final headers in [
        {'Authorization': 'Bearer laravel-owner'},
        {'Cookie': 'aqari_video_preview=reviewer'},
      ]) {
        final playback = PrivateAcceptanceVideo(
          dio: dio,
          transport: gate,
          uri: Uri.parse('${origin(api)}$video'),
          isCurrent: () => true,
          credentials: (_) async => headers,
        );
        final args = await playback.open();
        expect(args.keys, unorderedEquals(['privateStream', 'streamSize']));
        expect(args['streamSize'], clip.length);
        transient = true;
        final bytes = await nativeCall(playback.id, 'read', {
          'request': 1,
          'offset': 600,
          'length': 100,
        });
        expect(bytes, clip.sublist(600));
        expect(
          hits.where((hit) => hit['range'] == 'bytes=600-699').length,
          greaterThanOrEqualTo(2),
        );
        expect(
          await nativeCall(playback.id, 'read', {
            'request': 2,
            'offset': clip.length,
            'length': 1,
          }),
          isEmpty,
        );
        await nativeCall(playback.id, 'close', null);
        await expectLater(
          nativeCall(playback.id, 'read', {
            'request': 3,
            'offset': 0,
            'length': 1,
          }),
          throwsA(isA<MissingPluginException>()),
        );
      }
      for (final headers in [
        <String, String>{},
        {'Authorization': 'Bearer laravel-other'},
      ]) {
        final denied = PrivateAcceptanceVideo(
          dio: dio,
          transport: gate,
          uri: Uri.parse('${origin(api)}$video'),
          isCurrent: () => true,
          credentials: (_) async => headers,
        );
        await expectLater(
          denied.open(),
          throwsA(
            isA<DioException>().having(
              (e) => e.response?.statusCode,
              'status',
              404,
            ),
          ),
        );
        denied.close();
      }
    },
  );

  test(
    'native seek cancellation stops the read and a timed-out range retries once',
    () async {
      expect(gate.accept(accepted), isTrue);
      final playback = PrivateAcceptanceVideo(
        dio: dio,
        transport: gate,
        uri: Uri.parse('${origin(api)}$video'),
        isCurrent: () => true,
        credentials: (_) async => {'Authorization': 'Bearer laravel-owner'},
      );
      addTearDown(playback.close);
      await playback.open();
      deferRange = true;
      final cancelled = expectLater(
        nativeCall(playback.id, 'read', {
          'request': 1,
          'offset': 15,
          'length': 10,
        }),
        throwsA(isA<PlatformException>()),
      );
      await pending.future;
      await nativeCall(playback.id, 'cancel', {'request': 1});
      await cancelled;
      finishPending.complete();
      expect(hits.where((hit) => hit['range'] == 'bytes=15-24'), hasLength(1));
      dio.options.receiveTimeout = const Duration(milliseconds: 350);
      timeoutRange = true;
      expect(
        await nativeCall(playback.id, 'read', {
          'request': 2,
          'offset': 25,
          'length': 10,
        }),
        clip.sublist(25, 35),
      );
      expect(hits.where((hit) => hit['range'] == 'bytes=25-34'), hasLength(2));
    },
  );

  test('default Dio stays free of the optional gateway credential', () async {
    expect(gate.accept(accepted), isTrue);
    final regular = Dio()..httpClientAdapter = localAdapter();
    addTearDown(() => regular.close(force: true));
    expect((await regular.get('${origin(api)}/api/default')).statusCode, 200);
    expect(hits.single['gateway'], isNull);
  });

  testWidgets(
    'owner gate opens Google mode only after closing a prior Laravel session',
    (tester) async {
      final accounts = _Accounts();
      final google = _Google()..credential = accepted;
      useGoogle(google);
      const store = MethodChannel('real_estate/secure_store');
      final messenger =
          TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
      var priorTokenRemains = true;
      var storageUnavailable = false;
      messenger.setMockMethodCallHandler(store, (_) async {
        if (storageUnavailable) {
          throw PlatformException(
            code: 'SECURE_STORAGE_FAILED',
            message: 'raw fixture detail',
          );
        }
        return priorTokenRemains ? 'synthetic-prior-laravel-session' : null;
      });
      addTearDown(() => messenger.setMockMethodCallHandler(store, null));
      await tester.pumpWidget(
        ProviderScope(
          overrides: [authControllerProvider.overrideWith(() => accounts)],
          child: PrivateAcceptanceGate(
            transport: gate,
            child: const MaterialApp(home: Text('Protected fixture')),
          ),
        ),
      );
      expect(find.byType(TextField), findsNothing);
      await tester.tap(find.text('الدخول باستخدام Google'));
      await tester.pumpAndSettle();
      expect(find.text('Protected fixture'), findsNothing);
      expect(accounts.logouts, 1);
      expect(gate.diagnosticCode, 'laravelSessionNotCleared');
      expect(find.text('laravelSessionNotCleared'), findsOneWidget);
      storageUnavailable = true;
      await tester.tap(find.text('الدخول باستخدام Google'));
      await tester.pumpAndSettle();
      expect(find.text('laravelStoreUnavailable'), findsOneWidget);
      expect(find.textContaining('raw fixture detail'), findsNothing);
      storageUnavailable = false;
      priorTokenRemains = false;
      await tester.tap(find.text('الدخول باستخدام Google'));
      await tester.pumpAndSettle();
      expect(find.text('Protected fixture'), findsOneWidget);
      accounts.changeTo(18);
      await tester.pumpAndSettle();
      accounts.loading();
      await tester.pumpAndSettle();
      expect(find.text('Protected fixture'), findsOneWidget);
      gate.suspend(issue: PrivateAcceptanceIssue.iapAccessDenied);
      await tester.pumpAndSettle();
      expect(find.text('iapAccessDenied'), findsOneWidget);
      await accounts.logout();
      await tester.pumpAndSettle();
      expect(find.text('Protected fixture'), findsNothing);
      expect(google.signOuts, 1);
      await tester.pumpWidget(const SizedBox());
      gate.suspend();
    },
  );

  testWidgets(
    'Google renewal starts before expiry and keeps the live session mounted',
    (tester) async {
      final google = _Google()..credential = accepted;
      useGoogle(google);
      final initial = gate.signInGoogle(() async => true);
      await tester.pump(Duration.zero);
      expect(await initial, isTrue);
      final revision = gate.sessionRevision;
      final renewed = testToken(now.add(const Duration(minutes: 48)));
      google.renewal = () async => renewed;
      now = now.add(const Duration(minutes: 24));
      await tester.pump(const Duration(minutes: 24, seconds: 1));
      expect(google.renewals, 1);
      expect(gate.ready, isTrue);
      expect(gate.sessionRevision, revision);
      now = now.add(const Duration(minutes: 2));
      expect(gate.ready, isTrue);
      gate.accountEnded();
      await tester.pump();
    },
  );

  testWidgets(
    'foreground gate admits an operator claim then locks on account change',
    (tester) async {
      final accounts = _Accounts();
      await tester.pumpWidget(
        ProviderScope(
          overrides: [authControllerProvider.overrideWith(() => accounts)],
          child: PrivateAcceptanceGate(
            transport: gate,
            child: const MaterialApp(home: Text('Protected fixture')),
          ),
        ),
      );
      expect(find.text('Protected fixture'), findsNothing);
      await tester.enterText(find.byType(TextField), accepted);
      await tester.tap(find.text('متابعة الاختبار'));
      await tester.pumpAndSettle();
      expect(find.text('Protected fixture'), findsOneWidget);
      accounts.changeTo(17);
      await tester.pumpAndSettle();
      expect(find.text('Protected fixture'), findsOneWidget);
      accounts.changeTo(18);
      await tester.pumpAndSettle();
      expect(gate.ready, isFalse);
      expect(find.text('Protected fixture'), findsNothing);
      expect(
        tester.widget<TextField>(find.byType(TextField)).controller!.text,
        isEmpty,
      );
      await tester.pumpWidget(const SizedBox());
    },
  );
}
