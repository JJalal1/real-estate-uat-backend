import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/release/release_gate.dart';

void main() {
  test('official HTTPS Play Store release destination is accepted', () {
    final uri = verifiedAndroidStoreUri(
      'https://play.google.com/store/apps/details?id=com.example.aqer',
    );
    expect(uri?.host, 'play.google.com');
    expect(uri?.queryParameters['id'], 'com.example.aqer');
  });

  test('official market destination can open Play Store app', () {
    expect(
      verifiedAndroidStoreUri('market://details?id=com.example.aqer')?.scheme,
      'market',
    );
  });

  test('rejects arbitrary web hosts, insecure and dangerous schemes', () {
    for (final url in [
      'https://play.google.com.evil.test/store/apps/details?id=a',
      'https://example.test/store/apps/details?id=a',
      'http://play.google.com/store/apps/details?id=a',
      'javascript:alert(1)',
      'intent://details?id=a',
      'file:///private/settings',
      'https://user:password@play.google.com/store/apps/details?id=a',
      'https://play.google.com/store/apps/details?id=a#other',
      'https://play.google.com/store/apps/details',
      'market://other?id=a',
      'market://details?id=',
    ]) {
      expect(verifiedAndroidStoreUri(url), isNull, reason: url);
    }
  });

  test('release payloads without valid store URI remain non-clickable', () {
    expect(verifiedAndroidStoreUri(null), isNull);
    expect(verifiedAndroidStoreUri(''), isNull);
    expect(verifiedAndroidStoreUri(0), isNull);
  });

  test('update destination must match this package without alternate ports or duplicate IDs', () {
    for (final url in [
      'https://play.google.com:444/store/apps/details?id=com.example.aqer',
      'market://details:444?id=com.example.aqer',
      'https://play.google.com/store/apps/details?id=com.example.aqer&id=other',
      'https://play.google.com/store/apps/details?id=other',
    ]) {
      expect(verifiedAndroidStoreUri(url, expectedPackage: 'com.example.aqer'), isNull, reason: url);
    }
    expect(verifiedAndroidStoreUri('https://play.google.com/store/apps/details?id=com.example.aqer',
      expectedPackage: 'com.example.aqer'), isNotNull);
  });

  test('iOS updates open only the pinned App Store product or TestFlight invite', () {
    Uri? verified(Object? url) => verifiedIosStoreUri(
          url,
          expectedAppId: '123456789',
          expectedTestFlightCode: 'aBcD1234',
        );

    expect(
      verified('https://apps.apple.com/ye/app/%D8%B9%D9%82%D8%A7%D8%B1/id123456789')
          ?.toString(),
      'https://apps.apple.com/ye/app/id123456789',
    );
    expect(
      verified('https://testflight.apple.com/join/aBcD1234')?.toString(),
      'https://testflight.apple.com/join/aBcD1234',
    );
    for (final url in [
      'http://apps.apple.com/app/id123456789',
      'https://apps.apple.com.example.com/app/id123456789',
      'https://user@apps.apple.com/app/id123456789',
      'https://apps.apple.com:444/app/id123456789',
      'https://apps.apple.com/app/id123456789?redirect=anything',
      'https://apps.apple.com/app/id123456789#fragment',
      'https://apps.apple.com/app/id234567890',
      'https://apps.apple.com/search/id123456789',
      'https://testflight.apple.com/join/other123',
      'https://play.google.com/store/apps/details?id=com.aqer.yemen.uat',
    ]) {
      expect(verified(url), isNull, reason: url);
    }
    expect(
      verifiedIosStoreUri(
        'https://apps.apple.com/app/id123456789',
        expectedAppId: '',
        expectedTestFlightCode: '',
      ),
      isNull,
    );
  });
}
