import 'dart:async';
import 'dart:ui' as ui;

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:real_estate_mobile/core/network/api_client.dart';
import 'package:real_estate_mobile/core/theme/app_theme.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/router/app_router.dart';

class _Auth extends AuthController {
  _Auth(this.broker);

  final bool broker;

  AuthUser _user(int id) => AuthUser.fromJson({
        'id': id,
        'name': 'صاحب الحساب',
        'account_status': 'active',
        'phone_verified_at': '2026-11-29T00:00:00Z',
        'broker_enrolled': broker,
      });

  @override
  Future<AuthUser?> build() async => _user(7);

  void changeAccount() => state = AsyncData(_user(8));
}

class _Credentials extends Fake implements AuthRepository {
  @override
  Future<Options> requiredAuthOptions() async =>
      Options(headers: {'Authorization': 'Bearer synthetic'});

  @override
  Future<Options> optionalAuthOptions() => requiredAuthOptions();
}

class _ChatApi {
  _ChatApi({this.publicAdvertiser = false}) {
    dio.interceptors
        .add(InterceptorsWrapper(onRequest: (request, handler) async {
      requests.add(request);
      final body = switch (request.path) {
        '/messages/threads' => _page([_thread]),
        '/broker/customers' => _page([
            {
              'thread_id': 71,
              'customer_id': 302,
              'customer_name': 'اسم المرسل',
              'last_message_preview': 'رسالة اختبار',
              if (publicAdvertiser) 'customer_avatar_url': _photo,
            }
          ]),
        '/messages/threads/71' => {
            'data': {'thread': _thread, 'messages': []}
          },
        '/messages/threads/71/profile' => {
            'data': await (holdProfile?.future ??
                Future.value({
                  ..._profile,
                  if (publicAdvertiser) ...{
                    'account_type': 'office',
                    'photo_url': _photo,
                  },
                })),
            'meta': {'has_public_advertiser_profile': publicAdvertiser},
          },
        '/messages/threads/71/typing' => {
            'data': {'other_typing': false, 'last_message_id': null}
          },
        _ => _page([]),
      };
      handler.resolve(Response<Map<String, dynamic>>(
        requestOptions: request,
        statusCode: 200,
        data: body,
      ));
    }));
  }

  final dio = Dio(BaseOptions(baseUrl: 'https://synthetic.invalid/api'));
  final bool publicAdvertiser;
  final requests = <RequestOptions>[];
  Completer<Map<String, dynamic>>? holdProfile;

  static const _photo = 'https://synthetic.invalid/portrait.jpg';
  Map<String, dynamic> get _thread => {
        'id': 71,
        'other_user': {
          'id': 302,
          'name': 'اسم المرسل',
          if (publicAdvertiser) 'avatar_url': _photo
        },
        'last_message_preview': 'رسالة اختبار',
        'can_send': true,
      };
  static const _profile = {
    'id': 302,
    'name': 'صاحب الملف العام',
    'account_type': 'individual',
    'bio': 'نبذة الطرف الآخر',
  };

  static Map<String, dynamic> _page(List<Map<String, dynamic>> rows) => {
        'data': rows,
        'meta': {'current_page': 1, 'last_page': 1, 'total': rows.length},
      };
}

Future<(ProviderContainer, GoRouter)> _openInbox(
  WidgetTester tester,
  _ChatApi api, {
  bool broker = false,
}) async {
  final container = ProviderContainer(overrides: [
    authControllerProvider.overrideWith(() => _Auth(broker)),
    authRepositoryProvider.overrideWithValue(_Credentials()),
    dioProvider.overrideWithValue(api.dio),
  ]);
  addTearDown(() {
    container.dispose();
    api.dio.close(force: true);
  });
  await container.read(authControllerProvider.future);
  final router = container.read(appRouterProvider)..go('/messages');
  await tester.pumpWidget(UncontrolledProviderScope(
    container: container,
    child: MaterialApp.router(theme: AppTheme.light, routerConfig: router),
  ));
  await tester.pumpAndSettle();
  return (container, router);
}

Future<void> _prepareAvatarPhoto(WidgetTester tester) async {
  final image = await tester.runAsync(() async {
    final recorder = ui.PictureRecorder();
    Canvas(recorder).drawColor(Colors.teal, BlendMode.src);
    final picture = recorder.endRecording();
    try {
      return await picture.toImage(1, 1);
    } finally {
      picture.dispose();
    }
  });
  const provider = NetworkImage(_ChatApi._photo);
  PaintingBinding.instance.imageCache.putIfAbsent(
    provider,
    () => OneFrameImageStreamCompleter(Future.value(ImageInfo(image: image!))),
  );
  addTearDown(provider.evict);
}

