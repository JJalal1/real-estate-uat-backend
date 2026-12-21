import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:real_estate_mobile/core/network/api_client.dart';
import 'package:real_estate_mobile/core/network/private_acceptance.dart';
import 'package:real_estate_mobile/core/firebase/firebase_signals.dart';
import 'package:real_estate_mobile/core/widgets/public_policy_links.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/account/presentation/auth_gate.dart';

class _GuestAuth extends AuthController {
  @override
  Future<AuthUser?> build() async => null;
}

void main() {
  tearDown(() => debugDefaultTargetPlatformOverride = null);

  test('public Android resolves only the pinned Doha API without Google or diagnostics', () {
    debugDefaultTargetPlatformOverride = TargetPlatform.android;
    expect(ApiEnvironmentConfig.environment, 'production');
    expect(ApiEnvironmentConfig.resolveBaseUrl(),
        '${ApiEnvironmentConfig.androidPublicOrigin}/api');
    expect(privateAcceptanceEnabled, isFalse);
    expect(privateGoogleEnabled, isFalse);
    final scope = ProviderContainer();
    addTearDown(scope.dispose);
    expect(scope.read(privateAcceptanceProvider), isNull);
    expect(FirebaseSignals.debugAppCheck, isFalse);
    expect(FirebaseSignals.acceptanceSmoke, isFalse);
  });

  test('public profile rejects Frankfurt preview HTTP credentials and unrelated origins', () {
    debugDefaultTargetPlatformOverride = TargetPlatform.android;
    for (final api in [
      'https://real-estate-uat-api-frankfurt.onrender.com/api',
      'https://app.aqariye.com/api',
      'https://unrelated.run.app/api',
      'http://aqari-android-api-focs2w5m6q-ww.a.run.app/api',
      'https://user:pass@aqari-android-api-focs2w5m6q-ww.a.run.app/api',
      'https://aqariye.com/api',
    ]) {
      expect(() => ApiEnvironmentConfig.resolveBaseUrl(baseUrlOverride: api),
          throwsStateError, reason: api);
    }
  });

  test('iOS and desktop retain the primary production origin', () {
    for (final platform in [TargetPlatform.iOS, TargetPlatform.windows]) {
      debugDefaultTargetPlatformOverride = platform;
      expect(ApiEnvironmentConfig.resolveBaseUrl(baseUrlOverride: 'https://aqariye.com/api'),
          'https://aqariye.com/api');
      expect(() => ApiEnvironmentConfig.resolveBaseUrl(), throwsStateError);
    }
  });

  test('public mobile API does not change the canonical sharing origin', () {
    expect(ApiEnvironmentConfig.resolveProductionShareOrigin().origin,
        'https://aqariye.com');
  });

  testWidgets('account deletion stays inside native account authorization without Google', (tester) async {
    final previousPlatform = debugDefaultTargetPlatformOverride;
    debugDefaultTargetPlatformOverride = TargetPlatform.android;
    try {
    final router = GoRouter(routes: [
      GoRoute(path: '/', builder: (context, _) => Scaffold(body: TextButton(
        onPressed: () => PublicPolicyLinks.open(context, '/account-deletion'),
        child: const Text('Open safety')))),
      GoRoute(path: '/account-safety', builder: (_, __) => const Stage6AuthGate(
        requireActive: false, child: Text('Protected safety content'))),
    ]);
    addTearDown(router.dispose);
    await tester.pumpWidget(ProviderScope(overrides: [
      authControllerProvider.overrideWith(_GuestAuth.new),
    ], child: MaterialApp.router(routerConfig: router)));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Open safety'));
    await tester.pumpAndSettle();
    expect(find.text('سجّل الدخول أولاً'), findsOneWidget);
    expect(find.text('Protected safety content'), findsNothing);
    expect(tester.takeException(), isNull);
    await tester.pumpWidget(const SizedBox.shrink());
    } finally {
      debugDefaultTargetPlatformOverride = previousPlatform;
    }
  });
}
