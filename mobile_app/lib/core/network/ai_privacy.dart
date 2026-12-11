import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../local/stage6_secure_session_store.dart';

final aiConsentNeededProvider = StateProvider<int?>((ref) => null);
final aiAnswerReceiptProvider = StateProvider<({String reference, int epoch})?>(
  (ref) => null,
);

final _receiptPattern = RegExp(
  r'^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$',
);

String? validAiReceipt(Object? value) =>
    value is String && _receiptPattern.hasMatch(value) ? value : null;

class AiPrivacyInterceptor extends Interceptor {
  AiPrivacyInterceptor(this._origin, this._consent, this._receipt);
  final String _origin;
  final void Function(int) _consent;
  final void Function(String, int) _receipt;

  @override
  void onRequest(RequestOptions options, RequestInterceptorHandler handler) {
    if (options.uri.origin == _origin &&
        options.headers.keys
            .any((key) => key.toLowerCase() == 'authorization')) {
      options.extra['aqariAiSession'] =
          Stage6SecureSessionStore.instance.sessionEpoch;
    }
    handler.next(options);
  }

  int? _epoch(RequestOptions options) {
    final epoch = options.extra['aqariAiSession'];
    return epoch is int &&
            epoch == Stage6SecureSessionStore.instance.sessionEpoch
        ? epoch
        : null;
  }

  @override
  void onError(DioException err, ErrorInterceptorHandler handler) {
    final epoch = _epoch(err.requestOptions);
    final data = err.response?.data;
    if (epoch != null &&
        err.response?.statusCode == 428 &&
        data is Map &&
        data['code'] == 'ai_consent_required') {
      _consent(epoch);
    }
    handler.next(err);
  }

  @override
  void onResponse(
      Response<dynamic> response, ResponseInterceptorHandler handler) {
    final epoch = _epoch(response.requestOptions);
    final payload = response.data;
    final data = payload is Map ? payload['data'] : null;
    final receipt = data is Map ? validAiReceipt(data['ai_receipt']) : null;
    if (epoch != null && receipt != null) _receipt(receipt, epoch);
    handler.next(response);
  }
}
