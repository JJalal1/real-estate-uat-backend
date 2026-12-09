import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/local/stage6_secure_session_store.dart';
import 'package:real_estate_mobile/core/network/api_client.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/reviews/data/listing_review_repository.dart';
import 'package:real_estate_mobile/features/reviews/presentation/review_protected_photo.dart';

const _base = 'https://synthetic.example/api';
const _document = '/api/listing-documents/31';
final _image = Uint8List.fromList(
  base64Decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
  ),
);

class _Actor extends AuthController {
  _Actor({this.guest = false});
  final bool guest;
  @override
  Future<AuthUser?> build() async =>
      guest ? null : AuthUser.fromJson({'id': 31, 'account_status': 'active'});

  void replace(int? id) {
    state = AsyncData(id == null
        ? null
        : AuthUser.fromJson({'id': id, 'account_status': 'active'}));
  }
}

class _Credentials implements AuthRepository {
  String token = 'synthetic-document-only';
  @override
  Future<Options> requiredAuthOptions() async =>
      Options(headers: {'Authorization': 'Bearer $token'});
  @override
  dynamic noSuchMethod(Invocation invocation) =>
      throw UnimplementedError('$invocation');
}

Dio _documentApi(List<RequestOptions> calls, int Function() status) {
  final dio = Dio(BaseOptions(baseUrl: _base));
  dio.interceptors.add(
    InterceptorsWrapper(
      onRequest: (request, handler) {
        calls.add(request);
        final code = status();
        final response = Response<List<int>>(
          requestOptions: request,
          statusCode: code,
          data: code == 200 ? _image : const [],
          headers: Headers.fromMap({
            'content-type': ['image/png'],
            'cache-control': ['private, no-store'],
          }),
        );
        if (code != 200) {
          handler.reject(
            DioException.badResponse(
              statusCode: code,
              requestOptions: request,
              response: response,
            ),
          );
        } else {
          handler.resolve(response);
        }
      },
    ),
  );
  addTearDown(() => dio.close(force: true));
  return dio;
}

Future<ProviderContainer> _scope(Dio dio,
    {bool guest = false, _Credentials? credentials}) async {
  final container = ProviderContainer(
    overrides: [
      dioProvider.overrideWithValue(dio),
      authControllerProvider.overrideWith(() => _Actor(guest: guest)),
      authRepositoryProvider.overrideWithValue(credentials ?? _Credentials()),
    ],
  );
  addTearDown(container.dispose);
  await container.read(authControllerProvider.future);
  return container;
}

class _PendingDocument {
  _PendingDocument(this.request, this.handler);
  final RequestOptions request;
  final RequestInterceptorHandler handler;
  bool completed = false;

  void complete([int status = 200]) {
    if (completed) return;
    completed = true;
    final response = Response<List<int>>(
        requestOptions: request,
        statusCode: status,
        data: status == 200 ? _image : const [],
        headers: Headers.fromMap({
          'cache-control': ['private, no-store']
        }));
    if (status == 200) {
      handler.resolve(response);
    } else {
      handler.reject(DioException.badResponse(
          statusCode: status, requestOptions: request, response: response));
    }
  }
}

Dio _pendingApi(List<_PendingDocument> calls) {
  final dio = Dio(BaseOptions(baseUrl: _base));
  dio.interceptors.add(InterceptorsWrapper(onRequest: (request, handler) {
    calls.add(_PendingDocument(request, handler));
  }));
  addTearDown(() {
    for (final call in calls) {
      call.complete();
    }
    dio.close(force: true);
  });
  return dio;
}

Widget _viewer(ProviderContainer container) => UncontrolledProviderScope(
    container: container,
    child: const MaterialApp(
        home: Scaffold(
            body:
                SizedBox.expand(child: ReviewProtectedPhoto(url: _document)))));

