import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/network/ugc_policy.dart';

void main() {
  test('content is sent only after preflight and gets another prompt on an updated policy', () async {
    final dio = Dio(BaseOptions(
      baseUrl: 'https://api.example.test/api',
      headers: {'Authorization': 'Bearer synthetic-test-session'},
    ));
    addTearDown(dio.close);
    final adapter = _PolicyApi();
    final prompts = <UgcPolicyPrompt>[];
    dio.httpClientAdapter = adapter;
    dio.interceptors.add(UgcPolicyInterceptor(dio, prompts.add));

    Future<Response<dynamic>> write() => dio.post('/properties/42/comments',
      data: {'body': 'مدخل تجريبي'});
    final blocked = throwsA(isA<DioException>().having((e) => e.response?.statusCode, 'status', 428));

    await expectLater(write(), blocked);
    expect(adapter.requests, ['/api/account/ugc-policy']);
    expect(prompts.single.version, 'synthetic-1');
    expect(prompts.single.terms.scheme, 'https');

    adapter.accepted = true;
    expect((await write()).statusCode, 201);
    expect(adapter.requests.last, '/api/properties/42/comments');

    adapter.accepted = false;
    adapter.version = 'synthetic-2';
    await expectLater(write(), blocked);
    expect(prompts.last.version, 'synthetic-2');
    expect((await dio.get('/properties')).statusCode, 200);
  });

  test('listing writes reach the API without checking posting policy', () async {
    final dio = Dio(BaseOptions(
      baseUrl: 'https://api.example.test/api',
      headers: {'Authorization': 'Bearer synthetic-test-session'},
    ));
    addTearDown(dio.close);
    final adapter = _PolicyApi();
    final prompts = <UgcPolicyPrompt>[];
    dio.httpClientAdapter = adapter;
    dio.interceptors.add(UgcPolicyInterceptor(dio, prompts.add));

    const draft = '/listing-editor-drafts/synthetic-key';
    const writes = [
      ('PUT', draft),
      ('POST', '$draft/images/photo'),
      ('POST', '$draft/uploads/photo'),
      ('POST', '$draft/uploads/photo/offset'),
      ('POST', '$draft/uploads/photo/complete'),
      ('PUT', '$draft/video/files/video'),
      ('POST', '$draft/video/video/offset'),
      ('POST', '$draft/video/video/complete'),
      ('POST', '$draft/video/video/retry'),
      ('POST', '/properties'),
      ('POST', '/properties/42'),
      ('POST', '/properties/42/submit'),
    ];
    for (final (method, path) in writes) {
      final response = await dio.request<dynamic>(
        path,
        options: Options(method: method),
      );
      expect(response.statusCode, 200);
    }

    expect(adapter.requests, writes.map((route) => '/api${route.$2}'));
    expect(prompts, isEmpty);
    expect(adapter.accepted, isFalse);
  });

  test('older server policy responses still reach the editor inline', () async {
    final dio = Dio(BaseOptions(
      baseUrl: 'https://api.example.test/api',
      headers: {'Authorization': 'Bearer synthetic-test-session'},
    ));
    addTearDown(dio.close);
    final adapter = _PolicyApi()..legacyDraftGate = true;
    final prompts = <UgcPolicyPrompt>[];
    dio.httpClientAdapter = adapter;
    dio.interceptors.add(UgcPolicyInterceptor(dio, prompts.add));

    const draft = '/listing-editor-drafts/synthetic-key';
    final pendingSave = dio.put<dynamic>(
      draft,
      data: {'payload': {'title': 'مسودة اصطناعية'}},
      options: Options(extra: {ugcPolicyInlinePrompt: true}),
    );

    await expectLater(
      pendingSave,
      throwsA(isA<DioException>().having(
        UgcPolicyPrompt.fromFailure,
        'editor policy',
        isA<UgcPolicyPrompt>(),
      )),
    );
    expect(adapter.requests, ['/api$draft']);
    expect(prompts, isEmpty);
  });
}

class _PolicyApi implements HttpClientAdapter {
  final requests = <String>[];
  bool accepted = false;
  bool legacyDraftGate = false;
  String version = 'synthetic-1';

  Map<String, dynamic> get policy => {
    'id': 'a' * 64,
    'version': version,
    'terms_url': 'https://example.test/terms',
    'rules_url': 'https://example.test/rules',
  };

  @override
  void close({bool force = false}) {}

  @override
  Future<ResponseBody> fetch(
    RequestOptions options, Stream<Uint8List>? requestStream, Future<void>? cancelFuture,
  ) async {
    final path = options.uri.path;
    requests.add(path);
    if (path == '/api/account/ugc-policy') {
      return _response(200, {'data': {'policy': policy, 'accepted': accepted}});
    }
    if (legacyDraftGate && path == '/api/listing-editor-drafts/synthetic-key') {
      return _response(428, {
        'code': 'ugc_policy_acceptance_required',
        'policy': policy,
      });
    }
    if (options.method == 'POST' && path == '/api/properties/42/comments') {
      expect(options.headers['X-Aqari-UGC'], '1');
      return accepted ? _response(201, {'data': {'id': 1}}) : _response(428, {
        'code': 'ugc_policy_acceptance_required', 'policy': policy,
      });
    }
    return _response(200, {'data': []});
  }

  ResponseBody _response(int status, Map<String, dynamic> body) => ResponseBody.fromString(
    jsonEncode(body), status, headers: {Headers.contentTypeHeader: [Headers.jsonContentType]});
}
