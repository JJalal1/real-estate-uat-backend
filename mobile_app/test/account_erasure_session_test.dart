import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:real_estate_mobile/core/local/stage6_secure_session_store.dart';
import 'package:real_estate_mobile/core/theme/app_theme.dart';
import 'package:real_estate_mobile/features/account/data/account_safety_repository.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/account/presentation/account_safety_screen.dart';

import 'support/phase23_widget_tools.dart';

AuthUser _user(int id) => AuthUser.fromJson({
  'id': id, 'name': 'Synthetic erasure test', 'account_status': 'active',
  'phone_verified_at': '2026-12-01T00:00:00Z',
});
class _Auth extends AuthController {
  int logouts = 0;
  @override
  Future<AuthUser?> build() async => _user(66);
  void change(int id) => state = AsyncData(_user(id));
  @override
  Future<void> logout() async { logouts++; state = const AsyncData(null); }
}
class _Safety implements AccountSafetyRepository {
  var pending = Completer<void>();
  int erasures = 0;
  AccountDeletionOverview overview = const AccountDeletionOverview(
    outstanding: {}, pendingPayouts: {}, receivables: [], hasMore: false,
  );
  @override
  Future<BlockedAccountPage> blocked({int page = 1}) async => const BlockedAccountPage([], false);
  @override
  Future<DeletionRequestStatus> deletionStatus() async => const DeletionRequestStatus(status: 'not_requested');
  @override
  Future<AccountDeletionOverview> deletionOverview({int page = 1}) async => overview;
  @override
  Future<String?> eraseAccount() async {
    erasures++;
    await pending.future;
    return '7fa4669e-743a-4742-818d-1e749c6d2c36';
  }
  @override
  dynamic noSuchMethod(Invocation invocation) => throw UnimplementedError('$invocation');
}
class _Credentials implements AuthRepository {
  final pending = Completer<Options>();
  @override
  Future<Options> requiredAuthOptions() => pending.future;
  @override
  dynamic noSuchMethod(Invocation invocation) => throw UnimplementedError('$invocation');
}
Future<(_Auth, ProviderContainer)> _open(WidgetTester tester, _Safety repository, {double scale = 1}) async {
  tester.view.physicalSize = Size(scale == 1 ? 390 : 320, 800);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.resetPhysicalSize); addTearDown(tester.view.resetDevicePixelRatio);
  final auth = _Auth();
  final c = ProviderContainer(overrides: [authControllerProvider.overrideWith(() => auth),
    accountSafetyRepositoryProvider.overrideWithValue(repository)]);
  await c.read(authControllerProvider.future);
  final router = GoRouter(initialLocation: '/safety', routes: [
    GoRoute(path: '/', builder: (_, __) => const Scaffold(body: Text('Synthetic guest home'))),
    GoRoute(path: '/safety', builder: (_, __) => const AccountSafetyScreen()),
    GoRoute(path: '/finance/receivables/:id', builder: (_, state) => Scaffold(
      body: Text('Synthetic payment ${state.pathParameters['id']}'),
    )),
    GoRoute(path: '/account-deleted', builder: (_, __) => const AccountDeletedScreen()),
  ]);
  addTearDown(() { router.dispose(); c.dispose(); });
  await tester.pumpWidget(UncontrolledProviderScope(container: c, child: MaterialApp.router(
    theme: AppTheme.light, routerConfig: router, builder: (context, child) => MediaQuery(
      data: MediaQuery.of(context).copyWith(textScaler: TextScaler.linear(scale)), child: child!))));
  await tester.pumpAndSettle();
  final button = find.byKey(const ValueKey('delete-account-forever'));
  // The button is inside a tall, already-built surface at large text sizes.
  // Reveal its actual hit target instead of treating an existing Element as visible.
  for (var i = 0; i < 20 && button.hitTestable().evaluate().isEmpty; i++) {
    await tester.drag(find.byType(Scrollable).first, const Offset(0, -300));
    await tester.pumpAndSettle();
  }
  expect(button.hitTestable(), findsOneWidget);
  await tester.tap(button); await tester.pumpAndSettle();
  return (auth, c);
}
Future<void> _confirm(WidgetTester tester) async {
  final button = find.byKey(const ValueKey('erase-account-forever'));
  await tester.ensureVisible(button); await tester.pumpAndSettle();
  expect(button.hitTestable(), findsOneWidget); await tester.tap(button);
  await pumpPhase23Request(tester);
}

