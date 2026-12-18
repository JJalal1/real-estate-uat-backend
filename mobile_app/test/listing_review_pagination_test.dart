import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';

import 'package:real_estate_mobile/core/local/stage6_secure_session_store.dart';
import 'package:real_estate_mobile/core/network/api_client.dart';
import 'package:real_estate_mobile/core/theme/app_theme.dart';
import 'package:real_estate_mobile/core/widgets/app_components.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/reviews/data/listing_review_repository.dart';
import 'package:real_estate_mobile/features/reviews/presentation/listing_review_workspace_screen.dart';

import 'support/phase23_widget_tools.dart';

AuthUser _user(int id) => AuthUser.fromJson({
  'id': id, 'name': 'Synthetic support $id', 'account_status': 'active',
  'roles': ['support_agent'], 'permissions': ['listings.moderate'],
});

class _Auth extends AuthController {
  @override
  Future<AuthUser?> build() async => _user(6);
  void change(int? id) => state = AsyncData(id == null ? null : _user(id));
}

class _Credentials implements AuthRepository {
  Completer<void>? pending;
  @override
  Future<Options> requiredAuthOptions() async {
    if (pending != null) await pending!.future;
    return Options(headers: {'Authorization': 'Bearer synthetic-only'});
  }
  @override
  dynamic noSuchMethod(Invocation invocation) => throw UnimplementedError('$invocation');
}

Map<String, dynamic> _listing(int id, {String? title}) => {
  'id': id, 'title': title ?? 'Synthetic listing $id',
  'review_status': 'submitted', 'purpose': 'sale', 'type': 'apartment',
  'owner': {'name': 'Synthetic owner'}, 'proof_documents': <Object>[],
};

Map<String, dynamic> _page(int page, List<Map<String, dynamic>> rows,
    {int last = 1, int? total}) => {
  'data': rows,
  'meta': {'current_page': page, 'last_page': last, 'total': total ?? rows.length},
};

DioException _failure(RequestOptions request, int status) => DioException(
  requestOptions: request, type: DioExceptionType.badResponse,
  response: Response(requestOptions: request, statusCode: status),
);

class _Wire {
  _Wire(this.respond) {
    dio.interceptors.add(InterceptorsWrapper(onRequest: (request, handler) async {
      requests.add(request);
      try {
        handler.resolve(Response<Map<String, dynamic>>(
          requestOptions: request, statusCode: 200, data: request.path.endsWith('/blocks') ? _page(1, []) : await respond(request)));
      } on DioException catch (error) {
        handler.reject(error);
      }
    }));
  }
  final Future<Map<String, dynamic>> Function(RequestOptions) respond;
  final dio = Dio(BaseOptions(baseUrl: 'https://synthetic.invalid/api'));
  final requests = <RequestOptions>[];
  Iterable<int> get pages => requests.where((r) => r.path.endsWith('/queue'))
      .map((r) => r.queryParameters['page'] as int);
}

Future<ProviderContainer> _container(_Wire wire, {_Credentials? credentials}) async {
  final container = ProviderContainer(overrides: [
    authControllerProvider.overrideWith(_Auth.new),
    authRepositoryProvider.overrideWithValue(credentials ?? _Credentials()),
    dioProvider.overrideWithValue(wire.dio),
  ]);
  await container.read(authControllerProvider.future);
  addTearDown(() { container.dispose(); wire.dio.close(force: true); });
  return container;
}

Future<ProviderContainer> _open(WidgetTester tester, _Wire wire) async {
  tester.view.physicalSize = const Size(390, 800);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);
  final container = await _container(wire);
  await tester.pumpWidget(UncontrolledProviderScope(container: container,
    child: MaterialApp(theme: AppTheme.light, home: const ListingReviewWorkspaceScreen())));
  await tester.pumpAndSettle();
  return container;
}

Finder get _verticalList => find.byWidgetPredicate(
  (widget) => widget is Scrollable && widget.axisDirection == AxisDirection.down);

Future<void> _next(WidgetTester tester) async {
  final more = find.byKey(const ValueKey('review-queue-more'));
  await tester.scrollUntilVisible(more, 600, scrollable: _verticalList.first,
      maxScrolls: 50);
  await tester.tap(more);
  await pumpPhase23Request(tester);
}

