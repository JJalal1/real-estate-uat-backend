import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:real_estate_mobile/core/local/stage6_secure_session_store.dart';
import 'package:real_estate_mobile/core/network/api_client.dart';
import 'package:real_estate_mobile/core/theme/app_theme.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/support/presentation/support_staff_messages.dart';
import 'package:real_estate_mobile/features/support/presentation/support_customer_chat_screen.dart';
import 'package:real_estate_mobile/features/support/presentation/support_tasks_screen.dart';

const _casePath = '/admin/support/cases/20';
const _taskPath = '/support/workspace/tasks/10';

AuthUser _agent(int id) => AuthUser.fromJson({
      'id': id,
      'name': 'موظف تجريبي',
      'roles': ['support_agent'],
      'account_status': 'active',
      'permissions': ['support.handle_reports'],
    });

class _Auth extends AuthController {
  @override
  Future<AuthUser?> build() async => _agent(6);

  void changeActor(int id) => state = AsyncData(_agent(id));
}

class _Credentials implements AuthRepository {
  @override
  Future<Options> requiredAuthOptions() async =>
      Options(headers: {'Authorization': 'Bearer test-only'});

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      throw UnimplementedError('$invocation');
}

const _task = <String, dynamic>{
  'id': 10,
  'source_type': 'support_ticket',
  'source_id': 20,
  'status': 'in_progress',
  'subject': 'محادثة اختبار',
  'requester_name': 'صاحب المحادثة',
  'is_mine': true,
  'can_claim': false,
};

Map<String, dynamic> _message(int id, String body,
        {String role = 'requester'}) =>
    {'id': id, 'body': body, 'actor_role': role, 'actor_name': role,
      'actor_user_id': role == 'agent' ? 6 : 9};

Map<String, dynamic> _case(List<Map<String, dynamic>> messages) => {
      'data': {
        'id': 20,
        'kind': 'support_ticket',
        'channel': 'human',
        'reference': 'SUP-TEST',
        'subject': 'محادثة اختبار',
        'status': 'in_progress',
        'messages': messages,
      }
    };

class _Wire {
  _Wire(this.reply) {
    dio.interceptors
        .add(InterceptorsWrapper(onRequest: (request, handler) async {
      requests.add(request);
      try {
        final response = switch (request.path) {
          '/admin/workspace/staff-contacts' ||
          '/admin/workspace/staff-messages' =>
            respond(request, {'data': []}),
          '/admin/workspace/tasks/10' => respond(request, {'data': _task}),
          '/admin/workspace/tasks' ||
          '/admin/workspace/support-messages' =>
            respond(request, {
              'data': [_task],
              'meta': {'current_page': 1, 'last_page': 1, 'total': 1},
            }),
          _ => await reply(request),
        };
        final status = response.statusCode!;
        if (request.validateStatus(status)) {
          handler.resolve(response);
        } else {
          handler.reject(DioException.badResponse(
            statusCode: status,
            requestOptions: request,
            response: response,
          ));
        }
      } catch (error, stackTrace) {
        handler.reject(DioException(
          requestOptions: request,
          error: error,
          stackTrace: stackTrace,
        ));
      }
    }));
  }

  final Future<Response<Map<String, dynamic>>> Function(RequestOptions) reply;
  final dio = Dio(BaseOptions(baseUrl: 'https://support.invalid/api'));
  final requests = <RequestOptions>[];

  List<RequestOptions> get reads =>
      requests.where((r) => r.path == _casePath).toList();

  static Response<Map<String, dynamic>> respond(
    RequestOptions request,
    Map<String, dynamic>? data, {
    int status = 200,
    String? tag,
  }) =>
      Response(
        requestOptions: request,
        statusCode: status,
        data: data,
        headers: Headers.fromMap({
          if (tag != null) 'etag': [tag],
        }),
      );
}

