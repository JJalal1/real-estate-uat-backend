import 'dart:async';
import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/local/stage6_secure_session_store.dart';
import 'package:real_estate_mobile/core/network/ai_privacy.dart';
import 'package:real_estate_mobile/core/network/api_client.dart';
import 'package:real_estate_mobile/core/widgets/ai_privacy_actions.dart';
import 'package:real_estate_mobile/core/widgets/content_moderation_notice.dart';
import 'package:real_estate_mobile/features/account/data/account_request_scope.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/account/presentation/actor_scoped_page.dart';
import 'package:real_estate_mobile/features/admin/data/general_manager_repository.dart';
import 'package:real_estate_mobile/features/admin/presentation/general_manager_operations_screen.dart';
import 'package:real_estate_mobile/features/discovery/presentation/semantic_suggestions.dart';

class _Auth extends AuthRepository {
  _Auth(super.dio);

  @override
  Future<Options> requiredAuthOptions() async =>
      Options(headers: {'Authorization': 'Bearer synthetic-executive'});

  @override
  Future<Options?> optionalAuthOptions() => requiredAuthOptions();
}

class _Actors extends AuthController {
  AuthUser _user(int id) => AuthUser.fromJson({
    'id': id,
    'name': 'Synthetic',
    'account_status': 'active',
  });

  @override
  Future<AuthUser?> build() async => _user(10);

  void changeActor() {
    Stage6SecureSessionStore.instance.beginSessionChange();
    state = AsyncData(_user(11));
  }
}

Uint8List _frame(String event, [Map<String, Object?> data = const {}]) =>
    Uint8List.fromList(
      utf8.encode('${jsonEncode({'event': event, 'data': data})}\n'),
    );

