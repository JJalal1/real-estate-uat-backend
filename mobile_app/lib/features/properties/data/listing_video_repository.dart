import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/network/api_client.dart';
import '../../account/data/auth_repository.dart';
import 'resumable_listing_upload.dart';

final listingVideoRepositoryProvider = Provider<ListingVideoRepository>((ref) {
  return ListingVideoRepository(
    ref.watch(dioProvider),
    ref.watch(authRepositoryProvider),
  );
});

class ListingVideoRepository {
  ListingVideoRepository(this._dio, this._auth);
  final Dio _dio;
  final AuthRepository _auth;

  String _draft(String key) => '/listing-editor-drafts/$key/video';

  Future<Map<String, dynamic>> _request(
    String path,
    String method, {
    Map<String, Object>? body,
    CancelToken? token,
  }) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final options = await _auth.requiredAuthOptions();
    if (epoch != Stage6SecureSessionStore.instance.sessionEpoch) {
      throw StateError('تغيّر الحساب. أعد فتح الإعلان.');
    }
    final response = await _dio.request<dynamic>(
      path,
      data: body,
      options: options.copyWith(method: method),
      cancelToken: token,
    );
    if (epoch != Stage6SecureSessionStore.instance.sessionEpoch) {
      throw StateError('تغيّر الحساب. أعد فتح الإعلان.');
    }
    return Map<String, dynamic>.from(
      response.data?['data'] as Map? ?? const {},
    );
  }

  Future<Map<String, dynamic>?> status(String key) async {
    final data = await _request(_draft(key), 'GET');
    final video = data['video'];
    return video is Map ? Map<String, dynamic>.from(video) : null;
  }

  Future<Map<String, dynamic>> upload(
    String key,
    String fileKey,
    File file,
    String mime,
    int durationMs,
    CancelToken token,
    ProgressCallback onProgress,
  ) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final size = await file.length();
    final hash = await ResumableListingUpload.fingerprint(file);
    if (epoch != Stage6SecureSessionStore.instance.sessionEpoch ||
        token.isCancelled) {
      throw StateError('أوقف رفع الفيديو.');
    }
    final draft = _draft(key);
    final row = await _request(
      '$draft/files/$fileKey',
      'PUT',
      body: {
        'mime': mime,
        'bytes': size,
        'sha256': hash,
        'duration_ms': durationMs,
      },
      token: token,
    );
    final session = row['upload_url'];
    if (session is! String || row['state'] != 'issued') return row;
    final upload = ResumableListingUpload();
    try {
      await upload.send(
        session,
        file,
        size,
        mime,
        token,
        onProgress,
        video: true,
      );
    } finally {
      upload.close();
    }
    if (epoch != Stage6SecureSessionStore.instance.sessionEpoch ||
        token.isCancelled) {
      throw StateError('أوقف رفع الفيديو.');
    }
    return _request('$draft/${row['id']}/complete', 'POST', token: token);
  }

  Future<Map<String, dynamic>> retry(String key, String id) =>
      _request('${_draft(key)}/$id/retry', 'POST');

  Future<void> remove(String key, String id) async {
    await _request('${_draft(key)}/$id', 'DELETE');
  }

  Future<Map<String, dynamic>> previewGrant(String apiPath, {CancelToken? token}) =>
      _request('${apiPath.substring(4)}/preview-grant', 'POST', token: token);

  Future<Map<String, dynamic>> Function(CancelToken) acceptanceCredentials(
      Uri uri, {required bool authenticated, required bool previewCookie}) {
    if (!authenticated) return (_) async => const {};
    if (!previewCookie) return (_) => headers();
    final path = uri.path.substring(0, uri.path.lastIndexOf('/'));
    String? cookie;
    var expires = 0;
    Future<Map<String, dynamic>>? inFlight;
    return (cancel) async {
      if (cookie == null || expires <= DateTime.now().millisecondsSinceEpoch ~/ 1000 + 12) {
        final pending = inFlight ??= previewGrant(path, token: cancel);
        try {
          final grant = await pending;
          final value = grant['cookie'], deadline = grant['expires'];
          if (value is! String || value.length > 1024 ||
              !RegExp(r'^[a-zA-Z0-9+/=]+$').hasMatch(value) || deadline is! int ||
              deadline <= DateTime.now().millisecondsSinceEpoch ~/ 1000) {
            throw const FormatException('Invalid private video grant');
          }
          cookie = value;
          expires = deadline;
        } finally {
          if (identical(inFlight, pending)) inFlight = null;
        }
      }
      return {'Cookie': 'aqari_video_preview=$cookie'};
    };
  }

  Future<List<int>> poster(Uri uri, CancelToken cancel, {bool authenticated = true}) async {
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final authorization = authenticated ? await _auth.requiredAuthOptions() : Options();
    if (epoch != Stage6SecureSessionStore.instance.sessionEpoch) {
      throw StateError('ACCOUNT_CHANGED');
    }
    final response = await _dio.get<List<int>>(
      uri.toString(),
      cancelToken: cancel,
      options: authorization.copyWith(
        responseType: ResponseType.bytes,
        followRedirects: false,
      ),
    );
    final bytes = response.data;
    if (epoch != Stage6SecureSessionStore.instance.sessionEpoch ||
        bytes == null ||
        bytes.isEmpty ||
        bytes.length > 512 * 1024) {
      throw StateError('Invalid private video poster.');
    }
    return bytes;
  }

  Future<Map<String, String>> headers() async {
    final options = await _auth.requiredAuthOptions();
    final authorization = options.headers?['Authorization'];
    return authorization is String
        ? {'Authorization': authorization}
        : const {};
  }
}
