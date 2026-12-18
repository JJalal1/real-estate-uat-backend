import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/network/api_error_message.dart';

void main() {
  DioException limited({String? retryAfter, int status = 429}) {
    final request = RequestOptions(path: '/listing-editor-drafts/test');
    return DioException(
      requestOptions: request,
      type: DioExceptionType.badResponse,
      response: Response<Map<String, dynamic>>(
        requestOptions: request,
        statusCode: status,
        data: const {'message': 'Too Many Attempts.'},
        headers: Headers.fromMap({
          if (retryAfter != null) 'retry-after': [retryAfter],
        }),
      ),
    );
  }

  test('rate limit tells the user the server-provided wait', () {
    expect(friendlyApiError(limited(retryAfter: '50')), contains('50 ثانية'));
  });

  test('HTTP-date rate limit displays a remaining wait', () {
    final now = DateTime.utc(2026, 12, 10);
    final retryAt = now.add(const Duration(seconds: 50));
    final message = friendlyApiError(
      limited(retryAfter: HttpDate.format(retryAt)), now: now,
    );
    expect(message, contains('انتظر 50 ثانية'));
  });

  test('missing or invalid retry values retain the Arabic fallback', () {
    for (final value in [null, '', 'invalid', '-1', '1.5']) {
      expect(friendlyApiError(limited(retryAfter: value)), contains('بعد قليل'));
    }
  });

  test('elapsed or zero waits do not instruct a negative wait', () {
    for (final value in ['0', 'Wed, 01 Jan 2020 00:00:00 GMT']) {
      final message = friendlyApiError(limited(retryAfter: value));
      expect(message, contains('يمكنك إعادة المحاولة الآن'));
      expect(message, isNot(contains('-')));
    }
  });

  test('retry header does not change access-denial semantics', () {
    expect(friendlyApiError(limited(retryAfter: '50', status: 401)),
        'انتهت جلسة الحساب أو لم يتم تسجيل الدخول.');
    expect(friendlyApiError(limited(retryAfter: '50', status: 403)),
        'ليس لديك صلاحية لتنفيذ هذه العملية.');
  });
}