Future<ProviderContainer> _open(WidgetTester tester, _Wire wire,
    {bool fromInbox = false, bool expectAppeal = false}) async {
  tester.view.physicalSize = const Size(390, 800);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);
  final container = ProviderContainer(overrides: [
    authControllerProvider.overrideWith(_Auth.new),
    authRepositoryProvider.overrideWithValue(_Credentials()),
    dioProvider.overrideWithValue(wire.dio),
  ]);
  await container.read(authControllerProvider.future);
  final router = GoRouter(routes: [
    GoRoute(
      path: '/',
      builder: (_, __) => fromInbox
          ? const SupportMessagesScreen()
          : const SupportTasksScreen(),
    ),
    GoRoute(
      path: _taskPath,
      builder: (_, __) =>
          const SupportTasksScreen(initialTaskId: 10, actingAsAgent: true),
    ),
  ]);
  addTearDown(() {
    router.dispose();
    container.dispose();
    wire.dio.close(force: true);
  });
  await tester.pumpWidget(UncontrolledProviderScope(
    container: container,
    child: MaterialApp.router(theme: AppTheme.light, routerConfig: router),
  ));
  await tester.pumpAndSettle();
  await tester.tap(fromInbox ? find.text('صاحب المحادثة') : find.text('فتح'));
  await tester.pumpAndSettle();
  expect(find.byType(SupportCustomerChatScreen),
      expectAppeal ? findsNothing : findsOneWidget);
  expect(find.byType(Dialog), expectAppeal ? findsOneWidget : findsNothing);
  return container;
}

Future<void> _advancePoll(WidgetTester tester) async {
  await tester.pump(const Duration(seconds: 8));
  await tester.pump(const Duration(milliseconds: 100));
}

