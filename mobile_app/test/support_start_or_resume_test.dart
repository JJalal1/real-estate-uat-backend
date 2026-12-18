import 'dart:async';
import 'dart:io';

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
import 'package:real_estate_mobile/features/support/data/support_repository.dart';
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
  _SupportApi({FutureOr<Map<String, dynamic>?> Function(RequestOptions)? respond}) {
    dio.interceptors.add(InterceptorsWrapper(onRequest: (request, handler) async {
      requests.add(request);
      if (respond != null) {
        try {
          final custom = await respond(request);
          if (custom != null) {
            handler.resolve(Response<Map<String, dynamic>>(
                requestOptions: request, statusCode: 200, data: custom));
            return;
          }
        } on DioException catch (error) {
          handler.reject(error);
          return;
        }
      }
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
        ('GET', '/support/cases/51') => {'data': conversations[51]},
        ('GET', '/support/listing-decisions/91') => {
            'data': {
              'title': 'منزل للبيع',
              'status': 'returned_for_correction',
              'reason': 'أضف صورة حديثة للواجهة.',
              'can_request_review': true,
              'support_case_id': conversations.containsKey(51) ? 51 : null,
            },
          },
        ('POST', '/support/interactions') => {
            'data': conversations[42] =
                _conversation(42, 'المحادثة الجديدة', data!['body'] as String),
          },
        ('POST', '/support/listing-decisions/91/review') => {
            'data': conversations[51] = {
              ..._conversation(51, 'مراجعة قرار إعلان', data!['body'] as String),
              'target_type': 'listing',
              'target_id': 91,
            },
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
    WidgetTester tester, _SupportApi api, _Drafts drafts, {
    String initialLocation = '/support?view=cases',
}) async {
  final router = GoRouter(initialLocation: initialLocation, routes: [
    GoRoute(
        path: '/support',
        builder: (_, state) {
          final caseId = int.tryParse(state.uri.queryParameters['case'] ?? '');
          if (caseId != null) return SupportHelpConversationScreen(caseId: caseId);
          return state.uri.queryParameters['view'] == 'cases'
              ? const SupportCenterScreen()
              : const SupportHelpScreen();
        }),
    GoRoute(
        path: '/support/listing-decision/91',
        builder: (_, __) => const SupportDecisionScreen(id: 91)),
    GoRoute(
      path: '/support/moderation/91',
      builder: (_, __) => const SupportDecisionScreen(id: 91, moderation: true),
    ),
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
  await tester.pumpAndSettle();
}

Future<void> _tap(WidgetTester tester, Finder target) async {
  await tester.tap(target);
  await tester.pumpAndSettle();
}

Future<void> _send(WidgetTester tester, String body) async {
  await tester.enterText(find.byType(TextField), body);
  await _tap(tester, find.byTooltip('إرسال الرسالة'));
}

void main() {
  testWidgets('moderation notice shows the exact listing, Yemen time and full reason',
      (tester) async {
    final reason = List.filled(2000, 'س').join();
    final api = _SupportApi(respond: (request) {
      expect(request.path, '/support/moderation/91');
      return {
        'data': {
          'scope': 'listing',
          'property_id': 72,
          'property_title': 'شقة للإيجار في صنعاء',
          'title': 'أُوقف إعلانك مؤقتًا',
          'until': '2026-12-03 18:00',
          'reason': reason,
          'can_request_review': false,
          'lifted': false,
          'expired': false,
        },
      };
    });
    await _openSupport(tester, api, _Drafts(),
        initialLocation: '/support/moderation/91');

    expect(find.text('قرار مركز الدعم'), findsOneWidget);
    expect(find.text('شقة للإيجار في صنعاء'), findsOneWidget);
    expect(find.textContaining('6:00 PM'), findsOneWidget);
    expect(find.textContaining('بتوقيت اليمن'), findsOneWidget);
    expect(find.text(reason), findsOneWidget);
    expect(find.text('تواصل مع الدعم'), findsNothing);
  });

  testWidgets('lifting an account restriction displays its own reason and no deadline',
      (tester) async {
    final api = _SupportApi(respond: (_) => {
          'data': {
            'scope': 'account',
            'title': 'رُفع الإجراء',
            'reason': 'تحقّق الموظف من المستندات.',
            'lifted': true,
            'can_request_review': false,
          },
        });
    await _openSupport(tester, api, _Drafts(),
        initialLocation: '/support/moderation/91');

    expect(find.text('الحساب وإعلاناته'), findsOneWidget);
    expect(find.text('سبب رفع الإجراء'), findsOneWidget);
    expect(find.text('تحقّق الموظف من المستندات.'), findsOneWidget);
    expect(find.text('ينتهي الإيقاف'), findsNothing);
  });

  testWidgets('correction contact opens a linked composer and resumes after send',
      (tester) async {
    final api = _SupportApi();
    await _openSupport(tester, api, _Drafts(),
        initialLocation: '/support/listing-decision/91');
    expect(find.text('المطلوب تصحيحه'), findsOneWidget);
    expect(find.text('تعديل الإعلان'), findsOneWidget);

    await _tap(tester, find.text('تواصل مع الدعم'));
    expect(find.text('إعلان رقم 91'), findsOneWidget);
    expect(api.sends, isEmpty);
    await _tap(tester, find.byTooltip('Back'));
    expect(api.sends, isEmpty);

    await _tap(tester, find.text('تواصل مع الدعم'));
    await _send(tester, 'كيف أغيّر صورة الواجهة؟');
    expect(api.sends.single.path, '/support/listing-decisions/91/review');
    expect(api.sends.single.data, containsPair('body', 'كيف أغيّر صورة الواجهة؟'));
    await _tap(tester, find.byTooltip('Back'));

    await _tap(tester, find.text('تواصل مع الدعم'));
    expect(find.text('كيف أغيّر صورة الواجهة؟'), findsOneWidget);
    expect(api.requests.last.path, '/support/cases/51');
    expect(api.sends, hasLength(1));
  });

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
    expect(find.text('المساعد الذكي'), findsOneWidget);
    await tester.enterText(find.byType(TextField), 'مسودة أُغلقت قبل الإرسال');
    await _tap(tester, find.byTooltip('Back'));
    expect(api.sends, hasLength(1));

    await _tap(tester, find.text('محادثة جديدة'));
    expect(api.sends, hasLength(1));
    await _send(tester, 'أول رسالة للمحادثة الجديدة');
    expect(api.sends, hasLength(2));
    expect(api.sends.last.path, '/support/interactions');
    expect(api.sends.last.data, containsPair('channel', 'assistant'));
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
    final attempted = api.sends.last.data;
    expect(tester.widget<TextField>(find.byType(TextField)).readOnly, isTrue);
    await _tap(tester, find.byTooltip('إرسال الرسالة'));
    expect(api.sends.last.data, attempted);
    await _tap(tester, find.byTooltip('Back'));

    await _tap(tester, find.text('محادثة جديدة'));
    expect(find.text('ردّ في المحادثة الحالية'), findsNothing);
    await _tap(tester, find.byTooltip('Back'));
    await _tap(tester, find.text('المحادثة الجديدة'));
    expect(find.text('ردّ في المحادثة الحالية'), findsOneWidget);
    expect(api.sends, hasLength(3));
  });

  testWidgets('assistant chat shows the message immediately and types after intake',
      (tester) async {
    const body = 'أين أجد إعلاناتي؟';
    const answer = 'افتح تبويب إعلاناتي في أسفل الشاشة.';
    final intake = Completer<Map<String, dynamic>>();
    final reply = Completer<Map<String, dynamic>>();
    final api = _SupportApi(respond: (request) => switch (request.path) {
          '/support/interactions' => intake.future,
          '/support/cases/42/assistant-reply' => reply.future,
          _ => null,
        });
    final drafts = _Drafts()..pauseWrite = Completer<void>();
    await _openSupport(tester, api, drafts);
    await _tap(tester, find.text('محادثة جديدة'));
    await tester.enterText(find.byType(TextField), body);
    await tester.tap(find.byTooltip('إرسال الرسالة'));
    await tester.pump();

    expect(find.text(body), findsOneWidget);
    expect(find.text('جارٍ الإرسال…'), findsOneWidget);
    expect(find.text('المساعد يكتب…'), findsNothing);
    expect(tester.widget<TextField>(find.byType(TextField)).controller!.text, '');
    expect(api.sends, isEmpty);

    drafts.pauseWrite!.complete();
    await tester.pump(const Duration(milliseconds: 100));
    await tester.pump(const Duration(milliseconds: 100));
    expect(api.sends.single.data, containsPair('defer_assistant', true));
    final accepted = {
      ..._conversation(42, 'محادثة المساعد', body),
      'channel': 'assistant',
      'assistant_pending_message_id': 42,
    };
    intake.complete({'data': accepted});
    await tester.pump(const Duration(milliseconds: 100));
    await tester.pump(const Duration(milliseconds: 100));
    expect(find.text(body), findsOneWidget);
    expect(find.text('جارٍ الإرسال…'), findsNothing);
    expect(find.text('المساعد يكتب…'), findsOneWidget);
    expect(api.sends.last.path, '/support/cases/42/assistant-reply');
    expect(api.sends.last.data, {'message_id': 42});
    expect(api.sends.last.receiveTimeout, const Duration(seconds: 45));
    expect(find.text('تواصل مع موظف الدعم'), findsNothing);
    expect(find.text('أوافق على التحويل'), findsNothing);

    reply.complete({
      'data': {
        ...accepted,
        'assistant_pending_message_id': null,
        'messages': [
          {'id': 42, 'actor_role': 'requester', 'body': body},
          {'id': 43, 'actor_role': 'assistant', 'body': answer},
        ],
      },
    });
    await tester.pumpAndSettle();
    expect(find.text(body), findsOneWidget);
    expect(find.text(answer), findsOneWidget);
    expect(find.text('المساعد يكتب…'), findsNothing);
    expect(api.sends, hasLength(2));
  });

  testWidgets('a lost acknowledgement reconciles the message and retries only the reply',
      (tester) async {
    const body = 'لم أجد طريقة تعديل الإعلان';
    const draftId = 'support:6:41';
    var replyAttempts = 0;
    var apiCase = {
      ..._conversation(41, 'محادثة المساعد', 'سجل رسائل المحادثة السابقة'),
      'channel': 'assistant',
    };
    final api = _SupportApi(respond: (request) {
      switch (request.path) {
        case '/support/cases/41/messages':
          final requestData = request.data as Map;
          apiCase = {
            ..._conversation(41, 'محادثة المساعد', body),
            'channel': 'assistant',
            'assistant_pending_message_id': 42,
            'messages': [
              {
                'id': 42,
                'actor_role': 'requester',
                'body': body,
                'client_key': requestData['client_key'],
              },
            ],
          };
          throw DioException(
              requestOptions: request,
              type: DioExceptionType.connectionError);
        case '/support/cases/41':
          return {'data': apiCase};
        case '/support/cases/41/assistant-reply':
          if (replyAttempts++ == 0) {
            throw DioException(
                requestOptions: request,
                type: DioExceptionType.connectionError);
          }
          return {
            'data': {
              ...apiCase,
              'assistant_pending_message_id': null,
              'messages': [
                ...(apiCase['messages'] as List),
                {'id': 43, 'actor_role': 'assistant', 'body': 'افتح إعلاناتي.'},
              ],
            },
          };
      }
      return null;
    });
    final drafts = _Drafts();
    await _openSupport(tester, api, drafts, initialLocation: '/support?case=41');
    await _send(tester, body);
    expect(drafts.rows.containsKey(draftId), isTrue);
    expect(api.sends, hasLength(1));
    expect(api.sends.single.data, containsPair('defer_assistant', true));

    await tester.pump(const Duration(seconds: 5));
    await tester.pumpAndSettle();
    expect(drafts.rows.containsKey(draftId), isFalse);
    expect(find.text(body), findsOneWidget);
    expect(find.text('إعادة محاولة رد المساعد'), findsOneWidget);

    await _tap(tester, find.text('إعادة محاولة رد المساعد'));
    expect(find.text('افتح إعلاناتي.'), findsOneWidget);
    expect(find.text(body), findsOneWidget);
    expect(
      api.sends.map((request) => request.path),
      [
        '/support/cases/41/messages',
        '/support/cases/41/assistant-reply',
        '/support/cases/41/assistant-reply',
      ],
    );
    expect(api.sends.last.data, {'message_id': 42});
  });

  testWidgets('consent queues the same support case and it resumes after claim',
      (tester) async {
    const firstQuestion = 'أحتاج مساعدة في الإعلان';
    const offerText = 'تحتاج المشكلة إلى مراجعة عاجلة. هل ترغب في التحويل؟';
    const followup = 'جرّبت الخطوات وما زالت المشكلة مستمرة';
    const waitingReply = 'أضيف توضيحًا وأنا بانتظار الموظف';
    final offered = {
      ..._conversation(42, 'محادثة الدعم', firstQuestion),
      'channel': 'assistant',
      'reason_code': 'other',
      'assistant_handoff_state': 'offered',
      'assistant_handoff_offer_message_id': 43,
      'messages': [
        {'id': 42, 'actor_role': 'requester', 'body': firstQuestion},
        {'id': 43, 'actor_role': 'assistant', 'body': offerText},
      ],
    };
    final secondOffer = {
      ...offered,
      'assistant_handoff_offer_message_id': 45,
      'messages': [
        ...(offered['messages'] as List),
        {'id': 44, 'actor_role': 'requester', 'body': followup},
        {'id': 45, 'actor_role': 'assistant', 'body': 'هل ترغب الآن في التحويل؟'},
      ],
    };
    final waiting = {
      ...secondOffer,
      'channel': 'human',
      'assistant_handoff_state': 'waiting',
      'assistant_handoff_offer_message_id': null,
    };
    Map<String, dynamic> current = offered;
    final api = _SupportApi(respond: (request) {
      switch (request.path) {
        case '/support/cases/mine':
          return {
            'data': [current],
            'meta': {'current_page': 1, 'last_page': 1, 'total': 1},
          };
        case '/support/cases/42':
          return {'data': current};
        case '/support/cases/42/handoff':
          final accepted = (request.data as Map)['accepted'] == true;
          current = accepted ? waiting : {
            ...offered,
            'assistant_handoff_state': null,
            'assistant_handoff_offer_message_id': null,
          };
          return {'data': current};
        case '/support/cases/42/messages':
          current = current['channel'] == 'assistant' ? secondOffer : {
            ...current,
            'messages': [
              ...(current['messages'] as List),
              {'id': 46, 'actor_role': 'requester', 'body': waitingReply},
            ],
          };
          return {'data': current};
        default:
          return null;
      }
    });
    await _openSupport(tester, api, _Drafts(), initialLocation: '/support');
    await _tap(tester, find.text('فتح المساعد الذكي'));
    expect(api.requests.any((request) =>
        request.path == '/support/cases/mine' &&
        request.queryParameters['view'] == 'assistant'), isTrue);
    expect(find.text(firstQuestion), findsOneWidget);
    expect(find.text(offerText), findsOneWidget);
    expect(api.sends, isEmpty);

    await _tap(tester, find.text('المتابعة مع المساعد'));
    expect(api.sends.single.data, {'offer_message_id': 43, 'accepted': false});
    expect(find.text('أوافق على التحويل'), findsNothing);
    await _send(tester, followup);
    expect(api.sends.last.path, '/support/cases/42/messages');
    await _tap(tester, find.text('أوافق على التحويل'));
    expect(api.sends.last.path, '/support/cases/42/handoff');
    expect(api.sends.last.data, {'offer_message_id': 45, 'accepted': true});
    expect(find.text('بانتظار استلام موظف الدعم'), findsOneWidget);
    expect(find.widgetWithText(AppBar, 'المساعد الذكي'), findsOneWidget);
    expect(find.text('أوافق على التحويل'), findsNothing);
    await _send(tester, waitingReply);
    expect(api.sends.last.path, '/support/cases/42/messages');
    expect(api.sends.last.data, isNot(contains('defer_assistant')));

    await _tap(tester, find.byTooltip('Back'));
    final beforeReopen = api.requests.where((request) =>
        request.path == '/support/cases/42').length;
    await _tap(tester, find.text('فتح المساعد الذكي'));
    expect(find.text('بانتظار استلام موظف الدعم'), findsOneWidget);
    expect(api.requests.where((request) =>
        request.path == '/support/cases/42').length, greaterThan(beforeReopen));
    expect(api.sends, hasLength(4));

    current = {
      ...current,
      'status': 'in_progress',
      'assigned_to_user_id': 12,
      'assistant_handoff_state': 'assigned',
      'messages': [
        ...(current['messages'] as List),
        {'id': 47, 'actor_role': 'staff', 'body': 'سأراجع البلاغ معك.'},
      ],
    };
    await tester.pump(const Duration(seconds: 5));
    await tester.pumpAndSettle();
    expect(find.widgetWithText(AppBar, 'موظف الدعم'), findsOneWidget);
    expect(find.text('استلم موظف الدعم المحادثة'), findsOneWidget);
    expect(find.text(firstQuestion), findsOneWidget);
    expect(find.text(followup), findsOneWidget);
    expect(find.text(waitingReply), findsOneWidget);
    expect(find.text('سأراجع البلاغ معك.'), findsOneWidget);
    expect(find.text('المساعد يكتب…'), findsNothing);
  });

  testWidgets('a pending first send cannot use a replacement session',
      (tester) async {
    final api = _SupportApi();
    final drafts = _Drafts()..pauseWrite = Completer<void>();
    await _openSupport(tester, api, drafts);
    await _tap(tester, find.text('محادثة جديدة'));
    await tester.enterText(find.byType(TextField), 'رسالة من الجلسة السابقة');
    await tester.tap(find.byTooltip('إرسال الرسالة'));
    await tester.pump();
    Stage6SecureSessionStore.instance.beginSessionChange();
    drafts.pauseWrite!.complete();
    await tester.pumpAndSettle();
    expect(drafts.rows, isEmpty);
    expect(api.sends, isEmpty);
  });

  test('deferring a reply with evidence uses a valid multipart boolean', () async {
    final directory = await Directory.systemTemp.createTemp('support-evidence');
    addTearDown(() => directory.delete(recursive: true));
    final image = await File('${directory.path}/screenshot.png').writeAsBytes([0]);
    final api = _SupportApi(
      respond: (_) => {'data': _conversation(42, 'محادثة المساعد', 'صورة')},
    );
    addTearDown(api.dio.close);
    final repository = SupportRepository(api.dio, _Credentials());
    await repository.openInteraction('assistant', 'صورة', 'draft-one',
        attachment: image.path, deferAssistant: true);
    await repository.reply(42, 'صورة أخرى',
        attachment: image.path, deferAssistant: true);

    expect(api.sends, hasLength(2));
    for (final request in api.sends) {
      final form = request.data as FormData;
      expect(Map.fromEntries(form.fields), containsPair('defer_assistant', '1'));
      expect(form.files.single.key, 'attachment');
    }
  });
}
