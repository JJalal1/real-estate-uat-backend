import 'dart:math';

import 'package:dio/dio.dart';

const aiOperationHeader = 'X-Aqari-AI-Operation';
final _random = Random.secure();
final _meteredPaths = RegExp(
  r'^/api/(?:ai/(?:search|property-matches|transcribe|listing-draft|listing-fields|listing-description)|properties/[1-9]\d{0,13}/ask)$',
);

String newAiOperationId() => List.generate(
  16,
  (_) => _random.nextInt(256).toRadixString(16).padLeft(2, '0'),
).join();

class AiOperationInterceptor extends Interceptor {
  AiOperationInterceptor(this.apiOrigin);

  final String apiOrigin;

  @override
  void onRequest(RequestOptions options, RequestInterceptorHandler handler) {
    final url = options.uri;
    final data = options.data;
    if (options.method == 'POST' &&
        url.origin == apiOrigin &&
        _meteredPaths.hasMatch(url.path) &&
        !(url.path == '/api/ai/listing-draft' &&
            data is Map &&
            data['mode'] == 'copy') &&
        !(url.path == '/api/ai/property-matches' &&
            data is Map &&
            data['mode'] == 'lexical')) {
      options.headers.putIfAbsent(aiOperationHeader, newAiOperationId);
    }
    handler.next(options);
  }
}

String? aiFeatureQuotaMessage(Object error) {
  if (error is! DioException || error.response?.statusCode != 429) return null;
  final data = error.response?.data;
  if (data is! Map || data['code'] != 'ai_feature_quota_exceeded') return null;
  return _quotaMessage(data['feature']);
}

String? _quotaMessage(Object? feature) {
  final details = switch (feature) {
    'smart_search' => (
      'من البحث الذكي',
      'يمكنك متابعة البحث العادي واستخدام الفلاتر.',
    ),
    'semantic_search' => (
      'من البحث حسب المعنى',
      'يمكنك متابعة البحث العادي واستخدام الفلاتر.',
    ),
    'voice_transcription' => ('من تفريغ الصوت', 'يمكنك كتابة النص يدويًا.'),
    'listing_assistant' => (
      'من تجهيز الإعلان',
      'يمكنك تعبئة بيانات إعلانك يدويًا.',
    ),
    'listing_description' => (
      'من إنشاء الوصف وتحسينه',
      'يمكنك كتابة الوصف وتعديله يدويًا.',
    ),
    'property_question' => (
      'من سؤال العقار',
      'يمكنك مراجعة تفاصيل العقار أو التواصل مع المعلن.',
    ),
    _ => null,
  };
  if (details == null) return null;
  return 'استخدمت محاولاتك الخمس اليوم ${details.$1}. '
      'تتجدد الحصة عند منتصف الليل بتوقيت اليمن. ${details.$2}';
}
