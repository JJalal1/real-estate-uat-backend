import 'dart:convert';
import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/network/api_client.dart';
import 'package:real_estate_mobile/core/platform/media_network_monitor.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/discovery/data/marketplace_repository.dart';
import 'package:real_estate_mobile/features/discovery/presentation/marketplace_home_screen.dart';
import 'package:real_estate_mobile/features/properties/presentation/adaptive_property_photo.dart';

const _png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
const _enabled = bool.fromEnvironment('AQER_VIEWPORT_HTTP_PROBE');
const _required = bool.fromEnvironment('AQER_EXPECT_VIEWPORT_GATING', defaultValue: true);

class _Guest extends AuthController {
  @override
  Future<AuthUser?> build() async => null;
}

Future<void> _networkFrames(WidgetTester tester, {int frames = 8}) async {
  for (var i = 0; i < frames; i++) {
    await tester.pump(const Duration(milliseconds: 20));
    await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 70)));
  }
}

Widget _app(Dio dio, Widget child) => ProviderScope(overrides: [
  dioProvider.overrideWithValue(dio),
  authControllerProvider.overrideWith(_Guest.new),
  homeLocationAttemptedProvider.overrideWith((_) => true),
], child: MaterialApp(home: Directionality(textDirection: TextDirection.rtl, child: child)));

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUp(() {
    HttpOverrides.global = null;
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(
      MediaNetworkMonitor.channel, (_) async => {'metered': true, 'networkKey': 'measurement', 'transport': 'cellular'});
  });
  tearDown(() => TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(MediaNetworkMonitor.channel, null));

  testWidgets('count actual home HTTP requests before and after viewport loading', (tester) async {
    tester.view.physicalSize = const Size(390, 700);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    final server = await tester.runAsync(() => HttpServer.bind(InternetAddress.loopbackIPv4, 0));
    final origin = 'http://127.0.0.1:${server!.port}';
    final requested = <String>[];
    var feedRequests = 0, bytes = 0;
    final png = base64Decode(_png);
    server.listen((request) async {
      if (request.uri.path == '/api/marketplace') {
        feedRequests++;
        request.response.headers.contentType = ContentType.json;
        request.response.write(jsonEncode({'data': {
          'context': {'label': 'منطقة اختبار'}, 'section_order': ['spotlight', 'latest', 'sale', 'rent'], 'brokers': [],
          'sections': {for (var s = 0; s < 4; s++) ['spotlight', 'latest', 'sale', 'rent'][s]: [
            for (var i = 0; i < 6; i++) {'id': 100 + s * 10 + i, 'title': 'عقار اصطناعي', 'status': 'published',
              'type': 'apartment', 'purpose': 'sale', 'price': 100, 'currency': 'YER',
              'main_image': '$origin/api/property-media/${100 + s * 10 + i}?variant=card'}
          ]},
        }}));
      } else if (request.uri.path.startsWith('/api/property-media/')) {
        requested.add(request.uri.path);
        bytes += png.length;
        request.response.headers.contentType = ContentType('image', 'png');
        request.response.add(png);
      } else {
        request.response.statusCode = 404;
      }
      await request.response.close();
    });
    final dio = Dio(BaseOptions(baseUrl: '$origin/api'));
    addTearDown(() async { dio.close(force: true); await server.close(force: true); });
    await tester.pumpWidget(_app(dio, const MarketplaceHomeScreen()));
    await _networkFrames(tester, frames: 14);
    Map<String, double> paintedPhotos() {
      final photos = <String, double>{};
      for (final element in find.byType(AdaptivePropertyPhoto).evaluate()) {
        final image = element.widget as AdaptivePropertyPhoto;
        final box = element.renderObject as RenderBox;
        var visible = MatrixUtils.transformRect(box.getTransformTo(null), Offset.zero & box.size);
        element.visitAncestorElements((ancestor) {
          if (ancestor.widget is Viewport || ancestor.widget is SingleChildScrollView) {
            final viewport = ancestor.renderObject as RenderBox;
            visible = visible.intersect(MatrixUtils.transformRect(
              viewport.getTransformTo(null), Offset.zero & viewport.size,
            ));
          }
          return !visible.isEmpty;
        });
        if (!visible.isEmpty) {
          photos[Uri.parse(image.url).path] = (visible.width * visible.height).roundToDouble();
        }
      }
      return photos;
    }
    final initial = requested.length, initialBytes = bytes;
    final firstPhotoPaths = requested.toList(growable: false);
    final initialPaint = paintedPhotos();
    final position = tester.state<ScrollableState>(find.descendant(of: find.byKey(const PageStorageKey('marketplace-home')), matching: find.byType(Scrollable)).first).position;
    final extentBeforeJump = position.maxScrollExtent;
    position.jumpTo(extentBeforeJump);
    await _networkFrames(tester, frames: 20);
    final rail = find.byKey(const PageStorageKey('home-properties-spotlight'));
    final railPosition = tester.state<ScrollableState>(
      find.descendant(of: rail, matching: find.byType(Scrollable)).first,
    ).position;
    railPosition.jumpTo(railPosition.maxScrollExtent);
    await _networkFrames(tester, frames: 20);
    final destinationPaint = paintedPhotos();
    final afterFastScroll = requested.length;
    final destinationOffset = position.pixels;
    railPosition.jumpTo(0);
    position.jumpTo(0);
    await _networkFrames(tester);
    final returnRequests = requested.length - afterFastScroll;
    final report = {'network': 'real loopback HTTP, synthetic PNG only', 'gating_required': _required,
      'feed_requests': feedRequests, 'initial_image_requests': initial, 'initial_image_bytes': initialBytes,
      'after_fast_scroll_requests': afterFastScroll, 'return_image_requests': returnRequests,
      'unique_image_requests': requested.toSet().length, 'total_image_bytes': bytes};
    stdout.writeln('AQER_VIEWPORT_DESTINATION ${jsonEncode({
      'destination_offset': destinationOffset, 'extent_before_jump': extentBeforeJump,
      'max_scroll_extent': position.maxScrollExtent, 'requested': requested,
      'initial_painted_pixels': initialPaint, 'destination_painted_pixels': destinationPaint,
    })}');
    if (_required) {
      expect(firstPhotoPaths, unorderedEquals(initialPaint.keys),
        reason: 'only photos actually painted within both viewport axes can start at entry');
      expect(requested.skip(initial), unorderedEquals(destinationPaint.keys.toSet().difference(initialPaint.keys.toSet())),
        reason: 'only newly visible photos at the settled destination can start');
      for (final id in [102, 103]) {
        expect(requested, isNot(contains('/api/property-media/$id')), reason: 'a horizontal jump skips unseen middle cards');
      }
      expect(afterFastScroll, greaterThan(initial), reason: 'the settled destination must actually load its visible images');
      expect(returnRequests, 0);
    }
    expect(feedRequests, 1);
    expect(tester.takeException(), isNull);
    stdout.writeln('AQER_VIEWPORT_HTTP ${jsonEncode(report)}');
    await tester.runAsync(() => File('viewport-http-metrics.json').writeAsString(jsonEncode(report)));
    await tester.pumpWidget(const SizedBox());
    dio.close(force: true);
    await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 20)));
    await tester.pump(const Duration(seconds: 4));
  }, skip: !_enabled, timeout: const Timeout(Duration(minutes: 2)));

  testWidgets('fast ballistic scrolling defers actual HTTP until the viewport slows', (tester) async {
    tester.view.physicalSize = const Size(390, 600);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    final server = await tester.runAsync(() => HttpServer.bind(InternetAddress.loopbackIPv4, 0));
    final origin = 'http://127.0.0.1:${server!.port}';
    final requested = <String>[];
    final png = base64Decode(_png);
    server.listen((request) async {
      requested.add(request.uri.path);
      request.response.headers.contentType = ContentType('image', 'png');
      request.response.add(png);
      await request.response.close();
    });
    final dio = Dio(BaseOptions(baseUrl: '$origin/api'));
    final scroll = ScrollController();
    var startedWhileFast = 0;
    final starts = <Map<String, dynamic>>[];
    dio.interceptors.add(InterceptorsWrapper(onRequest: (options, handler) {
      final fast = scroll.hasClients && scroll.position.recommendDeferredLoading(tester.element(find.byType(ListView)));
      if (fast) startedWhileFast++;
      starts.add({'path': options.uri.path, 'fast': fast});
      handler.next(options);
    }));
    addTearDown(() async { dio.close(force: true); scroll.dispose(); await server.close(force: true); });
    await tester.pumpWidget(_app(dio, Scaffold(body: ListView.builder(controller: scroll,
      cacheExtent: 1000, itemCount: 100, itemExtent: 200,
      itemBuilder: (_, i) => AdaptivePropertyPhoto(url: '$origin/api/property-media/$i?variant=card')))));
    await _networkFrames(tester, frames: 14);
    final initial = requested.length;
    expect(initial, 3);
    await tester.fling(find.byType(ListView), const Offset(0, -300), 8000);
    await _networkFrames(tester, frames: 2);
    expect(scroll.position.recommendDeferredLoading(tester.element(find.byType(ListView))), isTrue);
    // A finger drag can legitimately start rows before ballistic motion. HTTP
    // arrival time is later than start time, so count starts at Dio, not arrivals.
    final duringFast = startedWhileFast;
    expect(duringFast, 0, reason: 'fast-phase request starts: $starts');
    for (var i = 0; i < 250 && scroll.position.isScrollingNotifier.value; i++) {
      await _networkFrames(tester, frames: 1);
    }
    expect(scroll.position.isScrollingNotifier.value, isFalse);
    await _networkFrames(tester, frames: 14);
    final settled = requested.length;
    expect(settled, greaterThan(initial));
    expect(settled, lessThan(16), reason: 'briefly crossed rows are not downloaded');
    scroll.jumpTo(0); await _networkFrames(tester);
    expect(requested.length, settled, reason: 'completed initial bytes survive return');
    final report = {'network': 'real loopback HTTP plus real Flutter ballistic scroll physics',
      'initial_requests': initial, 'fling_speed_pixels_per_second': 8000,
      'new_requests_during_fast_motion': duringFast, 'total_requests_after_settle': settled,
      'return_requests': requested.length - settled};
    stdout.writeln('AQER_VIEWPORT_FLING ${jsonEncode(report)}');
    await tester.runAsync(() => File('viewport-fling-metrics.json').writeAsString(jsonEncode(report)));
    expect(tester.takeException(), isNull);
    await tester.pumpWidget(const SizedBox()); dio.close(force: true);
    await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 20)));
    await tester.pump(const Duration(seconds: 4));
  }, skip: !_enabled, timeout: const Timeout(Duration(minutes: 2)));

  testWidgets('count real UAT image HTTP transfers for hidden images and return', (tester) async {
    tester.view.physicalSize = const Size(390, 600);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    final dio = Dio(BaseOptions(baseUrl: 'https://real-estate-uat-api-frankfurt.onrender.com/api',
      connectTimeout: const Duration(seconds: 80), receiveTimeout: const Duration(seconds: 80)));
    addTearDown(() => dio.close(force: true));
    final urls = <String>[];
    await tester.runAsync(() async {
      for (final id in [60, 61, 62]) {
        final data = (await dio.get<dynamic>('/properties/$id')).data['data'] as Map;
        expect(data['status'], 'published');
        urls.add((data['images'] as List).first['url'] as String);
      }
    });
    var requests = 0, bytes = 0, completed = 0;
    dio.interceptors.add(InterceptorsWrapper(onRequest: (o, h) {
      if (o.uri.path.contains('/property-media/')) requests++;
      h.next(o);
    }, onResponse: (r, h) {
      if (r.data is List<int>) { bytes += (r.data as List<int>).length; completed++; }
      h.next(r);
    }));
    final scroll = ScrollController();
    addTearDown(scroll.dispose);
    await tester.pumpWidget(_app(dio, Scaffold(body: SingleChildScrollView(controller: scroll, child: Column(children: [
      for (var i = 0; i < urls.length; i++) ...[
        SizedBox(height: 150, child: AdaptivePropertyPhoto(url: urls[i])),
        const SizedBox(height: 900),
      ],
    ])))));
    await _networkFrames(tester, frames: 45);
    for (var i = 0; i < 900 && completed < (_required ? 1 : 3); i++) {
      await _networkFrames(tester, frames: 1);
    }
    expect(completed, _required ? 1 : 3);
    final initial = requests, initialBytes = bytes;
    scroll.jumpTo(1000);
    await _networkFrames(tester, frames: 30);
    for (var i = 0; i < 900 && completed < (_required ? 2 : 3); i++) {
      await _networkFrames(tester, frames: 1);
    }
    expect(completed, _required ? 2 : 3);
    final afterScroll = requests;
    scroll.jumpTo(0);
    await _networkFrames(tester, frames: 12);
    final report = {'network': 'real UAT Laravel to private Supabase Storage', 'gating_required': _required,
      'initial_image_requests': initial, 'initial_image_bytes': initialBytes,
      'after_scroll_requests': afterScroll, 'return_image_requests': requests - afterScroll, 'total_image_bytes': bytes};
    if (_required) { expect(initial, 1); expect(afterScroll, 2); expect(requests - afterScroll, 0); }
    expect(initialBytes, greaterThan(0));
    expect(tester.takeException(), isNull);
    stdout.writeln('AQER_VIEWPORT_UAT ${jsonEncode(report)}');
    await tester.runAsync(() => File('viewport-uat-metrics.json').writeAsString(jsonEncode(report)));
    await tester.pumpWidget(const SizedBox());
    dio.close(force: true);
    await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 20)));
    await tester.pump(const Duration(seconds: 4));
  }, skip: !_enabled, timeout: const Timeout(Duration(minutes: 5)));
}
