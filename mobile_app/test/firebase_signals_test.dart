import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/firebase/firebase_signals.dart';

void main() {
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
