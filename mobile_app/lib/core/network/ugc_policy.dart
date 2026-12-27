import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../local/stage6_secure_session_store.dart';

const ugcPolicyRequiredMessage =
    'وافق على شروط الاستخدام وقواعد النشر قبل المتابعة. يمكنك متابعة التصفح.';
const ugcPolicyInlinePrompt = 'ugc_policy_inline_prompt';
const _ugcPolicyEpoch = 'ugc_policy_epoch';

class UgcPolicyPrompt {
  const UgcPolicyPrompt(
    this.id,
    this.version,
    this.terms,
    this.rules,
    this.epoch,
  );

  final String id, version;
  final Uri terms, rules;
  final int epoch;

  static UgcPolicyPrompt? fromFailure(Object failure) {
    if (failure is! DioException || failure.response?.statusCode != 428) return null;
    final data = failure.response?.data;
    final epoch = failure.requestOptions.extra[_ugcPolicyEpoch];
    if (data is! Map || data['code'] != 'ugc_policy_acceptance_required' ||
        epoch is! int || epoch != Stage6SecureSessionStore.instance.sessionEpoch) {
      return null;
    }
    return parse(data['policy'], epoch);
  }

  static UgcPolicyPrompt? parse(Object? value, int epoch) {
    if (value is! Map) return null;
    final id = value['id'], version = value['version'];
    final terms = _https(value['terms_url']),
        rules = _https(value['rules_url']);
    if (id is! String ||
        !RegExp(r'^[a-f0-9]{64}$').hasMatch(id) ||
        version is! String ||
        version.isEmpty ||
        version.length > 80 ||
        terms == null ||
        rules == null) {
      return null;
    }
    return UgcPolicyPrompt(id, version, terms, rules, epoch);
  }

  static Uri? _https(Object? value) {
    final uri = value is String ? Uri.tryParse(value) : null;
    return uri != null &&
            uri.scheme == 'https' &&
            uri.host.isNotEmpty &&
            uri.userInfo.isEmpty
        ? uri
        : null;
  }
}

final ugcPolicyPromptProvider = StateProvider<UgcPolicyPrompt?>((ref) => null);

class UgcPolicyInterceptor extends Interceptor {
  UgcPolicyInterceptor(this._dio, this._prompt);

  final Dio _dio;
  final void Function(UgcPolicyPrompt) _prompt;
  static final _post = RegExp(
    r'^/api/(?:properties(?:/\d+(?:/submit|/comments|/conversation)?)?|'
    r'brokers/\d+/conversation|messages/threads/\d+/messages|broker/profile/photo|'
    r'listing-editor-drafts/[^/]+/(?:images/[^/]+|uploads/[^/]+(?:/(?:offset|complete))?))$',
  );
  static final _put = RegExp(
    r'^/api/(?:listing-editor-drafts/[^/]+|advertisers/\d+/rating)$',
  );
  static final _patch = RegExp(r'^/api/(?:comments/\d+|broker/profile)$');
  int? _checkedEpoch;
  DateTime? _checkedAt;

  @override
  void onRequest(
    RequestOptions options,
    RequestInterceptorHandler handler,
  ) async {
    if (options.uri.origin != Uri.parse(_dio.options.baseUrl).origin) {
      handler.next(options);
      return;
    }
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    options.extra[_ugcPolicyEpoch] = epoch;
    options.headers['X-Aqari-UGC'] = '1';
    final path = options.uri.path;
    final gated = switch (options.method) {
      'POST' => _post.hasMatch(path),
      'PUT' => _put.hasMatch(path),
      'PATCH' => _patch.hasMatch(path),
      _ => false,
    };
    final fresh =
        _checkedEpoch == epoch &&
        _checkedAt != null &&
        DateTime.now().difference(_checkedAt!) < const Duration(seconds: 45);
    if (!gated || fresh || options.headers['Authorization'] == null) {
      handler.next(options);
      return;
    }
    try {
      final response = await _dio.get<Map<String, dynamic>>(
        '/account/ugc-policy',
        options: Options(
          headers: {'Authorization': options.headers['Authorization']},
        ),
        cancelToken: options.cancelToken,
      );
      if (epoch != Stage6SecureSessionStore.instance.sessionEpoch) {
        handler.reject(
          DioException(requestOptions: options, type: DioExceptionType.cancel),
        );
        return;
      }
      final data = response.data?['data'];
      if (data is Map && data['accepted'] == false) {
        handler.reject(
          DioException.badResponse(
            statusCode: 428,
            requestOptions: options,
            response: Response(
              requestOptions: options,
              statusCode: 428,
              data: {
                'code': 'ugc_policy_acceptance_required',
                'message': ugcPolicyRequiredMessage,
                'policy': data['policy'],
              },
            ),
          ),
          true,
        );
        return;
      }
      _checkedEpoch = epoch;
      _checkedAt = DateTime.now();
      handler.next(options);
    } on DioException catch (error) {
      if (epoch == Stage6SecureSessionStore.instance.sessionEpoch &&
          error.response?.statusCode == 404) {
        // The preceding server release has no policy endpoint.
        _checkedEpoch = epoch;
        _checkedAt = DateTime.now();
        handler.next(options);
      } else {
        handler.reject(error.copyWith(requestOptions: options));
      }
    }
  }

  @override
  void onError(DioException err, ErrorInterceptorHandler handler) {
    final data = err.response?.data;
    final epoch = err.requestOptions.extra[_ugcPolicyEpoch];
    if (err.response?.statusCode == 428 &&
        data is Map &&
        data['code'] == 'ugc_policy_acceptance_required' &&
        epoch is int &&
        epoch == Stage6SecureSessionStore.instance.sessionEpoch) {
      _checkedAt = null;
      final policy = UgcPolicyPrompt.fromFailure(err);
      if (policy != null && err.requestOptions.extra[ugcPolicyInlinePrompt] != true) {
        _prompt(policy);
      }
    }
    handler.next(err);
  }
}