void main() {
  phase23WidgetTest('claimed duplicate review explains both sources and rejects only the new listing', (tester) async {
    final algorithmRow = {
      ..._listing(108),
      'duplicate_detection_source': 'algorithm',
      'duplicate_detection_reason': 'المبنى والوحدة متطابقان',
    };
    final aiRow = {
      ..._listing(107),
      'review_status': 'under_review',
      'duplicate_detection_source': 'ai',
      'duplicate_detection_reason': 'تتشابه صور الغرف ومواصفاتها',
    };
    final wire = _Wire((request) async {
      if (request.path.endsWith('/queue')) return _page(1, [algorithmRow, aiRow]);
      if (request.method == 'POST') return {'data': <String, dynamic>{}};
      return {
        'data': {
          ...aiRow,
          'likely_duplicate_candidates': [
            {
              'listing_id': 106,
              'property_asset_id': 104,
              'published': true,
              'title': 'إعلان منشور للمقارنة',
              'duplicate_detection_source': 'ai',
              'duplicate_detection_reason': 'تتشابه صور الغرف ومواصفاتها',
            },
          ],
        },
      };
    });
    await _open(tester, wire);
    final algorithmBadge = find.widgetWithText(AppStatusBadge, 'تشابه واضح رصده النظام');
    expect(tester.widget<AppStatusBadge>(algorithmBadge).tone, AppStatusTone.warning);
    expect(find.text('المبنى والوحدة متطابقان'), findsOneWidget);

    final openReview = find.text('متابعة التحقيق');
    await tester.scrollUntilVisible(openReview.hitTestable(), 180, scrollable: _verticalList.first);
    await tester.pumpAndSettle();
    await tester.tap(openReview);
    await tester.pumpAndSettle();
    final reviewPage = find.byType(ListingReviewCaseScreen);
    expect(reviewPage, findsOneWidget);
    final caseList = find.descendant(of: reviewPage, matching: _verticalList);
    final compare = find.text('إعلان منشور للمقارنة · ١٠٦');
    await tester.scrollUntilVisible(compare, 180, scrollable: caseList);
    final aiBadge = find.widgetWithText(AppStatusBadge, 'تشابه رصده المساعد');
    expect(tester.widget<AppStatusBadge>(aiBadge).tone, AppStatusTone.info);
    expect(find.text('تتشابه صور الغرف ومواصفاتها'), findsOneWidget);
    await tester.tap(compare.hitTestable());
    await tester.pumpAndSettle();
    expect(find.text('مقارنة الإعلانين'), findsOneWidget);
    final reject = find.widgetWithText(AppButton, 'رفض الإعلان الجديد كمكرر');
    await tester.scrollUntilVisible(reject, 180, scrollable: _verticalList.first);
    await tester.pumpAndSettle();

    expect(reject.hitTestable(), findsOneWidget);
    await tester.tap(reject.hitTestable());
    await tester.pumpAndSettle();
    const reason = 'تأكد فريق الدعم من تطابق الوحدة مع الإعلان السابق';
    await tester.enterText(find.byType(TextField), reason);
    await tester.tap(find.text('تأكيد'));
    await tester.pumpAndSettle();
    final request = wire.requests.singleWhere((request) => request.method == 'POST');
    expect(request.path, '/admin/listing-review/listings/107/reject-duplicate');
    expect(request.data, {'candidate_property_id': 106, 'reason': reason});
    expect(tester.takeException(), isNull);
  });

  phase23WidgetTest('similarity correction retains comparison and typed reason through a failed confirmation', (tester) async {
    final firstAttempt = Completer<void>();
    var returnCount = 0;
    final listing = {..._listing(107), 'review_status': 'under_review'};
    final wire = _Wire((request) async {
      if (request.path.endsWith('/queue')) return _page(1, [listing]);
      if (request.path.endsWith('/return')) {
        if (++returnCount == 1) {
          await firstAttempt.future;
          throw _failure(request, 503);
        }
        return {'data': <String, dynamic>{}};
      }
      return {
        'data': {
          ...listing,
          'review_history': [
            {'id': 50, 'action': 'submitted'},
            {'id': 61, 'action': 'returned_for_correction', 'reason': 'ملاحظة من الدورة السابقة'},
            {'id': 70, 'action': 'submitted'},
          ],
          'likely_duplicate_candidates': [
            {'listing_id': 106, 'title': 'منزل للبيع', 'published': true, 'distance_m': 24},
            {'listing_id': 105, 'title': 'منزل للبيع', 'review_status': 'submitted', 'distance_m': 24},
          ],
        },
      };
    });
    final container = await _container(wire);
    final router = GoRouter(routes: [
      GoRoute(path: '/', builder: (_, __) => const ListingReviewWorkspaceScreen()),
      GoRoute(path: '/properties/:id', builder: (_, state) => Scaffold(
        body: Text('details-${state.pathParameters['id']}'),
      )),
    ]);
    addTearDown(router.dispose);
    addTearDown(() async {
      if (!firstAttempt.isCompleted) firstAttempt.complete();
      await tester.pumpWidget(const SizedBox.shrink());
    });
    await tester.pumpWidget(UncontrolledProviderScope(container: container,
      child: MaterialApp.router(theme: AppTheme.light, routerConfig: router)));
    await tester.pumpAndSettle();
    await tester.tap(find.text('متابعة التحقيق'));
    await tester.pumpAndSettle();
    final comparison = find.text('منزل للبيع · ١٠٦');
    await tester.scrollUntilVisible(comparison, 180, scrollable: _verticalList.first);
    expect(find.text('منزل للبيع · ١٠٥'), findsOneWidget);
    expect(find.text('قيد المراجعة · ٢٤ متر'), findsOneWidget);
    await tester.tap(comparison.hitTestable());
    await tester.pumpAndSettle();
    final previous = find.widgetWithText(AppButton, 'عرض الإعلان السابق');
    await tester.scrollUntilVisible(previous, 150, scrollable: _verticalList.first);
    await tester.pumpAndSettle();
    await tester.tap(previous.hitTestable());
    await tester.pumpAndSettle();
    expect(find.text('details-106'), findsOneWidget);
    router.pop();
    await tester.pumpAndSettle();
    expect(find.text('مقارنة الإعلانين'), findsOneWidget);

    final correction = find.widgetWithText(AppButton, 'إرجاع بسبب التشابه');
    await tester.ensureVisible(correction);
    await tester.tap(correction.hitTestable());
    await tester.pumpAndSettle();
    expect(find.text('مقارنة الإعلانين'), findsOneWidget);
    final reason = find.byType(TextFormField);
    const message = 'راجع موقع العقار وأضف صورة واضحة للواجهة.';
    await tester.enterText(reason, message);
    final confirm = find.byWidgetPredicate((widget) =>
      widget is AppButton && widget.label == 'تأكيد الإرجاع');
    await tester.ensureVisible(confirm);
    await tester.tap(confirm);
    await pumpPhase23Request(tester);
    expect(tester.widget<AppButton>(confirm).loading, isTrue);
    expect(tester.widget<AppButton>(confirm).onPressed, isNull);
    expect(returnCount, 1);

    firstAttempt.complete();
    await tester.pumpAndSettle();
    expect(find.text(message), findsOneWidget);
    expect(tester.widget<AppButton>(confirm).loading, isFalse);
    await tester.ensureVisible(confirm);
    await tester.tap(confirm);
    await tester.pumpAndSettle();
    expect(find.byType(ListingReviewCaseScreen), findsNothing);
    expect(find.text('مقارنة الإعلانين'), findsNothing);
    final actions = wire.requests.where((request) => request.path.endsWith('/return')).toList();
    expect(actions, hasLength(2));
    for (final action in actions) {
      expect(action.path, '/admin/listing-review/listings/107/return');
      expect(action.data, {
        'reason': message,
        'candidate_property_id': 106,
        'submission_review_id': 70,
      });
    }
    expect(tester.takeException(), isNull);
  });

  test('queue repository uses bounded pages and server end metadata', () async {
    final wire = _Wire((_) async => _page(2, [_listing(26)], last: 3, total: 51));
    final container = await _container(wire);
    final page = await container.read(listingReviewRepositoryProvider).queue(page: 2);
    expect(wire.requests.single.path, '/admin/listing-review/queue');
    expect(wire.requests.single.queryParameters, {'page': 2, 'per_page': 25});
    expect(page.items.single.id, 26);
    expect(page.currentPage, 2);
    expect(page.lastPage, 3);
    expect(page.total, 51);
    expect(page.hasMore, isTrue);
  });

  test('invalid page metadata fails instead of silently ending the queue', () async {
    var result = <String, dynamic>{'data': <Object>[]};
    final wire = _Wire((_) async => result);
    final container = await _container(wire);
    final repository = container.read(listingReviewRepositoryProvider);
    await expectLater(repository.queue(), throwsStateError);
    result = _page(1, []);
    await expectLater(repository.queue(page: 2), throwsStateError);
    await expectLater(repository.queue(page: 0), throwsArgumentError);
    await expectLater(repository.queue(perPage: 51), throwsArgumentError);
    expect(wire.requests.length, 2);
  });

  test('epoch change while credentials wait cannot send an old queue request', () async {
    final credentials = _Credentials()..pending = Completer<void>();
    final wire = _Wire((_) async => _page(1, [_listing(1)]));
    final container = await _container(wire, credentials: credentials);
    final request = container.read(listingReviewRepositoryProvider).queue();
    final rejected = expectLater(request, throwsStateError);
    Stage6SecureSessionStore.instance.beginSessionChange();
    credentials.pending!.complete();
    await rejected;
    expect(wire.requests, isEmpty);
  });

  test('account switch while credentials wait cannot send an old queue request', () async {
    final credentials = _Credentials()..pending = Completer<void>();
    final wire = _Wire((_) async => _page(1, [_listing(1)]));
    final container = await _container(wire, credentials: credentials);
    final request = container.read(listingReviewRepositoryProvider).queue();
    final rejected = expectLater(request, throwsStateError);
    (container.read(authControllerProvider.notifier) as _Auth).change(7);
    credentials.pending!.complete();
    await rejected;
    expect(wire.requests, isEmpty);
  });

  phase23WidgetTest('25-row queue retains page one on 503 and retries page two once', (tester) async {
    var fail = true;
    final wire = _Wire((r) async {
      final page = r.queryParameters['page'] as int;
      if (page == 1) return _page(1, List.generate(25, (i) => _listing(i + 1)), last: 2, total: 26);
      if (fail) throw _failure(r, 503);
      return _page(2, [_listing(25, title: 'Updated listing 25'), _listing(26)], last: 2, total: 26);
    });
    final container = await _open(tester, wire);
    expect(find.text('Synthetic listing 1'), findsOneWidget);
    await _next(tester);
    await tester.pumpAndSettle();
    expect(wire.pages, [1, 2]);
    expect(container.read(reviewQueueProvider).items.length, 25);
    final status = find.byKey(const ValueKey('review-queue-page-status'));
    await tester.scrollUntilVisible(status, 600, scrollable: _verticalList.first);
    final retry = find.descendant(of: status, matching: find.text('إعادة المحاولة'));
    await tester.ensureVisible(retry);
    await tester.pumpAndSettle();
    expect(retry.hitTestable(), findsOneWidget);
    fail = false;
    await tester.tap(retry);
    await tester.pumpAndSettle();
    expect(wire.pages, [1, 2, 2]);
    final state = container.read(reviewQueueProvider);
    expect(state.items.map((e) => e.id), List.generate(26, (i) => i + 1));
    expect(state.items.singleWhere((e) => e.id == 25).title, 'Updated listing 25');
    expect(state.page!.hasMore, isFalse);
    expect(find.byKey(const ValueKey('review-queue-more')), findsNothing);
    await container.read(reviewQueueProvider.notifier).loadMore();
    expect(wire.pages, [1, 2, 2]);
    expect(tester.takeException(), isNull);
  });

  phase23WidgetTest('temporary refresh failure preserves rows and retries page one', (tester) async {
    var fail = false;
    final wire = _Wire((r) async {
      if (fail) throw _failure(r, 503);
      return _page(1, [_listing(1)], last: 2, total: 2);
    });
    final container = await _open(tester, wire);
    fail = true;
    final refresh = tester.widget<RefreshIndicator>(find.byType(RefreshIndicator)).onRefresh();
    await tester.pumpAndSettle();
    await refresh;
    expect(find.text('Synthetic listing 1'), findsOneWidget);
    expect(container.read(reviewQueueProvider).items.single.id, 1);
    expect(find.byType(AppErrorState), findsNothing);
    await container.read(reviewQueueProvider.notifier).loadMore();
    expect(wire.pages, [1, 1]);
    expect(tester.widget<TextButton>(find.byKey(const ValueKey('review-queue-more'))).onPressed, isNull);
    fail = false;
    await tester.tap(find.text('إعادة المحاولة'));
    await tester.pumpAndSettle();
    expect(wire.pages, [1, 1, 1]);
    expect(container.read(reviewQueueProvider).error, isNull);
  });

  phase23WidgetTest('page two access denial removes private queue rows', (tester) async {
    final wire = _Wire((r) async {
      if (r.queryParameters['page'] == 1) return _page(1, [_listing(1)], last: 2, total: 2);
      throw _failure(r, 403);
    });
    final container = await _open(tester, wire);
    await _next(tester);
    await tester.pumpAndSettle();
    expect(container.read(reviewQueueProvider).items, isEmpty);
    expect(find.text('Synthetic listing 1'), findsNothing);
    expect(find.byType(AppErrorState), findsOneWidget);
    expect(find.text('ليس لديك صلاحية لتنفيذ هذه العملية.'), findsOneWidget);
  });

  phase23WidgetTest('claim invalidation replaces pages and ignores the old page two', (tester) async {
    final delayed = Completer<Map<String, dynamic>>();
    var claimed = false;
    final wire = _Wire((r) async {
      if (r.path.endsWith('/start')) {
        claimed = true;
        return {'data': <String, dynamic>{}};
      }
      if (r.queryParameters['page'] == 2) return delayed.future;
      return _page(1, [_listing(claimed ? 7 : 1)], last: claimed ? 1 : 2, total: claimed ? 1 : 2);
    });
    final container = await _open(tester, wire);
    await _next(tester);
    await container.read(reviewQueueProvider.notifier).loadMore();
    expect(wire.pages, [1, 2]);
    await tester.tap(find.text('استلام الطلب'));
    await tester.pumpAndSettle();
    expect(wire.pages, [1, 2, 1]);
    expect(container.read(reviewQueueProvider).items.single.id, 7);
    delayed.complete(_page(2, [_listing(2)], last: 2, total: 2));
    await tester.pumpAndSettle();
    expect(container.read(reviewQueueProvider).items.map((e) => e.id), [7]);
    expect(find.text('Synthetic listing 2'), findsNothing);
  });

  phase23WidgetTest('refresh during page two replaces the snapshot and ignores its late rows', (tester) async {
    final delayed = Completer<Map<String, dynamic>>();
    var firstLoads = 0;
    final wire = _Wire((r) async {
      if (r.queryParameters['page'] == 2) return delayed.future;
      firstLoads++;
      return _page(1, [_listing(firstLoads == 1 ? 1 : 8)], last: 2, total: 2);
    });
    final container = await _open(tester, wire);
    await _next(tester);
    final refresh = tester.widget<RefreshIndicator>(find.byType(RefreshIndicator)).onRefresh();
    await tester.pumpAndSettle();
    await refresh;
    delayed.complete(_page(2, [_listing(2)], last: 2, total: 2));
    await tester.pumpAndSettle();
    expect(wire.pages, [1, 2, 1]);
    expect(container.read(reviewQueueProvider).items.map((e) => e.id), [8]);
    expect(find.text('Synthetic listing 1'), findsNothing);
    expect(find.text('Synthetic listing 2'), findsNothing);
  });

  phase23WidgetTest('account switch discards a delayed page and starts the next account at one', (tester) async {
    final delayed = Completer<Map<String, dynamic>>();
    var actor = 6;
    final wire = _Wire((r) async {
      if (r.queryParameters['page'] == 2) return delayed.future;
      return _page(1, [_listing(actor)], last: actor == 6 ? 2 : 1, total: actor == 6 ? 2 : 1);
    });
    final container = await _open(tester, wire);
    await _next(tester);
    actor = 7;
    (container.read(authControllerProvider.notifier) as _Auth).change(7);
    await tester.pumpAndSettle();
    delayed.complete(_page(2, [_listing(60)], last: 2, total: 2));
    await tester.pumpAndSettle();
    expect(wire.pages, [1, 2, 1]);
    expect(container.read(reviewQueueProvider).items.map((e) => e.id), [7]);
    expect(find.text('Synthetic listing 6'), findsNothing);
    expect(find.text('Synthetic listing 60'), findsNothing);
  });

  phase23WidgetTest('logout removes visible private rows without requesting a guest queue', (tester) async {
    final wire = _Wire((_) async => _page(1, [_listing(1)]));
    final container = await _open(tester, wire);
    (container.read(authControllerProvider.notifier) as _Auth).change(null);
    await tester.pumpAndSettle();
    expect(wire.pages, [1]);
    expect(container.read(reviewQueueProvider).items, isEmpty);
    expect(find.text('Synthetic listing 1'), findsNothing);
    expect(find.text('يجب تسجيل الدخول أولاً.'), findsOneWidget);
  });

  phase23WidgetTest('logout then the same ID before a frame still rejects the old page', (tester) async {
    final delayed = Completer<Map<String, dynamic>>();
    var replacement = false;
    final wire = _Wire((r) async {
      if (r.queryParameters['page'] == 2) return delayed.future;
      return _page(1, [_listing(replacement ? 9 : 1)], last: replacement ? 1 : 2, total: replacement ? 1 : 2);
    });
    final container = await _open(tester, wire);
    await _next(tester);
    replacement = true;
    final auth = container.read(authControllerProvider.notifier) as _Auth;
    auth.change(null);
    auth.change(6);
    await tester.pumpAndSettle();
    delayed.complete(_page(2, [_listing(2)], last: 2, total: 2));
    await tester.pumpAndSettle();
    expect(wire.pages, [1, 2, 1]);
    expect(container.read(reviewQueueProvider).items.map((e) => e.id), [9]);
    expect(find.text('Synthetic listing 1'), findsNothing);
    expect(find.text('Synthetic listing 2'), findsNothing);
  });

  phase23WidgetTest('same-account session replacement resets loaded pages on auth emission', (tester) async {
    var replacement = false;
    final wire = _Wire((r) async {
      final page = r.queryParameters['page'] as int;
      return _page(page, [_listing(replacement ? 9 : page)], last: replacement ? 1 : 2, total: replacement ? 1 : 2);
    });
    final container = await _open(tester, wire);
    await _next(tester);
    await tester.pumpAndSettle();
    replacement = true;
    Stage6SecureSessionStore.instance.beginSessionChange();
    (container.read(authControllerProvider.notifier) as _Auth).change(6);
    await tester.pumpAndSettle();
    expect(wire.pages, [1, 2, 1]);
    expect(container.read(reviewQueueProvider).items.map((e) => e.id), [9]);
  });

  phase23WidgetTest('same-session account metadata emission preserves both loaded pages', (tester) async {
    final wire = _Wire((r) async {
      final page = r.queryParameters['page'] as int;
      return _page(page, [_listing(page)], last: 2, total: 2);
    });
    final container = await _open(tester, wire);
    await _next(tester);
    await tester.pumpAndSettle();
    (container.read(authControllerProvider.notifier) as _Auth).change(6);
    await tester.pumpAndSettle();
    expect(wire.pages, [1, 2]);
    expect(container.read(reviewQueueProvider).items.map((e) => e.id), [1, 2]);
  });

  phase23WidgetTest('epoch-only change while loading clears stale rows and recovers at page one', (tester) async {
    final delayed = Completer<Map<String, dynamic>>();
    var replacement = false;
    final wire = _Wire((r) async {
      if (r.queryParameters['page'] == 2) return delayed.future;
      return _page(1, [_listing(replacement ? 9 : 1)], last: replacement ? 1 : 2, total: replacement ? 1 : 2);
    });
    final container = await _open(tester, wire);
    await _next(tester);
    replacement = true;
    Stage6SecureSessionStore.instance.beginSessionChange();
    delayed.complete(_page(2, [_listing(2)], last: 2, total: 2));
    await tester.pumpAndSettle();
    expect(wire.pages, [1, 2, 1]);
    expect(container.read(reviewQueueProvider).items.map((e) => e.id), [9]);
    expect(find.byType(LinearProgressIndicator), findsNothing);
  });

  phase23WidgetTest('empty queue supports refresh and keeps the original Arabic/theme surface', (tester) async {
    var empty = true;
    final wire = _Wire((_) async => _page(1, empty ? [] : [_listing(3)]));
    final container = await _open(tester, wire);
    expect(find.byType(AppEmptyState), findsOneWidget);
    expect(find.text('لا توجد طلبات معلقة'), findsOneWidget);
    expect(Directionality.of(tester.element(find.text('لا توجد طلبات معلقة'))), TextDirection.rtl);
    empty = false;
    await tester.tap(find.text('تحديث'));
    await tester.pumpAndSettle();
    expect(container.read(reviewQueueProvider).items.single.id, 3);
    expect(wire.pages, [1, 1]);
    expect(tester.takeException(), isNull);
  });
}
