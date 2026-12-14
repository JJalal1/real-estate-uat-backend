import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:dio/dio.dart';
import 'package:dio/io.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/network/private_acceptance.dart';
import 'package:real_estate_mobile/core/network/private_acceptance_gate.dart';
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
}) {
  String encode(Object item) =>
      base64Url.encode(utf8.encode(jsonEncode(item))).replaceAll('=', '');
  return '${encode({'alg': 'test'})}.${encode({'iss': 'https://accounts.google.com', 'aud': recipient, 'sub': subject, 'exp': expires.millisecondsSinceEpoch ~/ 1000})}.synthetic';
}

class _LocalHttp extends HttpOverrides {}

class _Accounts extends AuthController {
  @override
  Future<AuthUser?> build() async => null;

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
        response.statusCode = HttpStatus.unauthorized;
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