void main() {
  for (final platform in [TargetPlatform.android, TargetPlatform.iOS]) {
    testWidgets(
      'one actionable request for current AI consent on ${platform.name}',
      (tester) async {
        final dio = Dio(BaseOptions(baseUrl: 'https://synthetic.example/api'));
        addTearDown(dio.close);
        final actor = _Actors();
        final container = ProviderContainer(
          overrides: [
            authControllerProvider.overrideWith(() => actor),
            authRepositoryProvider.overrideWithValue(_Auth(dio)),
            dioProvider.overrideWithValue(dio),
          ],
        );
        addTearDown(container.dispose);
        await container.read(authControllerProvider.future);

        var accepted = false;
        var requests = 0;
        var offers = 0;
        final decisions = <Map<String, dynamic>>[];
        final allowLate = Completer<void>();
        final digest = 'b' * 64;
        final document = {
          'url': 'https://fixture.example/legal/ai/fixture-ai-v2',
          'version': 'fixture-ai-v2',
          'sha256': digest,
        };
        dio.interceptors.addAll([
          AiPrivacyInterceptor(
            Uri.parse(dio.options.baseUrl).origin,
            (prompt) =>
                container.read(aiConsentNeededProvider.notifier).state = prompt,
            (_, _) {},
          ),
          InterceptorsWrapper(
            onRequest: (request, handler) async {
              if (request.path.startsWith('/ai/privacy')) {
                expectSync(
                  request.headers['Authorization'],
                  'Bearer synthetic-executive',
                );
                if (request.method == 'PUT') {
                  expectSync(request.path, '/ai/privacy/search_text');
                  decisions.add(Map<String, dynamic>.from(request.data as Map));
                  accepted = decisions.last['decision'] == 'accepted';
                } else {
                  offers++;
                }
                handler.resolve(
                  Response(
                    requestOptions: request,
                    data: {
                      'data': {
                        'eligible': true,
                        'document': document,
                        'purposes': [
                          {
                            'key': 'search_text',
                            'label': 'نص البحث عن العقارات',
                            'disclosure': 'قد يُرسل وصف البحث لفهم طلبك.',
                            'accepted': accepted,
                            'decision': accepted ? 'accepted' : null,
                          },
                          {
                            'key': 'voice',
                            'label': 'التسجيل الصوتي',
                            'accepted': false,
                          },
                        ],
                      },
                    },
                  ),
                );
                return;
              }
              expectSync(request.path, '/ai/property-matches');
              requests++;
              if (request.data == 'late') await allowLate.future;
              if (accepted) {
                handler.resolve(
                  Response(requestOptions: request, statusCode: 200),
                );
                return;
              }
              handler.reject(
                DioException.badResponse(
                  statusCode: 428,
                  requestOptions: request,
                  response: Response(
                    requestOptions: request,
                    statusCode: 428,
                    data: {
                      'code': 'ai_consent_required',
                      'consent': {
                        'purpose': 'search_text',
                        'document': document,
                      },
                    },
                  ),
                ),
                true,
              );
            },
          ),
        ]);
        Future<int?> request([String? data]) async {
          try {
            final response = await dio.post(
              '/ai/property-matches',
              data: data,
              options: await _Auth(dio).requiredAuthOptions(),
            );
            return response.statusCode;
          } on DioException catch (error) {
            if (error.response == null) rethrow;
            return error.response!.statusCode;
          }
        }

        await tester.pumpWidget(
          UncontrolledProviderScope(
            container: container,
            child: MaterialApp(
              scaffoldMessengerKey: container.read(
                contentModerationMessengerKeyProvider,
              ),
              navigatorObservers: [
                container.read(accountPopupObserverProvider),
              ],
              home: const ContentModerationNoticeHost(
                child: Scaffold(
                  body: Column(
                    children: [Text('البحث العادي'), AiPrivacyButton()],
                  ),
                ),
              ),
            ),
          ),
        );
        final denied = Future.wait([request(), request()]);
        await tester.pumpAndSettle();
        expect(await denied, [428, 428]);
        final review = find.text('راجع موافقة Gemini');
        expect(review, findsOneWidget);
        expect(find.byType(AlertDialog), findsNothing);
        expect(offers, 0);
        expect(decisions, isEmpty);

        await tester.tap(review);
        await tester.pumpAndSettle();
        expect(find.text('قد يُرسل وصف البحث لفهم طلبك.'), findsOneWidget);
        expect(find.text('التسجيل الصوتي'), findsNothing);
        expect(offers, 1);
        await tester.tap(find.text('أوافق على الإرسال'));
        await tester.pumpAndSettle();
        expect(decisions.single, {
          'decision': 'accepted',
          'version': 'fixture-ai-v2',
          'sha256': digest,
        });
        expect(requests, 2);
        await tester.tap(find.text('إغلاق'));
        await tester.pumpAndSettle();
        final allowed = request();
        await tester.pumpAndSettle();
        expect(await allowed, 200);
        expect(review, findsNothing);

        await tester.tap(find.text('خصوصية المساعد الذكي'));
        await tester.pumpAndSettle();
        await tester.tap(find.text('اسحب الموافقة'));
        await tester.pumpAndSettle();
        expect(decisions.last, {'decision': 'revoked'});
        await tester.tap(find.text('إغلاق'));
        await tester.pumpAndSettle();

        final delayed = request('late');
        await tester.pumpAndSettle();
        expect(requests, 4);
        actor.changeActor();
        allowLate.complete();
        await tester.pumpAndSettle();
        expect(await delayed, 428);
        expect(review, findsNothing);
        expect(decisions, hasLength(2));
        expect(find.text('البحث العادي'), findsOneWidget);
        expect(tester.takeException(), isNull);
      },
      variant: TargetPlatformVariant.only(platform),
    );
  }

  testWidgets(
    'the operations home shows streamed facts before notes and cancels when hidden',
    (tester) async {
      final dio = Dio();
      addTearDown(() => dio.close(force: true));
      final transfers = <StreamController<Uint8List>>[];
      final requests = <RequestOptions>[];
      dio.interceptors.add(
        InterceptorsWrapper(
          onRequest: (request, handler) {
            if (request.path.endsWith('/operations')) {
              return handler.resolve(
                Response(
                  requestOptions: request,
                  data: <String, dynamic>{
                    'data': {
                      'totals': <String, dynamic>{},
                      'journey': <String, dynamic>{},
                      'decisions': 0,
                      'unread_messages': 0,
                      'assistant_available': true,
                    },
                  },
                ),
              );
            }
            expect(request.path, '/admin/workspace/general-manager/assistant');
            expect(request.headers['Accept'], 'application/x-ndjson');
            expect(
              request.headers['Authorization'],
              'Bearer synthetic-executive',
            );
            final stream = StreamController<Uint8List>();
            addTearDown(() {
              if (!stream.isClosed) unawaited(stream.close());
            });
            transfers.add(stream);
            requests.add(request);
            handler.resolve(
              Response(
                requestOptions: request,
                data: ResponseBody(
                  stream.stream,
                  200,
                  headers: {
                    'content-type': ['application/x-ndjson'],
                  },
                ),
              ),
            );
          },
        ),
      );
      final active = ValueNotifier(true);
      addTearDown(active.dispose);
      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            generalManagerRepositoryProvider.overrideWithValue(
              GeneralManagerRepository(dio, _Auth(dio)),
            ),
            accountRequestScopeProvider.overrideWithValue(
              AccountRequestScope(_Auth(dio), isCurrent: () => active.value),
            ),
          ],
          child: MaterialApp(
            home: ValueListenableBuilder<bool>(
              valueListenable: active,
              builder: (context, enabled, _) => TickerMode(
                enabled: enabled,
                child: const GeneralManagerOperationsScreen(
                  GeneralManagerSection.home,
                ),
              ),
            ),
          ),
        ),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.text('مساعد المدير العام'));
      await tester.pumpAndSettle();
      await tester.enterText(find.byType(TextField), 'كم عدد الصفقات اليوم؟');
      await tester.tap(find.text('اعرض الإجابة'));
      await tester.pumpAndSettle();
      expect(requests, hasLength(1));
      final first = transfers.single;
      first.add(_frame('ready'));
      first.add(
        _frame('facts', {
          'period': {
            'from': '2026-12-11',
            'to': '2026-12-11',
            'timezone': 'Asia/Aden',
          },
          'facts': [
            {'label': 'الصفقات المؤكدة', 'value': 2, 'source': 'تقرير اصطناعي'},
          ],
        }),
      );
      await tester.pumpAndSettle();
      expect(find.text('الصفقات المؤكدة · 2'), findsOneWidget);
      expect(find.text('تقرير اصطناعي'), findsOneWidget);
      expect(find.text('تحليل اصطناعي'), findsNothing);
      first.add(
        _frame('complete', {
          'observations': ['تحليل اصطناعي'],
        }),
      );
      unawaited(first.close());
      await tester.pumpAndSettle();
      expect(find.text('تحليل اصطناعي'), findsOneWidget);

      await tester.tap(find.text('اعرض الإجابة'));
      await tester.pumpAndSettle();
      expect(requests, hasLength(2));
      active.value = false;
      await tester.pump();
      expect(requests.last.cancelToken!.isCancelled, isTrue);
      expect(find.text('مساعد المدير العام'), findsNothing);
    },
  );

  testWidgets(
    'semantic suggestion sends hard filters and ignores an obsolete reply',
    (tester) async {
      final dio = Dio();
      addTearDown(() => dio.close(force: true));
      final pending = <RequestInterceptorHandler>[];
      final requests = <RequestOptions>[];
      dio.interceptors.add(
        InterceptorsWrapper(
          onRequest: (request, handler) {
            requests.add(request);
            pending.add(handler);
          },
        ),
      );
      await tester.pumpWidget(
        ProviderScope(
          overrides: [dioProvider.overrideWithValue(dio)],
          child: const MaterialApp(
            home: Scaffold(
              body: SemanticSuggestions(
                query: 'دكان',
                filters: {
                  'currency': 'YER',
                  'max_price': 90000,
                  'search': 'حدة',
                },
                exclude: [12],
              ),
            ),
          ),
        ),
      );
      await tester.tap(find.text('اقترح عقارات حسب المعنى'));
      await tester.pumpAndSettle();
      expect(requests.single.path, '/ai/property-matches');
      expect(requests.single.data, {
        'query': 'دكان',
        'filters': {'currency': 'YER', 'max_price': 90000, 'search': 'حدة'},
        'exclude': [12],
        'mode': 'semantic',
      });
      await tester.tap(find.text('إلغاء البحث حسب المعنى'));
      expect(requests.single.cancelToken!.isCancelled, isTrue);
      pending.single.resolve(
        Response(
          requestOptions: requests.single,
          data: <String, dynamic>{
            'data': [
              {'id': 17, 'title': 'نتيجة متأخرة', 'match': 'semantic'},
            ],
          },
        ),
      );
      await tester.pumpAndSettle();
      expect(find.text('نتيجة متأخرة'), findsNothing);
    },
  );

  testWidgets(
    'semantic suggestions are reset when filters or the account change',
    (tester) async {
      final dio = Dio();
      final actor = _Actors();
      final city = ValueNotifier('حدة');
      final requests = <RequestOptions>[];
      final pending = <RequestInterceptorHandler>[];
      addTearDown(city.dispose);
      addTearDown(() => dio.close(force: true));
      dio.interceptors.add(
        InterceptorsWrapper(
          onRequest: (request, handler) {
            requests.add(request);
            pending.add(handler);
          },
        ),
      );
      final scope = ProviderContainer(
        overrides: [
          authControllerProvider.overrideWith(() => actor),
          authRepositoryProvider.overrideWithValue(_Auth(dio)),
          dioProvider.overrideWithValue(dio),
        ],
      );
      addTearDown(scope.dispose);
      await scope.read(authControllerProvider.future);
      await tester.pumpWidget(
        UncontrolledProviderScope(
          container: scope,
          child: MaterialApp(
            home: Scaffold(
              body: ValueListenableBuilder<String>(
                valueListenable: city,
                builder: (context, value, _) => SemanticSuggestions(
                  query: 'دكان',
                  filters: {'search': value},
                  exclude: const [],
                ),
              ),
            ),
          ),
        ),
      );
      final button = find.text('اقترح عقارات حسب المعنى');
      await tester.tap(button);
      await tester.pumpAndSettle();
      expect(
        requests.single.headers['Authorization'],
        'Bearer synthetic-executive',
      );
      city.value = 'إب';
      await tester.pump();
      expect(requests.first.cancelToken!.isCancelled, isTrue);
      await tester.tap(button);
      await tester.pumpAndSettle();
      expect(requests.last.data['filters'], {'search': 'إب'});

      void deliver(int index, String title) => pending[index].resolve(
        Response(
          requestOptions: requests[index],
          data: <String, dynamic>{
            'data': [
              {'id': 17, 'title': title, 'match': 'semantic'},
            ],
          },
        ),
      );
      deliver(0, 'اقتراح خارج الفلاتر الحالية');
      deliver(1, 'اقتراح حساب الاختبار');
      await tester.pumpAndSettle();
      expect(find.text('اقتراح خارج الفلاتر الحالية'), findsNothing);
      expect(find.text('اقتراح حساب الاختبار'), findsOneWidget);
      actor.changeActor();
      await tester.pumpAndSettle();
      expect(find.text('اقتراح حساب الاختبار'), findsNothing);
      expect(button, findsOneWidget);
      expect(tester.takeException(), isNull);
    },
  );
}