void main() {
  phase23WidgetTest('confirmed erasure keeps the controller alive through dismissal and logs out once', (tester) async {
    final repository = _Safety(); final (auth, _) = await _open(tester, repository);
    await _confirm(tester);
    expect(repository.erasures, 1); expect(auth.logouts, 0);
    expect(find.byKey(const ValueKey('account-erasure-confirmation')), findsNothing);
    expect(tester.takeException(), isNull);
    repository.pending.complete(); await tester.pumpAndSettle();
    expect(auth.logouts, 1); expect(tester.takeException(), isNull);
    expect(find.text('تم حذف حسابك نهائيًا'), findsOneWidget);
    expect(find.text('7fa4669e-743a-4742-818d-1e749c6d2c36'), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('account-deleted-home')));
    await tester.pumpAndSettle();
    expect(find.text('Synthetic guest home'), findsOneWidget);
  });

  phase23WidgetTest('direct confirmation has no phrase field and cancellation never erases', (tester) async {
    final repository = _Safety(); final (auth, _) = await _open(tester, repository);
    expect(find.byType(TextField), findsNothing);
    expect(find.text('للتأكيد اكتب: حذف حسابي نهائيًا'), findsNothing);
    final button = tester.widget<FilledButton>(find.byKey(const ValueKey('erase-account-forever')));
    expect(button.style?.backgroundColor?.resolve({}),
      Theme.of(tester.element(find.byType(AlertDialog))).colorScheme.error);
    expect(find.text('تأكيد حذف الحساب'), findsOneWidget);
    await tester.tap(find.text('إلغاء')); await tester.pumpAndSettle();
    expect(repository.erasures, 0); expect(auth.logouts, 0);
    expect(tester.takeException(), isNull);
  });

  phase23WidgetTest('erasure shows separate currencies and offers existing payment details without erasing', (tester) async {
    final repository = _Safety()..overview = const AccountDeletionOverview(
      outstanding: {'YER': 300, 'USD': 20}, pendingPayouts: {'USD': 60}, hasMore: false,
      receivables: [AccountDeletionReceivable(id: 15, reference: 'DUE-FIXTURE', reason: 'حصة المنصة',
        amount: 300, currency: 'YER', status: 'disputed', proofUnderReview: true)],
    );
    final (auth, _) = await _open(tester, repository);
    expect(find.textContaining('300 YER'), findsNWidgets(2));
    expect(find.textContaining('20 USD'), findsOneWidget);
    expect(find.textContaining('60 USD'), findsOneWidget);
    expect(find.text('قيد النزاع'), findsOneWidget);
    expect(find.text('إثبات سداد قيد المراجعة'), findsOneWidget);
    final pay = find.text('التفاصيل والسداد');
    await tester.ensureVisible(pay);
    await tester.tap(pay);
    await tester.pumpAndSettle();
    expect(find.text('Synthetic payment 15'), findsOneWidget);
    expect(repository.erasures, 0);
    expect(auth.logouts, 0);
  });

  phase23WidgetTest('failed erasure retains the session and allows an explicit retry', (tester) async {
    final repository = _Safety(); final (auth, _) = await _open(tester, repository);
    await _confirm(tester);
    repository.pending.completeError(DioException(requestOptions: RequestOptions(path: '/account'),
      type: DioExceptionType.connectionError));
    await tester.pumpAndSettle();
    expect(auth.logouts, 0);
    expect(find.text('تم حذف حسابك نهائيًا'), findsNothing);
    expect(find.byType(SnackBar), findsOneWidget);
    repository.pending = Completer<void>();
    final open = find.byKey(const ValueKey('delete-account-forever'));
    await tester.ensureVisible(open); await tester.tap(open); await tester.pumpAndSettle();
    await _confirm(tester);
    expect(repository.erasures, 2);
    repository.pending.complete(); await tester.pumpAndSettle();
    expect(auth.logouts, 1); expect(find.text('تم حذف حسابك نهائيًا'), findsOneWidget);
  });

  for (final sameId in [false, true]) {
    phase23WidgetTest('old confirmation cannot erase after ${sameId ? 'same-ID renewal' : 'account switch'} before a frame', (tester) async {
      final repository = _Safety(); final (auth, _) = await _open(tester, repository);
      Stage6SecureSessionStore.instance.beginSessionChange(); auth.change(sameId ? 66 : 7);
      await tester.tap(find.byKey(const ValueKey('erase-account-forever')));
      await tester.pumpAndSettle();
      expect(repository.erasures, 0); expect(auth.logouts, 0);
      expect(find.byKey(const ValueKey('account-erasure-confirmation')), findsNothing);
      expect(tester.takeException(), isNull);
    });
    for (final fail in [false, true]) {
      phase23WidgetTest('late erasure ${fail ? 'failure' : 'receipt'} cannot affect ${sameId ? 'renewed' : 'other'} session', (tester) async {
        final repository = _Safety(); final (auth, c) = await _open(tester, repository);
        await _confirm(tester); expect(repository.erasures, 1);
        Stage6SecureSessionStore.instance.beginSessionChange(); auth.change(sameId ? 66 : 7);
        await tester.pumpAndSettle();
        if (fail) { repository.pending.completeError(StateError('Synthetic old failure')); }
        else { repository.pending.complete(); }
        await tester.pumpAndSettle();
        expect(auth.logouts, 0);
        expect(c.read(authControllerProvider).asData!.value!.id, sameId ? 66 : 7);
        expect(find.textContaining('Synthetic old failure'), findsNothing);
        expect(tester.takeException(), isNull);
      });
    }
  }

  phase23WidgetTest('erasure confirmation stays reachable at320 and2.4 text scale', (tester) async {
    final repository = _Safety(); await _open(tester, repository, scale: 2.4);
    expect(find.byType(TextField), findsNothing);
    final confirm = find.byKey(const ValueKey('erase-account-forever'));
    await tester.ensureVisible(confirm); await tester.pumpAndSettle();
    expect(confirm.hitTestable(), findsOneWidget);
    final cancel = find.text('إلغاء'); await tester.ensureVisible(cancel); await tester.pumpAndSettle();
    expect(cancel.hitTestable(), findsOneWidget);
    await tester.tap(cancel); await tester.pumpAndSettle();
    expect(repository.erasures, 0); expect(tester.takeException(), isNull);
  });

  phase23WidgetTest('deletion success cannot be claimed from a direct URL or a later signed-in account', (tester) async {
    final auth = _Auth();
    final container = ProviderContainer(overrides: [authControllerProvider.overrideWith(() => auth)]);
    await container.read(authControllerProvider.future);
    final router = GoRouter(initialLocation: '/account-deleted', routes: [
      GoRoute(path: '/', builder: (_, __) => const Scaffold(body: Text('Synthetic home'))),
      GoRoute(path: '/account-deleted', builder: (_, __) => const AccountDeletedScreen()),
    ]);
    addTearDown(() { router.dispose(); container.dispose(); });
    await tester.pumpWidget(UncontrolledProviderScope(container: container,
      child: MaterialApp.router(routerConfig: router, theme: AppTheme.light)));
    await tester.pumpAndSettle();
    expect(find.text('تم حذف حسابك نهائيًا'), findsNothing);
    container.read(accountErasureReceiptProvider.notifier).state = (actor: 66, reference: null);
    auth.change(7);
    await tester.pumpAndSettle();
    expect(find.text('تم حذف حسابك نهائيًا'), findsNothing);
    expect(container.read(accountErasureReceiptProvider), isNull);
  });

  test('erasure cannot acquire a replacement-session credential after storage waits', () async {
    final credentials = _Credentials(); final dio = Dio(); var sent = false;
    dio.interceptors.add(InterceptorsWrapper(onRequest: (_, __) { sent = true; }));
    addTearDown(() => dio.close(force: true));
    final repository = AccountSafetyRepository(dio, credentials, actorId: 66, currentActor: () => 66);
    final rejected = expectLater(repository.eraseAccount(), throwsStateError);
    Stage6SecureSessionStore.instance.beginSessionChange();
    credentials.pending.complete(Options(headers: {'Authorization': 'Bearer synthetic-only'}));
    await rejected; expect(sent, isFalse);
  });
}
