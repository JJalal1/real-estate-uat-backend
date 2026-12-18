import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/network/api_client.dart';
import 'package:real_estate_mobile/core/network/legal_documents.dart';
import 'package:real_estate_mobile/router/app_deep_links.dart';

void main() {
  test('local API configuration still accepts the loopback development URL',
      () {
    expect(
      ApiEnvironmentConfig.resolveBaseUrl(
        environmentOverride: 'local',
        baseUrlOverride: 'http://127.0.0.1:8000/api',
      ),
      'http://127.0.0.1:8000/api',
    );
    expect(
      ApiEnvironmentConfig.connectTimeoutFor('local'),
      const Duration(seconds: 15),
    );
  });

  test('UAT requires HTTPS non-loopback API and allows cold-start timeout', () {
    expect(
      ApiEnvironmentConfig.resolveBaseUrl(
        environmentOverride: 'uat',
        baseUrlOverride: 'https://uat.example.test/api/',
      ),
      'https://uat.example.test/api',
    );
    expect(
      ApiEnvironmentConfig.connectTimeoutFor('uat'),
      const Duration(seconds: 75),
    );
    expect(
      ApiEnvironmentConfig.receiveTimeoutFor('uat'),
      const Duration(seconds: 45),
    );
    expect(
      () => ApiEnvironmentConfig.resolveBaseUrl(
        environmentOverride: 'uat',
        baseUrlOverride: 'http://uat.example.test/api',
      ),
      throwsStateError,
    );
    expect(
      () => ApiEnvironmentConfig.resolveBaseUrl(
        environmentOverride: 'uat',
        baseUrlOverride: 'https://127.0.0.1/api',
      ),
      throwsStateError,
    );
  });

  test('UAT deployment source never embeds cloud secrets', () {
    final filesystems = File('../backend-api-runtime/config/filesystems.php')
        .readAsStringSync();
    final services =
        File('../backend-api-runtime/config/services.php').readAsStringSync();

    expect(filesystems, contains("env('AWS_SECRET_ACCESS_KEY')"));
    expect(filesystems, isNot(contains('AWS_SECRET_ACCESS_KEY=')));
    expect(services, contains("env('UAT_TEST_OTP_CODE')"));
    expect(services, isNot(contains('UAT_TEST_OTP_CODE=')));
  });
  test('production fixes the Doha API origin while UAT retains its contract', () {
    for (final host in [
      'legacy.onrender.com',
      'legacy.supabase.co',
      'preview.example.test',
      'aqariye.com:8443',
      'aqariye.com.',
    ]) {
      expect(
        () => ApiEnvironmentConfig.resolveBaseUrl(
          environmentOverride: 'production',
          baseUrlOverride: 'https://$host/api',
        ),
        throwsStateError,
      );
    }

    expect(
      ApiEnvironmentConfig.resolveBaseUrl(
        environmentOverride: 'production',
        baseUrlOverride: 'https://aqariye.com/api/',
      ),
      'https://aqariye.com/api',
    );
    expect(
      ApiEnvironmentConfig.resolveBaseUrl(
        environmentOverride: 'uat',
        baseUrlOverride: 'https://legacy.onrender.com/api',
      ),
      'https://legacy.onrender.com/api',
    );
  });

  test('production only accepts the approved sharing and legal origin', () {
    expect(
      ApiEnvironmentConfig.resolveProductionShareOrigin('https://aqariye.com/'),
      Uri.parse('https://aqariye.com'),
    );
    expect(
      ApiEnvironmentConfig.resolveProductionShareOrigin(''),
      Uri.parse('https://aqariye.com'),
    );
    for (final url in [
      'https://legacy.onrender.com',
      'https://preview.example.test',
      'https://aqariye.com/api',
      'https://aqariye.com:8443',
      'https://aqariye.com?ref=preview',
    ]) {
      expect(
        () => ApiEnvironmentConfig.resolveProductionShareOrigin(url),
        throwsStateError,
      );
    }
  });

  if (ApiEnvironmentConfig.isProduction) {
    test('compiled release uses one origin for the API, links and documents', () {
      expect(ApiEnvironmentConfig.resolveBaseUrl(), 'https://aqariye.com/api');
      expect(publicLegalOrigin(), Uri.parse('https://aqariye.com'));
      final link = propertyPublicShareLink(42);
      expect(link.toString(), 'https://aqariye.com/l/properties/42');
      expect(internalLocationForAppLink(link), '/properties/42');
      expect(
        LegalDocumentLocation.fromUri(Uri.parse('https://aqariye.com/legal/ai'))
            ?.key,
        'ai',
      );
    });
  }
}
