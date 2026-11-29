import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:real_estate_mobile/core/local/stage6_secure_session_store.dart';
import 'package:real_estate_mobile/core/network/api_client.dart';
import 'package:real_estate_mobile/core/offline/offline_store.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/support/presentation/support_center_screen.dart';
import 'package:real_estate_mobile/features/support/presentation/support_help_screen.dart';

class _Auth extends AuthController {
  @override
  Future<AuthUser?> build() async => AuthUser.fromJson({
        'id': 6,
        'name': 'حساب الاختبار',
        'account_status': 'active',
      });
}

class _Credentials implements AuthRepository {
  @override
  Future<Options> requiredAuthOptions() async => Options();

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      throw UnimplementedError('$invocation');
}

class _Drafts extends OfflineStore {
  final rows = <String, Map<String, dynamic>>{};
  Completer<void>? pauseWrite;

  @override
  Future<Map<String, dynamic>?> read(String space, String identity,
          {bool private = false, bool strict = false}) async =>
      rows[identity];

  @override
  Future<void> write(String space, String identity, Map<String, dynamic> data,
      {bool private = false, bool Function()? current}) async {
    await pauseWrite?.future;
    if (current?.call() != false) rows[identity] = data;
  }

  @override
  Future<void> forget(String space, String identity) async {
    rows.remove(identity);
  }
}

Map<String, dynamic> _conversation(int id, String subject, String body) => {
      'id': id,
      'reference': 'CHAT-$id',
      'kind': 'support_ticket',
      'channel': 'human',
      'subject': subject,
      'status': 'open',
      'messages': [
        {'id': id, 'actor_role': 'requester', 'body': body},
      ],
    };

class _SupportApi {
  _SupportApi() {
    dio.interceptors.add(InterceptorsWrapper(onRequest: (request, handler) {
      requests.add(request);
      if (request.path == '/support/cases/42/messages') {
        handler.reject(DioException(
            requestOptions: request, type: DioExceptionType.connectionError));
        return;
      }
      final data = request.data as Map?;
      final response = switch ((request.method, request.path)) {
        ('GET', '/support/cases/mine') => {
            'data': conversations.values.toList(),
            'meta': {
              'current_page': 1,
              'last_page': 1,
              'total': conversations.length,
            },
          },
        ('GET', '/support/cases/41') => {'data': conversations[41]},
        ('GET', '/support/cases/42') => {'data': conversations[42]},
        ('POST', '/support/interactions') => {
            'data': conversations[42] =
                _conversation(42, 'المحادثة الجديدة', data!['body'] as String),
          },
        ('POST', '/support/cases/41/messages') => {
            'data':
                _conversation(41, 'المحادثة السابقة', data!['body'] as String),
          },
        _ => throw StateError('${request.method} ${request.path}'),
      };
      handler.resolve(Response<Map<String, dynamic>>(
          requestOptions: request, statusCode: 200, data: response));
    }));
  }

  final dio = Dio(BaseOptions(baseUrl: 'https://support-test.invalid/api'));
  final requests = <RequestOptions>[];
  final conversations = {
    41: _conversation(41, 'المحادثة السابقة', 'سجل رسائل المحادثة السابقة'),
  };

  Iterable<RequestOptions> get sends =>
      requests.where((r) => r.method == 'POST');
}

Future<void> _openSupport(
    WidgetTester tester, _SupportApi api, _Drafts drafts) async {
  final router = GoRouter(initialLocation: '/support', routes: [
    GoRoute(
        path: '/support',
        builder: (_, state) => state.uri.queryParameters['view'] == 'cases'
            ? const SupportCenterScreen()
            : const SupportHelpScreen()),
  ]);
  final container = ProviderContainer(overrides: [
    authControllerProvider.overrideWith(_Auth.new),
    authRepositoryProvider.overrideWithValue(_Credentials()),
    dioProvider.overrideWithValue(api.dio),
    offlineStoreProvider.overrideWithValue(drafts),
  ]);
  addTearDown(() {
    router.dispose();
    container.dispose();
    api.dio.close();
  });
  await container.read(authControllerProvider.future);
  await tester.pumpWidget(UncontrolledProviderScope(
    container: container,
    child: MaterialApp.router(routerConfig: router),
  ));
  await tester.tap(find.text('تحدّث مع موظف الدعم'));
  await tester.pumpAndSettle();
}

Future<void> _tap(WidgetTester tester, Finder target) async {
  await tester.tap(target);
  await tester.pumpAndSettle();
}

Future<void> _send(WidgetTester tester, String body) async {
  await tester.enterText(find.byType(TextField), body);
  await _tap(tester, find.byTooltip('إرسال'));
}

void main() {
  testWidgets('support history resumes its thread and new chat starts on send',
      (tester) async {
    final api = _SupportApi();
    await _openSupport(tester, api, _Drafts());

    expect(api.sends, isEmpty);
    await _tap(tester, find.text('المحادثة السابقة'));
    expect(find.text('سجل رسائل المحادثة السابقة'), findsOneWidget);
    expect(api.sends, isEmpty);
    await _send(tester, 'رسالة متابعة');
    expect(api.sends.single.path, '/support/cases/41/messages');
    await _tap(tester, find.byTooltip('Back'));

    await _tap(tester, find.text('محادثة جديدة'));
    await tester.enterText(find.byType(TextField), 'مسودة أُغلقت قبل الإرسال');
    await _tap(tester, find.byTooltip('Back'));
    expect(api.sends, hasLength(1));

    await _tap(tester, find.text('محادثة جديدة'));
    expect(api.sends, hasLength(1));
    await _send(tester, 'أول رسالة للمحادثة الجديدة');
    expect(api.sends, hasLength(2));
    expect(api.sends.last.path, '/support/interactions');
    expect(api.sends.last.data, containsPair('channel', 'human'));
    expect(find.text('أول رسالة للمحادثة الجديدة'), findsOneWidget);
    await _tap(tester, find.byTooltip('Back'));
    expect(find.text('المحادثة الجديدة'), findsOneWidget);
  });

  testWidgets('an unsent reply stays with the conversation created on screen',
      (tester) async {
    final api = _SupportApi();
    final drafts = _Drafts();
    await _openSupport(tester, api, drafts);
    await _tap(tester, find.text('محادثة جديدة'));
    await _send(tester, 'أول رسالة');
    await _send(tester, 'ردّ في المحادثة الحالية');
    expect(api.sends.last.path, '/support/cases/42/messages');
    expect(drafts.rows.keys, ['support:6:42']);
    await _tap(tester, find.byTooltip('Back'));

    await _tap(tester, find.text('محادثة جديدة'));
    expect(find.text('ردّ في المحادثة الحالية'), findsNothing);
    await _tap(tester, find.byTooltip('Back'));
    await _tap(tester, find.text('المحادثة الجديدة'));
    expect(find.text('ردّ في المحادثة الحالية'), findsOneWidget);
    expect(api.sends, hasLength(2));
  });

  testWidgets('a pending first send cannot use a replacement session',
      (tester) async {
    final api = _SupportApi();
    final drafts = _Drafts()..pauseWrite = Completer<void>();
    await _openSupport(tester, api, drafts);
    await _tap(tester, find.text('محادثة جديدة'));
    await _send(tester, 'رسالة من الجلسة السابقة');
    Stage6SecureSessionStore.instance.beginSessionChange();
    drafts.pauseWrite!.complete();
    await tester.pumpAndSettle();
    expect(drafts.rows, isEmpty);
    expect(api.sends, isEmpty);
  });
}
