import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/local/stage6_secure_session_store.dart';
import 'package:real_estate_mobile/features/account/data/android_restore_bridge.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';

class _RestoreBridge extends AndroidRestoreBridge {
  _RestoreBridge({this.supported = true, this.credential = 'test-proof'});
  final bool supported;
  final String? credential;
  var retrievals = 0;
  var clears = 0;
  final queued = <String>[];

  @override
  Future<List<String>> pendingRevocations() async => List.of(queued);

  @override
  Future<void> confirmRevocation(String revocation) async {
    queued.remove(revocation);
  }

  @override
  Future<bool> canRestore() async => supported;

  @override
  Future<String?> retrieve(String options) async {
    retrievals++;
    return credential;
  }

  @override
  Future<void> clear() async {
    clears++;
  }
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  final messenger =
      TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
  const secure = MethodChannel('real_estate/secure_store');
  final store = Stage6SecureSessionStore.instance;
  String? savedToken;
  const options = '/auth/android-restore/verification/options';
  const verify = '/auth/android-restore/verification';
  const logout = '/auth/logout';

  setUp(() {
    store.beginSessionChange();
    savedToken = null;
    messenger.setMockMethodCallHandler(secure, (call) async {
      switch (call.method) {
        case 'readToken':
          return savedToken;
        case 'writeToken':
          savedToken = (call.arguments as Map)['token'] as String;
        case 'deleteToken':
          savedToken = null;
        default:
          throw StateError('Unexpected secure store operation');
      }
      return null;
    });
  });

  tearDown(() => messenger.setMockMethodCallHandler(secure, null));

  Dio client(
    void Function(RequestOptions, RequestInterceptorHandler) onRequest,
  ) {
    final dio = Dio(BaseOptions(baseUrl: 'https://aqari.example.test/api'))
      ..interceptors.add(InterceptorsWrapper(onRequest: onRequest));
    addTearDown(() => dio.close(force: true));
    return dio;
  }

  void respond(
    RequestOptions request,
    RequestInterceptorHandler handler,
    Map<String, dynamic> data,
  ) {
    handler.resolve(
      Response(requestOptions: request, statusCode: 200, data: {'data': data}),
    );
  }

  test(
    'does not request a restore challenge with an existing session or unsupported device',
    () async {
      final dio = client((_, _) => fail('Unexpected network request'));
      final bridge = _RestoreBridge();
      await store.writeToken('manually-signed-in');
      final existing = AuthRepository(dio, androidRestore: bridge);
      expect(await existing.restoreAndroidSession(() => true), isNull);
      expect(bridge.retrievals, 0);

      await store.deleteToken();
      final unsupported = AuthRepository(
        dio,
        androidRestore: _RestoreBridge(supported: false),
      );
      expect(await unsupported.restoreAndroidSession(() => true), isNull);
      expect(savedToken, isNull);
    },
  );

  test(
    'stores a fresh session only after the server verifies the restored proof',
    () async {
      final bridge = _RestoreBridge();
      final dio = client((request, handler) {
        expect(request.followRedirects, isFalse);
        expect(request.headers['Authorization'], isNull);
        expect(savedToken, isNull);
        if (request.path == options) {
          respond(request, handler, {
            'challenge_id': 'challenge',
            'options': '{}',
          });
        } else {
          expect(request.path, verify);
          expect(request.data, {
            'challenge_id': 'challenge',
            'credential': 'test-proof',
          });
          respond(request, handler, {
            'token': 'fresh-token',
            'user': {'id': 7},
          });
        }
      });
      final result = await AuthRepository(
        dio,
        androidRestore: bridge,
      ).restoreAndroidSession(() => true);
      expect(result?.id, 7);
      expect(savedToken, 'fresh-token');
      expect(bridge.retrievals, 1);
    },
  );

  test(
    'a late restore cannot replace an account signed in during verification',
    () async {
      final entered = Completer<void>(),
          reply = Completer<void>(),
          discarded = Completer<void>();
      final dio = client((request, handler) async {
        if (request.path == options) {
          respond(request, handler, {
            'challenge_id': 'challenge',
            'options': '{}',
          });
        } else if (request.path == verify) {
          entered.complete();
          await reply.future;
          respond(request, handler, {
            'token': 'abandoned-restore',
            'user': {'id': 7},
          });
        } else {
          expect(request.path, logout);
          expect(request.headers['Authorization'], 'Bearer abandoned-restore');
          respond(request, handler, {});
          discarded.complete();
        }
      });
      final restored = AuthRepository(
        dio,
        androidRestore: _RestoreBridge(),
      ).restoreAndroidSession(() => true);
      await entered.future;
      await store.writeToken('new-otp-session');
      reply.complete();
      expect(await restored, isNull);
      await discarded.future;
      expect(savedToken, 'new-otp-session');
    },
  );

  test(
    'an absent native restore key falls back quietly to traditional sign-in',
    () async {
      final bridge = _RestoreBridge(credential: null);
      final dio = client((request, handler) {
        expect(request.path, options);
        respond(request, handler, {
          'challenge_id': 'challenge',
          'options': '{}',
        });
      });
      expect(
        await AuthRepository(
          dio,
          androidRestore: bridge,
        ).restoreAndroidSession(() => true),
        isNull,
      );
      expect(bridge.retrievals, 1);
      expect(savedToken, isNull);
    },
  );

  test(
    'a durable logout proof retries independently of the auth session',
    () async {
      final bridge = _RestoreBridge()..queued.add('test-revoke-only-proof');
      var online = false;
      final dio = client((request, handler) {
        expect(request.path, '/auth/android-restore/revocation');
        expect(request.headers['Authorization'], isNull);
        expect(request.data, {'revocation': 'test-revoke-only-proof'});
        if (online) {
          handler.resolve(
            Response<void>(requestOptions: request, statusCode: 204),
          );
        } else {
          handler.reject(
            DioException(
              requestOptions: request,
              type: DioExceptionType.connectionError,
            ),
          );
        }
      });
      final repository = AuthRepository(dio, androidRestore: bridge);
      await repository.flushAndroidRestoreRevocations();
      expect(bridge.queued, hasLength(1));
      online = true;
      await repository.flushAndroidRestoreRevocations();
      expect(bridge.queued, isEmpty);
      expect(savedToken, isNull);
    },
  );

  test(
    'logout clears native restore state even when the network fails',
    () async {
      final bridge = _RestoreBridge();
      final dio = client((request, handler) {
        expect(request.path, logout);
        handler.reject(
          DioException(
            requestOptions: request,
            type: DioExceptionType.connectionError,
          ),
        );
      });
      await store.writeToken('signed-in');
      await expectLater(
        AuthRepository(dio, androidRestore: bridge).logout(),
        throwsA(isA<DioException>()),
      );
      expect(bridge.clears, 1);
      expect(savedToken, isNull);
    },
  );
}