Future<void> _frames(WidgetTester tester) async {
  for (var frame = 0; frame < 6; frame++) {
    await tester.pump(const Duration(milliseconds: 20));
  }
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test(
    'private document uses the Laravel session without forwarding redirects',
    () async {
      final calls = <RequestOptions>[];
      final container = await _scope(_documentApi(calls, () => 200));
      final repository = container.read(listingReviewRepositoryProvider);
      expect(await repository.protectedImage(_document), _image);
      expect(
        calls.single.uri.toString(),
        'https://synthetic.example$_document',
      );
      expect(
        calls.single.headers['Authorization'],
        'Bearer synthetic-document-only',
      );
      expect(calls.single.followRedirects, isFalse);
      expect(calls.single.responseType, ResponseType.bytes);

      for (final url in [
        'https://foreign.example$_document',
        '//foreign.example$_document',
        'https://user:password@synthetic.example$_document',
        '/api/admin/users',
      ]) {
        await expectLater(repository.protectedImage(url), throwsStateError);
      }
      expect(calls, hasLength(1));
    },
  );

  for (final denial in {
    401: 'انتهت جلسة الحساب أو لم يتم تسجيل الدخول.',
    403: 'ليس لديك صلاحية لتنفيذ هذه العملية.',
    404: 'لم يعد هذا المحتوى متاحاً.',
  }.entries) {
    testWidgets('document displays the specific HTTP ${denial.key} denial', (
      tester,
    ) async {
      final calls = <RequestOptions>[];
      final container = await _scope(_documentApi(calls, () => denial.key));
      await tester.pumpWidget(
        UncontrolledProviderScope(
          container: container,
          child: const MaterialApp(
            home: Scaffold(body: ReviewProtectedPhoto(url: _document)),
          ),
        ),
      );
      await _frames(tester);
      expect(calls, hasLength(1));
      expect(find.text(denial.value), findsOneWidget);
      expect(find.byType(Image), findsNothing);
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox());
    });
  }

  testWidgets(
    'no-store document rechecks access after closing and clears its decoded image',
    (tester) async {
      final calls = <RequestOptions>[];
      var status = 200;
      var visible = true;
      late StateSetter change;
      final container = await _scope(_documentApi(calls, () => status));
      await tester.pumpWidget(
        UncontrolledProviderScope(
          container: container,
          child: MaterialApp(
            home: StatefulBuilder(
              builder: (_, setState) {
                change = setState;
                return Scaffold(
                  body: visible
                      ? const SizedBox.expand(
                          child: ReviewProtectedPhoto(url: _document),
                        )
                      : const SizedBox(),
                );
              },
            ),
          ),
        ),
      );
      await _frames(tester);
      expect(calls, hasLength(1));
      final rendered = tester.widget<Image>(find.byType(Image));
      final key = await rendered.image.obtainKey(ImageConfiguration.empty);
      expect(
        PaintingBinding.instance.imageCache.statusForKey(key).tracked,
        isTrue,
      );

      change(() => visible = false);
      await _frames(tester);
      expect(
        PaintingBinding.instance.imageCache.statusForKey(key).tracked,
        isFalse,
      );
      status = 403;
      change(() => visible = true);
      await _frames(tester);
      expect(calls, hasLength(2));
      expect(find.byType(Image), findsNothing);
      expect(find.text('ليس لديك صلاحية لتنفيذ هذه العملية.'), findsOneWidget);
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox());
    },
  );

  testWidgets('guest never starts a private document request', (tester) async {
    final calls = <RequestOptions>[];
    final container = await _scope(_documentApi(calls, () => 200), guest: true);
    await tester.pumpWidget(
      UncontrolledProviderScope(
        container: container,
        child: const MaterialApp(
          home: Scaffold(body: ReviewProtectedPhoto(url: _document)),
        ),
      ),
    );
    await _frames(tester);
    expect(calls, isEmpty);
    expect(find.text('سجّل الدخول لعرض الصورة.'), findsOneWidget);
    await tester.pumpWidget(const SizedBox());
  });

  testWidgets('document consumers share a transfer until the last view closes',
      (tester) async {
    final calls = <_PendingDocument>[];
    final container = await _scope(_pendingApi(calls));
    var left = true, right = true;
    late StateSetter change;
    await tester.pumpWidget(UncontrolledProviderScope(
        container: container,
        child: MaterialApp(home: StatefulBuilder(builder: (_, setState) {
          change = setState;
          return Scaffold(
              body: Row(children: [
            if (left)
              const SizedBox(
                  key: ValueKey('left-document'),
                  width: 180,
                  height: 220,
                  child: ReviewProtectedPhoto(url: _document)),
            if (right)
              const SizedBox(
                  key: ValueKey('right-document'),
                  width: 180,
                  height: 220,
                  child: ReviewProtectedPhoto(url: _document)),
          ]));
        }))));
    await _frames(tester);
    expect(calls, hasLength(1));
    change(() => left = false);
    await _frames(tester);
    expect(calls.single.request.cancelToken!.isCancelled, isFalse);
    calls.single.complete();
    await _frames(tester);
    expect(find.byType(Image), findsOneWidget);
    change(() => left = true);
    await _frames(tester);
    expect(calls, hasLength(1));
    expect(find.byType(Image), findsNWidgets(2));
    change(() {
      left = false;
      right = false;
    });
    await _frames(tester);
    expect(calls.single.request.cancelToken!.isCancelled, isTrue);
    change(() => left = true);
    await _frames(tester);
    expect(calls, hasLength(2));
    calls.last.complete(403);
    await _frames(tester);
    expect(find.byType(Image), findsNothing);
    expect(find.text('ليس لديك صلاحية لتنفيذ هذه العملية.'), findsOneWidget);
    expect(tester.takeException(), isNull);
    await tester.pumpWidget(const SizedBox());
  });

  testWidgets(
      'closing the last pending document cancels and ignores its late response',
      (tester) async {
    final calls = <_PendingDocument>[];
    final container = await _scope(_pendingApi(calls));
    await tester.pumpWidget(_viewer(container));
    await _frames(tester);
    expect(calls, hasLength(1));
    await tester.pumpWidget(const SizedBox());
    await _frames(tester);
    expect(calls.first.request.cancelToken!.isCancelled, isTrue);
    await tester.pumpWidget(_viewer(container));
    await _frames(tester);
    expect(calls, hasLength(2));
    calls.first.complete();
    await _frames(tester);
    expect(find.byType(Image), findsNothing);
    calls.last.complete();
    await _frames(tester);
    expect(find.byType(Image), findsOneWidget);
    expect(tester.takeException(), isNull);
    await tester.pumpWidget(const SizedBox());
  });

  for (final nextActor in [31, 32]) {
    testWidgets(
        'a new session for actor $nextActor rejects the old pending document',
        (tester) async {
      final calls = <_PendingDocument>[];
      final credentials = _Credentials();
      final container =
          await _scope(_pendingApi(calls), credentials: credentials);
      await tester.pumpWidget(_viewer(container));
      await _frames(tester);
      expect(calls, hasLength(1));
      credentials.token = 'synthetic-new-session';
      Stage6SecureSessionStore.instance.beginSessionChange();
      (container.read(authControllerProvider.notifier) as _Actor)
          .replace(nextActor);
      await _frames(tester);
      expect(calls, hasLength(2));
      expect(calls.first.request.cancelToken!.isCancelled, isTrue);
      expect(calls.first.request.headers['Authorization'],
          'Bearer synthetic-document-only');
      expect(calls.last.request.headers['Authorization'],
          'Bearer synthetic-new-session');
      calls.first.complete();
      await _frames(tester);
      expect(find.byType(Image), findsNothing);
      calls.last.complete(403);
      await _frames(tester);
      expect(find.byType(Image), findsNothing);
      expect(find.text('ليس لديك صلاحية لتنفيذ هذه العملية.'), findsOneWidget);
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox());
    });
  }

  for (final loaded in [false, true]) {
    testWidgets(
        'logout removes a ${loaded ? 'loaded' : 'pending'} document without a guest request',
        (tester) async {
      final calls = <_PendingDocument>[];
      final container = await _scope(_pendingApi(calls));
      await tester.pumpWidget(_viewer(container));
      await _frames(tester);
      if (loaded) {
        calls.single.complete();
        await _frames(tester);
        expect(find.byType(Image), findsOneWidget);
      }
      Stage6SecureSessionStore.instance.beginSessionChange();
      (container.read(authControllerProvider.notifier) as _Actor).replace(null);
      await _frames(tester);
      expect(calls.single.request.cancelToken!.isCancelled, isTrue);
      calls.single.complete();
      await _frames(tester);
      expect(calls, hasLength(1));
      expect(find.byType(Image), findsNothing);
      expect(find.text('سجّل الدخول لعرض الصورة.'), findsOneWidget);
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox());
    });
  }
}