void main() {
  for (final broker in [false, true]) {
    testWidgets(
        'inbox avatar opens the counterpart, row opens chat (broker=$broker)',
        (tester) async {
      if (broker) await _prepareAvatarPhoto(tester);
      final api = _ChatApi(publicAdvertiser: broker);
      final (_, router) = await _openInbox(tester, api, broker: broker);

      final avatar = find.byKey(const ValueKey('message-profile-71'));
      if (broker) {
        final image = tester.widget<Image>(
          find.descendant(of: avatar, matching: find.byType(Image)),
        );
        expect((image.image as NetworkImage).url, _ChatApi._photo);
      }
      await tester.tap(avatar);
      await tester.pumpAndSettle();
      expect(find.text('صاحب الملف العام'), findsOneWidget);
      expect(find.text('نبذة الطرف الآخر'), findsOneWidget);
      expect(
          api.requests.any((r) => r.path == '/messages/threads/71'), isFalse);
      final profile =
          api.requests.singleWhere((r) => r.path.endsWith('/profile'));
      expect(profile.path, '/messages/threads/71/profile');
      expect(profile.headers['Authorization'], 'Bearer synthetic');
      if (broker) {
        expect(find.text('مكتب عقاري'), findsOneWidget);
        expect(find.text('إبلاغ عن المعلن'), findsNothing);
        await tester.tap(find.byTooltip('خيارات الملف العام'));
        await tester.pumpAndSettle();
        await tester.tap(find.text('إبلاغ عن المعلن'));
        await tester.pumpAndSettle();
        expect(find.text('بلاغ عن معلن'), findsOneWidget);
        expect(find.descendant(
          of: find.byType(AlertDialog),
          matching: find.text('صاحب الملف العام'),
        ), findsOneWidget);
        await tester.tap(find.text('إلغاء'));
        await tester.pumpAndSettle();
        expect(
            api.requests
                .singleWhere((r) => r.path == '/properties')
                .queryParameters['advertiser_id'],
            302);
      } else {
        expect(api.requests.any((r) => r.path == '/properties'), isFalse);
        expect(find.text('العقارات النشطة'), findsNothing);
        expect(find.text('إبلاغ عن المعلن'), findsNothing);
        expect(find.byTooltip('خيارات الملف العام'), findsNothing);
      }

      router.pop();
      await tester.pumpAndSettle();
      await tester.tap(find.text('رسالة اختبار'));
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('conversation-profile-header')),
          findsOneWidget);
      expect(api.requests.any((r) => r.path == '/messages/threads/71'), isTrue);
      expect(find.text('صاحب الملف العام'), findsNothing);
    });
  }

  testWidgets(
      'conversation profile opens by name and avatar and preserves the composer on return',
      (tester) async {
    final api = _ChatApi();
    final (_, router) = await _openInbox(tester, api);
    await tester.tap(find.text('رسالة اختبار'));
    await tester.pumpAndSettle();
    final header = find.byKey(const ValueKey('conversation-profile-header'));
    final composer = find.byType(TextField);
    await tester.enterText(composer, 'مسودة الرسالة');

    final name = find.descendant(of: header, matching: find.text('اسم المرسل'));
    await tester.tap(name);
    await tester.pumpAndSettle();
    expect(find.text('صاحب الملف العام'), findsOneWidget);
    router.pop();
    await tester.pumpAndSettle();
    expect(
        tester.widget<TextField>(composer).controller?.text, 'مسودة الرسالة');

    final avatar = find.descendant(
        of: header, matching: find.byIcon(Icons.person_rounded));
    await tester.tap(avatar);
    await tester.pumpAndSettle();
    expect(find.text('صاحب الملف العام'), findsOneWidget);
  });

  testWidgets(
      'a late participant profile is discarded after the account changes',
      (tester) async {
    final api = _ChatApi()..holdProfile = Completer();
    final (container, _) = await _openInbox(tester, api);
    await tester.tap(find.byKey(const ValueKey('message-profile-71')));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 350));
    expect(api.requests.any((r) => r.path.endsWith('/profile')), isTrue);

    (container.read(authControllerProvider.notifier) as _Auth).changeAccount();
    await tester.pump();
    api.holdProfile!.complete(_ChatApi._profile);
    await tester.pumpAndSettle();
    expect(find.text('تغيّر الحساب'), findsOneWidget);
    expect(find.text('صاحب الملف العام'), findsNothing);
    expect(api.requests.any((r) => r.path == '/properties'), isFalse);
  });
}
