import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/network/ai_feature_quota.dart';
import 'package:real_estate_mobile/core/network/api_error_message.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/features/discovery/data/ai_repository.dart';

class _SyntheticAuth extends AuthRepository {
  _SyntheticAuth(super.dio);

  @override
  Future<Options> requiredAuthOptions() async =>
      Options(headers: {'Authorization': 'Bearer synthetic-quota-account'});
}

DioException _quota(
  RequestOptions request,
  String feature, {
  int status = 429,
}) => DioException.badResponse(
  statusCode: status,
  requestOptions: request,
  response: Response<Map<String, dynamic>>(
    requestOptions: request,
    statusCode: status,
    data: {'code': 'ai_feature_quota_exceeded', 'feature': feature},
  ),
);

void main() {
  test(
    'AI operation IDs are stable on a retry and limited to first-party AI routes',
    () async {
      final dio = Dio(BaseOptions(baseUrl: 'https://aqari.synthetic.test/api'));
      addTearDown(dio.close);
      final seen = <RequestOptions>[];
      dio.interceptors.addAll([
        AiOperationInterceptor('https://aqari.synthetic.test'),
        InterceptorsWrapper(
          onRequest: (request, handler) {
            seen.add(request);
            handler.resolve(Response(requestOptions: request, statusCode: 200));
          },
        ),
      ]);
      final first = await dio.post('/ai/search', data: {'message': 'اختبار'});
      final operation = first.requestOptions.headers[aiOperationHeader];
      expect(operation, matches(RegExp(r'^[a-f0-9]{32}$')));
      await dio.fetch(first.requestOptions);
      expect(seen.last.headers[aiOperationHeader], operation);
      await dio.post('/properties/42/ask', data: {'question': 'أين يقع؟'});
      expect(
        seen.last.headers[aiOperationHeader],
        matches(RegExp(r'^[a-f0-9]{32}$')),
      );
      expect(seen.last.headers[aiOperationHeader], isNot(operation));
      await dio.post('/ai/listing-draft', data: {'mode': 'copy'});
      await dio.post('/ai/property-matches', data: {'mode': 'lexical'});
      await dio.post('/support/cases/42/assistant-reply');
      await dio.post('https://foreign.synthetic.test/api/ai/search');
      for (final request in seen.skip(3)) {
        expect(request.headers[aiOperationHeader], isNull);
      }
    },
  );

  test(
    'all six daily quota messages include their feature and a manual alternative',
    () {
      const features = {
        'smart_search': 'البحث الذكي',
        'semantic_search': 'البحث حسب المعنى',
        'voice_transcription': 'تفريغ الصوت',
        'listing_assistant': 'تجهيز الإعلان',
        'listing_description': 'إنشاء الوصف',
        'property_question': 'سؤال العقار',
      };
      final request = RequestOptions(path: '/test');
      for (final entry in features.entries) {
        final text = friendlyApiError(_quota(request, entry.key));
        expect(text, contains('محاولاتك الخمس'));
        expect(text, contains(entry.value));
        expect(text, contains('يمكنك'));
      }
      expect(aiFeatureQuotaMessage(_quota(request, 'unknown')), isNull);
      expect(
        aiFeatureQuotaMessage(_quota(request, 'smart_search', status: 403)),
        isNull,
      );
    },
  );

  test(
    'description quota reaches the editor without replacing the provider cooldown',
    () async {
      final dio = Dio(BaseOptions(baseUrl: 'https://aqari.synthetic.test/api'));
      addTearDown(dio.close);
      dio.interceptors.add(
        InterceptorsWrapper(
          onRequest: (request, handler) {
            handler.reject(_quota(request, 'listing_description'));
          },
        ),
      );
      final repository = AiRepository(dio, _SyntheticAuth(dio));
      await expectLater(
        repository.description({'type': 'house'}),
        throwsA(
          isA<DioException>().having(
            friendlyApiError,
            'message',
            contains('كتابة الوصف وتعديله يدويًا'),
          ),
        ),
      );
      expect(repository.descriptionRetryAt, isNull);
    },
  );
}
