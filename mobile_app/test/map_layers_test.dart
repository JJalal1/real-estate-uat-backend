import 'package:flutter/foundation.dart' show debugDefaultTargetPlatformOverride;
import 'package:flutter/material.dart';
import 'package:flutter/services.dart'
    show MethodChannel, PlatformViewCreatedCallback;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:google_maps_flutter/google_maps_flutter.dart' as google;
// Replace the native Google renderer for the widget test.
// ignore: depend_on_referenced_packages
import 'package:google_maps_flutter_platform_interface/google_maps_flutter_platform_interface.dart';
import 'package:maplibre_gl/maplibre_gl.dart' as maplibre;
import 'package:real_estate_mobile/core/network/api_client.dart';
import 'package:real_estate_mobile/features/map/presentation/aqer_map.dart';
import 'package:real_estate_mobile/features/properties/presentation/property_location_picker_screen.dart';
import 'package:real_estate_mobile/features/properties/presentation/property_location_preview.dart';

class _TestGoogleMaps extends GoogleMapsFlutterPlatform {
  @override
  Widget buildViewWithConfiguration(
    int creationId,
    PlatformViewCreatedCallback onPlatformViewCreated, {
    required MapWidgetConfiguration widgetConfiguration,
    MapConfiguration mapConfiguration = const MapConfiguration(),
    MapObjects mapObjects = const MapObjects(),
  }) =>
      const SizedBox.expand();
}

class _ReadyGoogleMaps extends MethodChannelGoogleMapsFlutter {
  _ReadyGoogleMaps(this.tester);

  final WidgetTester tester;
  final _mapIds = <int>{};

  @override
  Future<void> updateGroundOverlays(GroundOverlayUpdates updates, {required int mapId}) async {}

  @override
  Widget buildViewWithConfiguration(
    int creationId,
    PlatformViewCreatedCallback onPlatformViewCreated, {
    required MapWidgetConfiguration widgetConfiguration,
    MapConfiguration mapConfiguration = const MapConfiguration(),
    MapObjects mapObjects = const MapObjects(),
  }) {
    if (_mapIds.add(creationId)) {
      final channel = ensureChannelInitialized(creationId);
      final messenger = tester.binding.defaultBinaryMessenger;
      messenger.setMockMethodCallHandler(channel, (_) async => null);
      addTearDown(() => messenger.setMockMethodCallHandler(channel, null));
      WidgetsBinding.instance.addPostFrameCallback((_) => onPlatformViewCreated(creationId));
    }
    return const SizedBox.expand();
  }
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test('iOS requires a configured native Google Maps SDK', () async {
    const channel = MethodChannel('real_estate/maps');
    final messenger =
        TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
    debugDefaultTargetPlatformOverride = TargetPlatform.iOS;
    addTearDown(() {
      messenger.setMockMethodCallHandler(channel, null);
      debugDefaultTargetPlatformOverride = null;
    });

    messenger.setMockMethodCallHandler(channel, (call) async {
      expect(call.method, 'isGoogleMapsConfigured');
      return true;
    });
    await AqerMap.initializeIosGoogleMaps();
    expect(AqerMap.supportsGoogle, AqerMap.iosGoogleMapsRequested);

    messenger.setMockMethodCallHandler(channel, (call) async => false);
    await AqerMap.initializeIosGoogleMaps();
    expect(AqerMap.supportsGoogle, isFalse);
  });

  testWidgets('map layers switch on the same Google map at the same point', (
    tester,
  ) async {
    final original = GoogleMapsFlutterPlatform.instance;
    GoogleMapsFlutterPlatform.instance = _TestGoogleMaps();
    addTearDown(() => GoogleMapsFlutterPlatform.instance = original);

    const point = maplibre.LatLng(15.35, 44.18);
    await tester.pumpWidget(ProviderScope(
      child: MaterialApp(
        home: Directionality(
          textDirection: TextDirection.rtl,
          child: Scaffold(
            appBar: AppBar(actions: const [AqerMapLayerButton()]),
            body: AqerMap(
              initialCameraPosition: const maplibre.CameraPosition(
                target: point,
                zoom: 16,
              ),
              onMapCreated: (_) {},
              onStyleLoadedCallback: () {},
            ),
          ),
        ),
      ),
    ));

    final map = find.byType(google.GoogleMap);
    final originalElement = tester.element(map);
    final initialMap = tester.widget<google.GoogleMap>(map);
    expect(initialMap.mapType, google.MapType.normal);

    for (final (label, type) in [
      ('قمر صناعي', google.MapType.satellite),
      ('هجين (صور وأسماء الشوارع)', google.MapType.hybrid),
      ('خريطة الشوارع', google.MapType.normal),
    ]) {
      await tester.tap(find.byTooltip('طبقات الخريطة'));
      await tester.pumpAndSettle();
      await tester.tap(find.widgetWithText(
        CheckedPopupMenuItem<google.MapType>,
        label,
      ));
      await tester.pumpAndSettle();

      final currentMap = tester.widget<google.GoogleMap>(map);
      expect(currentMap.mapType, type);
      expect(
          currentMap.initialCameraPosition, initialMap.initialCameraPosition);
      expect(tester.element(map), same(originalElement));
    }
  },
      skip: !const bool.fromEnvironment('AQER_GOOGLE_MAPS_UAT') ||
          !ApiEnvironmentConfig.isUat);

  testWidgets('property picker and saved location offer the three map layers', (tester) async {
    final original = GoogleMapsFlutterPlatform.instance;
    GoogleMapsFlutterPlatform.instance = _ReadyGoogleMaps(tester);
    addTearDown(() => GoogleMapsFlutterPlatform.instance = original);

    for (final page in const <Widget>[
      PropertyLocationPickerScreen(initialLatitude: 14.54, initialLongitude: 44.4),
      PropertyLocationScreen(latitude: 14.54, longitude: 44.4),
    ]) {
      await tester.pumpWidget(ProviderScope(child: MaterialApp(
        home: Directionality(textDirection: TextDirection.rtl, child: page),
      )));
      await tester.pump();
      await tester.pump();
      if (page is PropertyLocationScreen) {
        await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 100)));
        await tester.pump();
      }

      final layers = find.byTooltip('طبقات الخريطة');
      expect(tester.getCenter(layers).dx, lessThan(tester.getSize(find.byType(Scaffold)).width / 2));
      await tester.tap(layers);
      await tester.pumpAndSettle();
      expect(find.text('خريطة الشوارع'), findsOneWidget);
      expect(find.text('قمر صناعي'), findsOneWidget);
      expect(find.text('هجين (صور وأسماء الشوارع)'), findsOneWidget);
      await tester.tap(find.widgetWithText(
        CheckedPopupMenuItem<google.MapType>, 'هجين (صور وأسماء الشوارع)',
      ));
      await tester.pumpAndSettle();
      final map = tester.widget<google.GoogleMap>(find.byType(google.GoogleMap));
      expect(map.mapType, google.MapType.hybrid);
      expect(map.initialCameraPosition.target.latitude, 14.54);
      expect(map.initialCameraPosition.target.longitude, closeTo(44.4, 0.000001));
      await tester.pumpWidget(const SizedBox.shrink());
      await tester.pump();
    }
  }, skip: !const bool.fromEnvironment('AQER_GOOGLE_MAPS_UAT') || !ApiEnvironmentConfig.isUat);
}
