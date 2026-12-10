import 'dart:io';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/features/properties/data/resumable_listing_upload.dart';

const _session =
    'https://storage.googleapis.com/upload/storage/v1/b/test-bucket/o?upload_id=synthetic';

void main() {
  late Directory work;
  setUp(
    () async =>
        work = await Directory.systemTemp.createTemp('aqer-resumable-test'),
  );
  tearDown(() async => work.delete(recursive: true));

  test('Storage uses the acknowledged offset after a lost response', () async {
    final adapter = _StorageAdapter();
    final dio = Dio()..httpClientAdapter = adapter;
    addTearDown(dio.close);
    final size = 1024 * 1024 + 23;
    final file = File('${work.path}/sample.jpg');
    await file.writeAsBytes(Uint8List(size));
    final progress = <int>[];
    await ResumableListingUpload(dio).send(
      _session,
      file,
      size,
      'image/jpeg',
      CancelToken(),
      (sent, total) => progress.add(sent),
    );
    expect(adapter.ranges, [
      'bytes */$size',
      'bytes 0-1048575/$size',
      'bytes */$size',
      'bytes 1048576-${size - 1}/$size',
    ]);
    expect(adapter.persisted, size);
    expect(progress.last, size);
  });

  test(
    'cancellation and foreign session origins never send a request',
    () async {
      final adapter = _StorageAdapter();
      final dio = Dio()..httpClientAdapter = adapter;
      addTearDown(dio.close);
      final transfer = ResumableListingUpload(dio);
      final file = File('${work.path}/sample.jpg');
      final cancelled = CancelToken()..cancel();
      await expectLater(
        transfer.send(_session, file, 1, 'image/jpeg', cancelled, null),
        throwsA(isA<ListingUploadIssue>()),
      );
      await expectLater(
        transfer.send(
          'https://example.test/?upload_id=synthetic',
          file,
          1,
          'image/jpeg',
          CancelToken(),
          null,
        ),
        throwsA(isA<ListingUploadIssue>()),
      );
      expect(adapter.ranges, isEmpty);
    },
  );

  test('the original bytes determine the SHA and allowed MIME', () async {
    final file = File('${work.path}/sample');
    await file.writeAsBytes([255, 216, 255, 224, 1]);
    expect(await ResumableListingUpload.imageMime(file, 5), 'image/jpeg');
    final fingerprint = await ResumableListingUpload.fingerprint(file);
    expect(fingerprint, hasLength(64));
    await file.writeAsString('invalid');
    expect(await ResumableListingUpload.fingerprint(file), isNot(fingerprint));
    await expectLater(
      ResumableListingUpload.imageMime(file, 7),
      throwsA(isA<ListingUploadIssue>()),
    );
  });
}

class _StorageAdapter implements HttpClientAdapter {
  final ranges = <String>[];
  int persisted = 0;

  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? stream,
    Future<void>? cancelled,
  ) async {
    expect(options.uri.toString(), _session);
    expect(options.headers['Authorization'], isNull);
    final range = options.headers['Content-Range'] as String;
    ranges.add(range);
    if (range.startsWith('bytes */')) {
      return ResponseBody.fromString(
        '',
        308,
        headers: {
          if (persisted > 0) 'range': ['bytes=0-${persisted - 1}'],
        },
      );
    }
    final received = await stream!.fold(
      0,
      (total, bytes) => total + bytes.length,
    );
    expect(
      received,
      int.parse(options.headers[HttpHeaders.contentLengthHeader].toString()),
    );
    persisted += received;
    if (ranges.length == 2) {
      throw DioException.connectionError(
        requestOptions: options,
        reason: 'synthetic lost reply',
      );
    }
    return ResponseBody.fromString('{}', 201);
  }

  @override
  void close({bool force = false}) {}
}
