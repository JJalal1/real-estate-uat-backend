import 'dart:io';
import 'dart:typed_data';
import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/features/properties/data/public_photo_disk_cache.dart';
import 'package:real_estate_mobile/features/properties/data/public_photo_loader.dart';

const origin = 'https://fixture.example';
const url = '$origin/api/property-media/3?variant=card';
const dohaControl = ['no-store', 'no-store', 'max-age=0, must-revalidate, public, s-maxage=0'];

Headers headers(List<String> control, {List<String> mime = const ['image/jpeg'], List<String> etag = const ['"known"']}) => Headers.fromMap({
  'cache-control': control, 'content-type': mime, 'etag': etag,
});

void main() {
  late Directory root;
  late PublicPhotoDiskCache cache;
  final bytes = Uint8List.fromList([1,2,3,4]);
  setUp(() async {
    root = await Directory.systemTemp.createTemp('aqari-c2-headers-');
    cache = PublicPhotoDiskCache(origin: Uri.parse(origin), directory: () async => root);
  });
  tearDown(() async { await cache.idle; await root.delete(recursive: true); });
  Dio response(Headers h, {int status = 200}) => Dio()..interceptors.add(InterceptorsWrapper(onRequest: (r, next) =>
    next.resolve(Response<List<int>>(requestOptions:r, statusCode:status, data:status==304 ? const [] : bytes, headers:h))));

  test('Doha foreground bytes render with three Cache-Control fields and never persist', () async {
    final dio = response(headers(dohaControl));
    final transfer = await PublicPhotoLoader(dio,cache).load(url,cancelToken:CancelToken());
    expect(transfer.bytes,bytes);
    await cache.idle;
    expect(cache.writes,0);
    expect(await cache.read(url),isNull);
    dio.close();
  });

  test('split public Cache-Control directives retain normal durable behavior', () async {
    final dio = response(headers(['public','max-age=600']));
    await PublicPhotoLoader(dio,cache).load(url,cancelToken:CancelToken());
    expect((await cache.read(url))?.bytes,bytes);
    expect(cache.writes,1);
    dio.close();
  });

  test('restrictive cache directives win regardless of field order', () {
    for (final directive in ['no-store','private','no-cache','max-age=0']) {
      for (final values in [['public, max-age=600',directive],[directive,'public, max-age=600']]) {
        expect(cache.accepts(headers(values)),isFalse,reason:values.toString());
      }
    }
  });

  test('ambiguous single-value MIME or ETag does not crash or authorize persistence', () {
    expect(cache.accepts(headers(['public,max-age=600'],mime:['image/jpeg','application/json'])),isFalse);
    expect(cache.accepts(headers(['public,max-age=600'],etag:['"one"','"two"'])),isFalse);
  });

  test('304 repeated no-store invalidates disk but returns already validated bytes', () async {
    await cache.put(url,bytes,headers(['public,max-age=600']),expectedEpoch:cache.epoch);
    final dio = response(Headers.fromMap({'cache-control':dohaControl,'etag':['"known"']}),status:304);
    final transfer = await PublicPhotoLoader(dio,cache).load(url,cancelToken:CancelToken(),revalidate:true);
    expect(transfer.notModified,isTrue);
    expect(transfer.bytes,bytes);
    await cache.idle;
    expect(await cache.read(url),isNull);
    dio.close();
  });

  test('a no-store speculative download cannot become a reusable public cache entry', () async {
    final dio = response(headers(dohaControl));
    await expectLater(PublicPhotoLoader(dio,cache).load(url,cancelToken:CancelToken(),
      requirePublicResponse:true,foregroundAttached:()=>false),throwsA(isA<StateError>()));
    await cache.idle;
    expect(await cache.read(url),isNull);
    expect(cache.writes,0);
    dio.close();
  });
}
