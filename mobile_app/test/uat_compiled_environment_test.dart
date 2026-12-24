import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/network/api_client.dart';

void main() {
  test('compiled Doha iOS UAT uses the approved API without a legacy host', () {
    expect(ApiEnvironmentConfig.environment, 'uat');
    expect(
      ApiEnvironmentConfig.configuredBaseUrl,
      'https://aqariye.com/api',
    );
    expect(
      ApiEnvironmentConfig.resolveBaseUrl(),
      'https://aqariye.com/api',
    );
    final origin = Uri.parse(ApiEnvironmentConfig.resolveBaseUrl());
    expect(origin.scheme, 'https');
    expect(origin.host, 'aqariye.com');
    expect(origin.path, '/api');
    expect(origin.hasQuery, isFalse);
    expect(origin.hasFragment, isFalse);
    expect(ApiEnvironmentConfig.isUat, isTrue);
    expect(
      ApiEnvironmentConfig.connectTimeoutFor(),
      const Duration(seconds: 75),
    );
  });
}
