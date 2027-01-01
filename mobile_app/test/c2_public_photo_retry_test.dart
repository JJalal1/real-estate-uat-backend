import 'dart:typed_data';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/network/api_client.dart';
import 'package:real_estate_mobile/core/network/adaptive_image_policy.dart';
import 'package:real_estate_mobile/features/properties/presentation/adaptive_property_photo.dart';
import 'package:real_estate_mobile/features/properties/presentation/listing_draft_photo.dart';
import 'support/owner_ux_fixtures.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUpAll(loadUxFixtures);
  for (final use in [PropertyImageUse.card, PropertyImageUse.detail]) {
    testWidgets('explicit $use retry replaces a cached undecodable response', (tester) async {
      final calls = <RequestOptions>[];
      final dio = Dio(BaseOptions(baseUrl: 'https://synthetic.example/api'));
      dio.interceptors.add(InterceptorsWrapper(onRequest: (request, handler) {
        calls.add(request);
        handler.resolve(Response<List<int>>(requestOptions: request, statusCode: 200,
          data: calls.length == 1 ? Uint8List.fromList([1, 2, 3, 4]) : uxImage,
          headers: Headers.fromMap({'content-type': ['image/png'], 'cache-control': ['private, no-store']})));
      }));
      addTearDown(() => dio.close(force: true));
      final scope = uxContainer(extra: [dioProvider.overrideWithValue(dio)]);
      await pumpUx(tester, scope, Scaffold(body: SizedBox(width: 350, height: 250,
        child: AdaptivePropertyPhoto(url: 'https://synthetic.example/api/property-media/3?variant=card', use: use))));
      expect(find.text('إعادة تحميل الصورة'), findsOneWidget);
      expect(calls, hasLength(1));
      await tester.tap(find.text('إعادة تحميل الصورة'));
      await uxFrames(tester, 25);
      expect(calls, hasLength(2));
      expect(find.text('إعادة تحميل الصورة'), findsNothing);
      expect(find.byType(Image), findsOneWidget);
      expect(calls.every((r) => !r.headers.containsKey('Authorization')), isTrue);
      expect(tester.takeException(), isNull);
      await closeUx(tester);
    });
  }

  testWidgets('retry without an adaptive parent clears failed display bytes too', (tester) async {
    var calls = 0;
    final dio = Dio(BaseOptions(baseUrl: 'https://synthetic.example/api'));
    dio.interceptors.add(InterceptorsWrapper(onRequest: (r, h) => h.resolve(Response<List<int>>(
      requestOptions: r, statusCode: 200, data: ++calls == 1 ? [9, 8, 7] : uxImage,
      headers: Headers.fromMap({'cache-control': ['no-store']})))));
    addTearDown(() => dio.close(force: true));
    final scope = uxContainer(extra: [dioProvider.overrideWithValue(dio)]);
    await pumpUx(tester, scope, const Scaffold(body: SizedBox(width: 300, height: 200,
      child: ListingDraftPhoto(url: 'https://synthetic.example/api/property-media/3?variant=thumb', authenticated: false))));
    expect(find.text('إعادة تحميل الصورة'), findsOneWidget);
    await tester.tap(find.text('إعادة تحميل الصورة'));
    await uxFrames(tester, 25);
    expect(calls, 2);
    expect(find.text('إعادة تحميل الصورة'), findsNothing);
    expect(tester.takeException(), isNull);
    await closeUx(tester);
  });
}