void main() {
  testWidgets('a staff appeal opens the decision panel and lazily reads one message', (tester) async {
    const evidencePath = '/admin/messages/reports/7/content';
    final wire = _Wire((request) async {
      if (request.path == evidencePath) {
        expect(request.queryParameters, {'purpose': 'report_review', 'appeal_case_id': 20});
        return _Wire.respond(request, {
          'data': {
            'evidence': {'mode': 'message', 'message_id': 81},
            'messages': [{'id': 81, 'body': 'رسالة الاعتراض الاصطناعية'}],
          },
        });
      }
      expect(request.path, _casePath);
      final data = _case([])['data'] as Map<String, dynamic>;
      return _Wire.respond(request, {
        'data': {
          ...data,
          'target_type': 'moderation_appeal',
          'target_preview': {'private_message': {'conversation_report_id': 7, 'appeal_case_id': 20}},
        },
      }, tag: '"private-appeal"');
    });
    await _open(tester, wire, expectAppeal: true);
    expect(find.text('أبقِ القرار'), findsOneWidget);
    expect(find.text('ارفع الإجراء'), findsOneWidget);
    expect(find.text('رسالة الاعتراض الاصطناعية'), findsNothing);
    expect(wire.requests.where((request) => request.path == evidencePath), isEmpty);
    await tester.tap(find.text('اعرض الرسالة محل الاعتراض'));
    await tester.pumpAndSettle();
    expect(find.text('رسالة الاعتراض الاصطناعية'), findsOneWidget);
    expect(wire.requests.where((request) => request.path == evidencePath), hasLength(1));
    await tester.pumpWidget(const SizedBox.shrink());
  });

  testWidgets(
      'the staff inbox opens a conditional conversation and preserves scroll',
      (tester) async {
    var reads = 0;
    final messages =
        List.generate(18, (i) => _message(i + 1, 'رسالة سابقة رقم ${i + 1}'));
    final wire = _Wire((request) async {
      expect(request.path, _casePath);
      switch (++reads) {
        case 1:
          expect(request.headers['If-None-Match'], isNull);
          return _Wire.respond(request, _case(messages), tag: '"first"');
        case 2:
          expect(request.headers['If-None-Match'], '"first"');
          return _Wire.respond(request, null, status: 304);
        case 3:
          expect(request.headers['If-None-Match'], '"first"');
          messages.add(_message(19, 'رسالة وصلت أثناء عرض آخر المحادثة'));
          return _Wire.respond(request, _case(messages), tag: '"second"');
        default:
          expect(request.headers['If-None-Match'], '"second"');
          messages.add(_message(20, 'رسالة وصلت أثناء قراءة سجل سابق'));
          return _Wire.respond(request, _case(messages), tag: '"third"');
      }
    });
    await _open(tester, wire, fromInbox: true);

    final list = find.descendant(
      of: find.byType(SupportCustomerChatScreen),
      matching: find.byType(ListView),
    );
    final viewport = find.descendant(of: list, matching: find.byType(Scrollable));
    final scroll = tester.state<ScrollableState>(viewport).position;
    expect(scroll.pixels, 0);
    await _advancePoll(tester);
    expect(scroll.pixels, 0);
    expect(wire.reads, hasLength(2));

    await _advancePoll(tester);
    expect(wire.reads, hasLength(3));
    expect(scroll.pixels, 0);
    expect(find.text('رسالة وصلت أثناء عرض آخر المحادثة'), findsOneWidget);

    scroll.jumpTo(scroll.maxScrollExtent);
    await tester.pump();
    final readingPosition = scroll.pixels;
    await _advancePoll(tester);
    expect(scroll.pixels, closeTo(readingPosition, 1.5));
    expect(wire.reads, hasLength(4));
    Navigator.of(tester.element(find.byType(SupportCustomerChatScreen))).pop();
    await tester.pumpAndSettle();
    await _advancePoll(tester);
    expect(wire.reads, hasLength(4));
  });

  testWidgets('reply retries preserve the draft and reject an older refresh',
      (tester) async {
    final stale = Completer<void>();
    final initial = _message(1, 'رسالة افتتاحية');
    var replies = 0;
    var reads = 0;
    final wire = _Wire((request) async {
      if (request.path == '$_casePath/reply') {
        expect(request.data['body'], 'رد كتبه الموظف');
        if (++replies == 1) return _Wire.respond(request, null, status: 503);
        return _Wire.respond(
            request,
            _case([
              initial,
              _message(3, 'رد كتبه الموظف', role: 'agent'),
            ]));
      }
      expect(request.path, _casePath);
      if (++reads == 1) {
        return _Wire.respond(request, _case([initial]), tag: '"first"');
      }
      await stale.future;
      return _Wire.respond(
          request, _case([initial, _message(2, 'رسالة قراءة قديمة')]),
          tag: '"stale"');
    });
    await _open(tester, wire);
    await _advancePoll(tester);
    await _advancePoll(tester);
    expect(wire.reads, hasLength(2));

    const sendKey = ValueKey('staff-customer-chat-send');
    await tester.enterText(find.byType(TextField), 'رد كتبه الموظف');
    await tester.tap(find.byKey(sendKey));
    await tester.pumpAndSettle();
    expect(find.text('رد كتبه الموظف'), findsOneWidget);
    await tester.tap(find.byKey(sendKey));
    await tester.pumpAndSettle();
    expect(replies, 2);
    final attempts = wire.requests
        .where((request) => request.path == '$_casePath/reply').toList();
    expect(attempts.first.data['client_key'], attempts.last.data['client_key']);
    expect(find.text('رد كتبه الموظف'), findsOneWidget);
    expect(find.byType(SupportCustomerChatScreen), findsOneWidget);

    stale.complete();
    await tester.pumpAndSettle();
    expect(find.text('رسالة قراءة قديمة'), findsNothing);
    expect(find.text('رد كتبه الموظف'), findsOneWidget);
  });

  testWidgets(
      'refresh retry preserves temporary content and clears revoked access',
      (tester) async {
    final late = Completer<void>();
    var reads = 0;
    final wire = _Wire((request) async {
      expect(request.path, _casePath);
      switch (++reads) {
        case 1:
          return _Wire.respond(request, _case([_message(1, 'المحادثة الخاصة')]),
              tag: '"first"');
        case 2:
          return _Wire.respond(request, null, status: 503);
        case 3:
          return _Wire.respond(request, null, status: 403);
        case 4:
          expect(request.headers['If-None-Match'], isNull);
          return _Wire.respond(request, _case([_message(2, 'السجل المصرح به')]),
              tag: '"fresh"');
        default:
          await late.future;
          return _Wire.respond(
              request, _case([_message(3, 'استجابة الحساب السابق')]),
              tag: '"late"');
      }
    });
    final container = await _open(tester, wire);
    await _advancePoll(tester);
    expect(find.text('المحادثة الخاصة'), findsOneWidget);
    await tester.tap(find.text('إعادة المحاولة'));
    await tester.pumpAndSettle();
    expect(find.text('المحادثة الخاصة'), findsNothing);
    expect(find.text('تعذّر تحديث المحادثة'), findsOneWidget);
    await _advancePoll(tester);
    expect(wire.reads, hasLength(3));

    await tester.tap(find.text('إعادة المحاولة'));
    await tester.pumpAndSettle();
    expect(find.text('السجل المصرح به'), findsOneWidget);

    await _advancePoll(tester);
    expect(wire.reads, hasLength(5));
    Stage6SecureSessionStore.instance.beginSessionChange();
    (container.read(authControllerProvider.notifier) as _Auth).changeActor(6);
    late.complete();
    await tester.pumpAndSettle();
    expect(find.text('السجل المصرح به'), findsNothing);
    expect(find.text('استجابة الحساب السابق'), findsNothing);
    expect(find.text('تغيّر الحساب'), findsOneWidget);
    await _advancePoll(tester);
    expect(wire.reads, hasLength(5));
  });
}
