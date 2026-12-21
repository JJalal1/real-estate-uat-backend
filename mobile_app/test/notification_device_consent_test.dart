import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/local/stage6_secure_session_store.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/messages/data/notification_preference_repository.dart';
import 'package:real_estate_mobile/features/messages/data/push_registration_repository.dart';
import 'package:real_estate_mobile/features/messages/presentation/notification_preferences_screen.dart';

class _Auth extends AuthController {
  @override
  Future<AuthUser?> build() async => AuthUser.fromJson({
    'id': 6, 'name': 'Synthetic device test', 'roles': ['registered_user'],
  });
  void changeActor() => state = AsyncData(AuthUser.fromJson({
    'id': 7, 'name': 'Another synthetic account', 'roles': ['registered_user'],
  }));
}

class _Push extends PushRegistrationRepository {
  _Push() : super(Dio(), AuthRepository(Dio()));
  int enables = 0;
  int disables = 0;
  Completer<bool>? pending;
  bool result = true;
  bool fail = false;

  @override
  Future<bool> requestAndRegister() async {
    enables++;
    if (fail) throw StateError('synthetic private failure');
    if (pending != null) return pending!.future;
    return result;
  }

  @override
  Future<void> disable() async { disables++; }
}

Future<void> _show(WidgetTester tester, _Push push,
    {bool configured = true, _Auth? auth}) async {
  tester.view.physicalSize = const Size(1080, 2400);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);
  await tester.pumpWidget(ProviderScope(overrides: [
    authControllerProvider.overrideWith(() => auth ?? _Auth()),
    notificationPreferencesProvider.overrideWith((_) async =>
      NotificationPreferences.fromJson(const {})),
    pushCapabilityProvider.overrideWith((_) async => configured),
    pushRegistrationRepositoryProvider.overrideWithValue(push),
  ], child: const MaterialApp(home: NotificationPreferencesScreen())));
  await tester.pumpAndSettle();
}

void main() {
  const enable = 'تفعيل إشعارات هذا الجهاز';
  const disable = 'إيقاف إشعارات هذا الجهاز';

  testWidgets('registration requires an explicit tap and a successful receipt', (tester) async {
    final push = _Push();
    await _show(tester, push);
    expect(push.enables, 0);
    await tester.ensureVisible(find.text(enable));
    await tester.tap(find.text(enable));
    await tester.pumpAndSettle();
    expect(push.enables, 1);
    expect(find.text('تم تفعيل إشعارات هذا الجهاز.'), findsOneWidget);
    await tester.ensureVisible(find.text(disable));
    await tester.tap(find.text(disable));
    await tester.pumpAndSettle();
    expect(push.disables, 1);
    expect(find.text('تم إيقاف إشعارات هذا الجهاز.'), findsOneWidget);
  });

  testWidgets('missing provider hides controls without requesting permission', (tester) async {
    final push = _Push();
    await _show(tester, push, configured: false);
    expect(find.text(enable), findsNothing);
    expect(find.text(disable), findsNothing);
    expect(push.enables, 0);
  });

  testWidgets('this Android delivery leaves the iOS preference UI unchanged', (tester) async {
    debugDefaultTargetPlatformOverride = TargetPlatform.iOS;
    try {
      final push = _Push();
      await _show(tester, push);
      expect(find.text(enable), findsNothing);
      expect(find.text(disable), findsNothing);
      expect(push.enables, 0);
    } finally {
      // Widget invariants run before test tearDown callbacks.
      debugDefaultTargetPlatformOverride = null;
    }
  });

  testWidgets('denied consent never reports a successful registration', (tester) async {
    final push = _Push()..result = false;
    await _show(tester, push);
    await tester.ensureVisible(find.text(enable));
    await tester.tap(find.text(enable));
    await tester.pumpAndSettle();
    expect(find.text('تم تفعيل إشعارات هذا الجهاز.'), findsNothing);
    expect(find.textContaining('لم يتم تفعيل إشعارات الجهاز.'), findsOneWidget);
  });

  testWidgets('a pending request blocks duplicate taps and late session receipts', (tester) async {
    final push = _Push()..pending = Completer<bool>();
    await _show(tester, push);
    await tester.ensureVisible(find.text(enable));
    await tester.tap(find.text(enable));
    await tester.pump();
    await tester.tap(find.text(enable));
    await tester.pump();
    expect(push.enables, 1);
    Stage6SecureSessionStore.instance.beginSessionChange();
    push.pending!.complete(true);
    await tester.pumpAndSettle();
    expect(find.text('تم تفعيل إشعارات هذا الجهاز.'), findsNothing);
  });

  testWidgets('provider failure shows a safe retry message', (tester) async {
    final push = _Push()..fail = true;
    await _show(tester, push);
    await tester.ensureVisible(find.text(enable));
    await tester.tap(find.text(enable));
    await tester.pumpAndSettle();
    expect(find.text('تعذر تحديث إشعارات الجهاز. حاول مجددًا.'), findsOneWidget);
    expect(find.textContaining('synthetic private failure'), findsNothing);
    expect(tester.takeException(), isNull);
  });

  testWidgets('a late device receipt cannot appear in another account screen', (tester) async {
    final auth = _Auth();
    final push = _Push()..pending = Completer<bool>();
    await _show(tester, push, auth: auth);
    await tester.ensureVisible(find.text(enable));
    await tester.tap(find.text(enable));
    await tester.pump();
    auth.changeActor();
    await tester.pump();
    push.pending!.complete(true);
    await tester.pumpAndSettle();
    expect(find.text('تم تفعيل إشعارات هذا الجهاز.'), findsNothing);
    expect(push.enables, 1);
    expect(tester.takeException(), isNull);
  });
}
