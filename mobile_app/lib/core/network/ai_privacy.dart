import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../local/stage6_secure_session_store.dart';

class AiConsentPrompt {
  const AiConsentPrompt({required this.epoch, required this.purpose});

  final int epoch;
  final String purpose;
}

final aiConsentNeededProvider = StateProvider<AiConsentPrompt?>((ref) => null);
final aiAnswerReceiptProvider = StateProvider<({String reference, int epoch})?>(
  (ref) => null,
);

final _receiptPattern = RegExp(
  r'^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$',
);
final _purposePattern = RegExp(r'^[a-z_]{1,30}$');

String? validAiReceipt(Object? value) =>
    value is String && _receiptPattern.hasMatch(value) ? value : null;

String? validAiPurpose(Object? value) =>
    value is String && _purposePattern.hasMatch(value) ? value : null;

class AiPrivacyInterceptor extends Interceptor {
  AiPrivacyInterceptor(this._origin, this._consent, this._receipt);
  final String _origin;
  final void Function(AiConsentPrompt) _consent;
  final void Function(String, int) _receipt;

  @override
  void onRequest(RequestOptions options, RequestInterceptorHandler handler) {
    if (options.uri.origin == _origin &&
        options.headers.keys.any(
          (key) => key.toLowerCase() == 'authorization',
        )) {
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
    final consent = data is Map ? data['consent'] : null;
    final purpose = consent is Map ? validAiPurpose(consent['purpose']) : null;
    if (epoch != null &&
        err.response?.statusCode == 428 &&
        data is Map &&
        data['code'] == 'ai_consent_required' &&
        purpose != null) {
      _consent(AiConsentPrompt(epoch: epoch, purpose: purpose));
    }
    handler.next(err);
  }

  @override
  void onResponse(
    Response<dynamic> response,
    ResponseInterceptorHandler handler,
  ) {
    final epoch = _epoch(response.requestOptions);
    final payload = response.data;
    final data = payload is Map ? payload['data'] : null;
    final receipt = data is Map ? validAiReceipt(data['ai_receipt']) : null;
    if (epoch != null && receipt != null) _receipt(receipt, epoch);
    handler.next(response);
  }
}
