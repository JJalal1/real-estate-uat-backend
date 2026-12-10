import 'dart:async';
import 'dart:io';
import 'dart:math' as math;
import 'dart:typed_data';

import 'package:crypto/crypto.dart';
import 'package:dio/dio.dart';

class ListingUploadIssue implements Exception {
  const ListingUploadIssue(this.message);
  final String message;
}

/// Uses a separate HTTP client. The Storage capability never goes through the
/// application interceptors, and session URLs never enter errors or recovery.
class ResumableListingUpload {
  ResumableListingUpload([Dio? client]) : _client = client ?? Dio();

  static const _chunkSize = 1024 * 1024;
  final Dio _client;

  static Future<String> fingerprint(File file) async =>
      (await sha256.bind(file.openRead()).first).toString();

  static Future<String> imageMime(File file, int size) async {
    final input = await file.open();
    try {
      final bytes = await input.read(math.min(size, 12));
      if (bytes.length >= 3 &&
          bytes[0] == 255 &&
          bytes[1] == 216 &&
          bytes[2] == 255) {
        return 'image/jpeg';
      }
      if (bytes.length >= 8 &&
          const [
            137,
            80,
            78,
            71,
            13,
            10,
            26,
            10,
          ].asMap().entries.every((entry) => bytes[entry.key] == entry.value)) {
        return 'image/png';
      }
      if (bytes.length == 12 &&
          String.fromCharCodes(bytes.take(4)) == 'RIFF' &&
          String.fromCharCodes(bytes.skip(8)) == 'WEBP') {
        return 'image/webp';
      }
      throw const ListingUploadIssue('اختر صورة JPEG أو PNG أو WebP.');
    } finally {
      await input.close();
    }
  }

  Future<void> send(
    String session,
    File file,
    int size,
    String mime,
    CancelToken token,
    ProgressCallback? progress,
  ) async {
    final uri = Uri.tryParse(session);
    if (uri == null ||
        uri.scheme != 'https' ||
        uri.host != 'storage.googleapis.com' ||
        uri.userInfo.isNotEmpty ||
        uri.port != 443 ||
        uri.hasFragment ||
        !RegExp(r'^/upload/storage/v1/b/[a-z0-9._-]+/o$').hasMatch(uri.path) ||
        !RegExp(
          r'^[a-zA-Z0-9_-]+$',
        ).hasMatch(uri.queryParameters['upload_id'] ?? '')) {
      throw const ListingUploadIssue('تعذّر التحقق من جلسة رفع الصورة.');
    }
    final deadline = Stopwatch()..start();
    var retry = 0;
    while (true) {
      if (token.isCancelled) {
        throw const ListingUploadIssue('أُلغي رفع الصورة.');
      }
      if (deadline.elapsed >= const Duration(seconds: 90)) {
        throw TimeoutException('لم يكتمل رفع الصورة.');
      }
      try {
        var offset = await _put(
          session,
          null,
          'bytes */$size',
          0,
          size,
          mime,
          token,
        );
        progress?.call(offset, size);
        while (offset < size) {
          if (deadline.elapsed >= const Duration(seconds: 90)) {
            throw TimeoutException('لم يكتمل رفع الصورة.');
          }
          final end = math.min(offset + _chunkSize, size);
          final start = offset;
          offset = await _put(
            session,
            file.openRead(start, end),
            'bytes $start-${end - 1}/$size',
            end - start,
            size,
            mime,
            token,
            onProgress: (sent, _) => progress?.call(start + sent, size),
          );
          if (offset <= start || (offset > end && offset != size)) {
            throw const _UploadInterrupted();
          }
          progress?.call(offset, size);
        }
        return;
      } on _UploadInterrupted {
        if (retry++ >= 2 || token.isCancelled) {
          if (token.isCancelled) {
            throw const ListingUploadIssue('أُلغي رفع الصورة.');
          }
          throw TimeoutException('انقطع رفع الصورة. أعد المحاولة لاستئنافه.');
        }
        await Future<void>.delayed(Duration(milliseconds: retry * 450));
      }
    }
  }

  Future<int> _put(
    String url,
    Stream<List<int>>? bytes,
    String range,
    int length,
    int total,
    String mime,
    CancelToken token, {
    ProgressCallback? onProgress,
  }) async {
    final Response<String> response;
    try {
      response = await _client.put<String>(
        url,
        data: bytes ?? Uint8List(0),
        options: Options(
          followRedirects: false,
          responseType: ResponseType.plain,
          validateStatus: (_) => true,
          contentType: mime,
          connectTimeout: const Duration(seconds: 8),
          sendTimeout: const Duration(seconds: 15),
          receiveTimeout: const Duration(seconds: 10),
          headers: {
            HttpHeaders.contentLengthHeader: length,
            'Content-Range': range,
          },
        ),
        cancelToken: token,
        onSendProgress: onProgress,
      );
    } on DioException {
      // A DioException exposes its request URL. Keep it within this boundary.
      throw const _UploadInterrupted();
    }
    final status = response.statusCode ?? 0;
    // A lost final response can invalidate the session after committing.
    // Laravel still verifies the completed object before accepting it.
    if (status == 200 || status == 201 || status == 404 || status == 410) {
      return total;
    }
    if (status == 308) {
      final header = response.headers.value('range');
      if (header == null) return 0;
      final match = RegExp(r'^bytes=0-([0-9]{1,12})$').firstMatch(header);
      final last = int.tryParse(match?.group(1) ?? '');
      if (last != null && last < total) return last + 1;
    }
    if (status == 0 || status == 408 || status == 429 || status >= 500) {
      throw const _UploadInterrupted();
    }
    throw const ListingUploadIssue(
      'تعذّر استئناف هذه الصورة. أعد المحاولة أو اخترها مجددًا.',
    );
  }
}

class _UploadInterrupted implements Exception {
  const _UploadInterrupted();
}
