import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/firebase/firebase_signals.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test(
    'optional Firebase acceptance sends only fixed signals and durations',
    () async {
      const bridge = MethodChannel('real_estate/firebase_signals');
      final messenger =
          TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
      final calls = <MethodCall>[];
      messenger.setMockMethodCallHandler(bridge, (call) async {
        calls.add(call);
        if (call.method == 'appCheckDebugConfig') {
          return {'projectId': 'synthetic-uat'};
        }
        return call.method != 'error';
      });
      addTearDown(() => messenger.setMockMethodCallHandler(bridge, null));
      final smoke = await FirebaseSignals.runAcceptanceSmoke();
      if (FirebaseSignals.acceptanceSmoke) {
        expect(smoke, (analytics: true, crashlytics: false, performance: true));
        expect(
          {for (final call in calls) call.method: call.arguments},
          {
            'event': {'signal': 'aqer_uat_smoke'},
            'error': {'signal': 'aqer_uat_smoke'},
            'trace': {'signal': 'aqer_uat_smoke', 'milliseconds': 1},
          },
        );
      } else {
        expect(smoke, isNull);
        expect(calls, isEmpty);
      }
      calls.clear();
      final config = await FirebaseSignals.loadDebugConfiguration();
      if (FirebaseSignals.debugAppCheck) {
        expect(config, {'projectId': 'synthetic-uat'});
        expect(await FirebaseSignals.proof(), isNull);
        expect(calls.single.method, 'appCheckDebugConfig');
        expect(calls.single.arguments, isEmpty);
      } else {
        expect(config, isNull);
        expect(calls, isEmpty);
      }
    },
  );

  test('performance names stay fixed even for notification IDs', () {
    expect(
      FirebaseSignalsInterceptor.classify('POST', '/notifications/83/open'),
      FirebaseSignal.opened,
    );
    expect(
      FirebaseSignalsInterceptor.classify('POST', '/notifications/9/open'),
      FirebaseSignal.opened,
    );
    expect(
      FirebaseSignalsInterceptor.classify(
        'POST',
        '/broker/listings/availability',
      ),
      FirebaseSignal.availability,
    );
    expect(
      FirebaseSignalsInterceptor.classify('GET', '/notifications'),
      FirebaseSignal.inbox,
    );
  });

  test(
    'private messages, login, documents and receivables are excluded from Firebase metrics',
    () {
      for (final path in [
        '/auth/login',
        '/messages/threads/17',
        '/account/verification/documents',
        '/finance/receivables/31',
        '/notifications/secret/open',
        '/notifications/31/open?token=secret',
      ]) {
        expect(FirebaseSignalsInterceptor.classify('POST', path), isNull);
        expect(FirebaseSignalsInterceptor.classify('GET', path), isNull);
      }
    },
  );
}
