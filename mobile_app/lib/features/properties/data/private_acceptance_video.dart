import 'dart:async';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter/services.dart';

import '../../../core/network/private_acceptance.dart';

/// Native decoders see only in-memory, bounded MP4 byte ranges. The approved
/// URL and both authentication layers stay in the single Dio transport.
class PrivateAcceptanceVideo {
  PrivateAcceptanceVideo({
    required this.dio,
    required this.transport,
    required this.uri,
    required this.credentials,
    required this.isCurrent,
  }) : id = ++_sequence,
       _revision = transport.sessionRevision;

  static int _sequence = 0;
  static const maxRead = 512 * 1024;
  static const _deadline = Duration(seconds: 10);
  final int id;
  final Dio dio;
  final PrivateAcceptanceTransport transport;
  final Uri uri;
  final Future<Map<String, dynamic>> Function(CancelToken) credentials;
  final bool Function() isCurrent;
  final int _revision;
  final _calls = <int, CancelToken>{};
  MethodChannel? _channel;
  int? _size;
  bool _closed = false;

  bool get _sameSession =>
      !_closed && isCurrent() && _revision == transport.sessionRevision;
  bool get _active => _sameSession && transport.ready;

  Future<Map<String, Object>> open() async {
    final token = _calls[0] = CancelToken();
    try {
      final first = await _read(0, 1, token);
      if (!_active || first.bytes.isEmpty) {
        throw StateError('Private video unavailable');
      }
      _size = first.size;
      _channel = MethodChannel('aqari/private-video/$id')
        ..setMethodCallHandler(_message);
      return {'privateStream': id, 'streamSize': first.size};
    } finally {
      _calls.remove(0);
    }
  }

  Future<dynamic> _message(MethodCall call) async {
    if (call.method == 'close') {
      close();
      return null;
    }
    final args = call.arguments;
    final request = args is Map ? args['request'] : null;
    if (request is! int || request <= 0) throw _unavailable();
    switch (call.method) {
      case 'cancel':
        _calls.remove(request)?.cancel();
        return null;
      case 'read':
        final offset = args['offset'], length = args['length'];
        if (offset is! int || length is! int || _calls.containsKey(request)) {
          throw _unavailable();
        }
        final cancel = _calls[request] = CancelToken();
        try {
          return (await _read(offset, length, cancel)).bytes;
        } catch (_) {
          throw _unavailable();
        } finally {
          if (identical(_calls[request], cancel)) _calls.remove(request);
        }
      default:
        throw MissingPluginException();
    }
  }

  PlatformException _unavailable() =>
      PlatformException(code: 'PRIVATE_VIDEO_UNAVAILABLE');

  Future<({Uint8List bytes, int size})> _read(
    int offset,
    int length,
    CancelToken request,
  ) async {
    if (!transport.allows(uri) ||
        offset < 0 ||
        offset > 999999999999 ||
        length < 1 ||
        length > maxRead) {
      throw _unavailable();
    }
    for (var attempt = 0; ; attempt++) {
      if (!_sameSession || request.isCancelled) throw _unavailable();
      final transfer = CancelToken();
      unawaited(
        request.whenCancel.then((_) {
          if (!transfer.isCancelled) transfer.cancel();
        }),
      );
      try {
        return await _transfer(offset, length, transfer).timeout(
          _deadline,
          onTimeout: () {
            transfer.cancel();
            throw TimeoutException('Private video range deadline');
          },
        );
      } catch (error) {
        transfer.cancel();
        final retry =
            error is TimeoutException ||
            error is DioException &&
                (const {
                      DioExceptionType.connectionTimeout,
                      DioExceptionType.receiveTimeout,
                      DioExceptionType.connectionError,
                    }.contains(error.type) ||
                    const {502, 503, 504}.contains(error.response?.statusCode));
        if (attempt != 0 || !retry || !_active || request.isCancelled) rethrow;
      }
    }
  }

  Future<({Uint8List bytes, int size})> _transfer(
    int start,
    int length,
    CancelToken transfer,
  ) async {
    if ((!transport.ready && !await transport.ensureReady()) ||
        !_active ||
        transfer.isCancelled) {
      throw _unavailable();
    }
    final headers = await credentials(transfer);
    if (!_active || transfer.isCancelled) throw _unavailable();
    final response = await dio.get<ResponseBody>(
      uri.toString(),
      cancelToken: transfer,
      options: Options(
        responseType: ResponseType.stream,
        followRedirects: false,
        receiveDataWhenStatusError: false,
        validateStatus: (status) => status == 206 || status == 416,
        headers: {
          ...headers,
          'Accept': 'video/mp4',
          'Accept-Encoding': 'identity',
          'Range': 'bytes=$start-${start + length - 1}',
        },
      ),
    );
    final body = response.data;
    if (body == null) throw _unavailable();
    final range = response.headers.value('content-range') ?? '';
    var reading = false;
    try {
      if (!_active || transfer.isCancelled) throw _unavailable();
      if (response.statusCode == 416) {
        final match = RegExp(r'^bytes \*/(\d{1,12})$').firstMatch(range);
        final size = int.tryParse(match?.group(1) ?? '');
        if (size != null && _size == size && start >= size) {
          return (bytes: Uint8List(0), size: size);
        }
        throw const FormatException('Unexpected unsatisfied video range');
      }
      final match = RegExp(
        r'^bytes (\d{1,12})-(\d{1,12})/(\d{1,12})$',
      ).firstMatch(range);
      if (match == null ||
          !((response.headers.value('content-type') ?? '')
                  .split(';')
                  .first
                  .trim() ==
              'video/mp4')) {
        throw const FormatException('Invalid video range');
      }
      final first = int.parse(match[1]!),
          last = int.parse(match[2]!),
          size = int.parse(match[3]!);
      final count = last - first + 1;
      if (first != start ||
          size <= last ||
          (_size != null && size != _size) ||
          count < 1 ||
          count > length ||
          count < length && last != size - 1) {
        throw const FormatException('Unexpected video range');
      }
      final bytes = BytesBuilder(copy: false);
      reading = true;
      await for (final chunk in body.stream) {
        if (!_active ||
            transfer.isCancelled ||
            bytes.length + chunk.length > count) {
          throw _unavailable();
        }
        bytes.add(chunk);
      }
      if (!_active || transfer.isCancelled || bytes.length != count) {
        throw _unavailable();
      }
      return (bytes: bytes.takeBytes(), size: size);
    } finally {
      if (!reading) {
        transfer.cancel();
        await body.stream.listen(null, onError: (Object _) {}).cancel();
      }
    }
  }

  void close() {
    if (_closed) return;
    _closed = true;
    _channel?.setMethodCallHandler(null);
    _channel = null;
    for (final request in _calls.values) {
      request.cancel();
    }
    _calls.clear();
  }
}
