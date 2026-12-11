import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:geolocator/geolocator.dart';
import 'package:real_estate_mobile/features/discovery/data/marketplace_search_session.dart';
import 'package:real_estate_mobile/features/discovery/domain/smart_search_filters.dart';
import 'package:real_estate_mobile/features/map/presentation/map_screen.dart';
import 'package:real_estate_mobile/features/properties/data/property_repository.dart';
import 'package:real_estate_mobile/features/properties/domain/property_details.dart';

import 'support/owner_ux_fixtures.dart';
import 'support/wave3_fakes.dart';

class _Search extends Wave3PropertiesFake {
  final transfers = <CancelToken>[];
  final responses = <Completer<(List<PropertySummary>, bool)>>[];

  @override
  Future<(List<PropertySummary>, bool)> searchListings(Map<String, dynamic> filters,
      {int page = 1, CancelToken? cancelToken, bool refresh = false}) {
    queries.add((filters: Map.of(filters), page: page));
    transfers.add(cancelToken!);
    final response = Completer<(List<PropertySummary>, bool)>();
    responses.add(response);
    return response.future;
  }
}

class _DeniedLocation extends GeolocatorPlatform {
  int prompts = 0;
  int positions = 0;

  @override
  Future<bool> isLocationServiceEnabled() async => true;

  @override
  Future<LocationPermission> checkPermission() async => LocationPermission.denied;

  @override
  Future<LocationPermission> requestPermission() async {
    prompts++;
    return LocationPermission.denied;
  }

  @override
  Future<Position> getCurrentPosition({LocationSettings? locationSettings}) async {
    positions++;
    throw StateError('GPS must not start after permission is refused.');
  }
}

void main() {
  setUpAll(loadUxFixtures);

  testWidgets('a moving camera cancels delivery and account change discards the final pending viewport', (tester) async {
    final repo = _Search(), auth = UxAuth(uxUser(id: 1));
    final scope = uxContainer(auth: auth, extra: [propertyRepositoryProvider.overrideWithValue(repo)]);
    await pumpUx(tester, scope, const SizedBox());
    final watch = scope.listen(marketplaceMapResultsProvider, (_, __) {});
    addTearDown(watch.close);
    final session = scope.read(marketplaceMapResultsProvider.notifier);
    session.beginJourney(entryFilters: SmartSearchFilters.fromMap({'purpose': 'sale', 'type': 'land'}));
    session.pauseForCameraMovement();
    expect(repo.transfers.first.isCancelled, isTrue);

    session.updateViewport(south: 14, west: 44, north: 15, east: 45);
    expect(repo.queries.last.filters, {
      'purpose': 'sale', 'type': 'land', 'representation': 'markers', 'viewport': 1,
      'south': 14.0, 'west': 44.0, 'north': 15.0, 'east': 45.0,
    });
    session.updateViewport(south: 14, west: 44, north: 15, east: 45);
    expect(repo.responses, hasLength(2));
    repo.responses.first.complete(([wave3Property(1)], false));
    await tester.pump();
    expect(session.snapshot.rows, isEmpty);

    session.pauseForCameraMovement();
    session.resumeAfterCameraMovement();
    expect(repo.transfers[1].isCancelled, isTrue);
    expect(repo.responses, hasLength(3));
    auth.change(uxUser(id: 2));
    await tester.pump();
    expect(repo.transfers.last.isCancelled, isTrue);
    repo.responses[1].complete(([wave3Property(2)], false));
    repo.responses[2].complete(([wave3Property(3)], false));
    await tester.pump();
    expect(scope.read(marketplaceMapResultsProvider).rows, isEmpty);
    await closeUx(tester);
  });

  testWidgets('GPS refusal keeps the map usable and no permission prompt occurs before the location action', (tester) async {
    final initial = GeolocatorPlatform.instance;
    final location = _DeniedLocation();
    GeolocatorPlatform.instance = location;
    addTearDown(() => GeolocatorPlatform.instance = initial);
    final scope = uxContainer(extra: [
      sharedSearchMapBuilderProvider.overrideWithValue((_, rows, select, viewport) =>
          const SizedBox.expand(key: ValueKey('permission-canvas'))),
    ]);
    await pumpUx(tester, scope, const MapScreen());
    await tester.pumpAndSettle();
    expect(location.prompts, 0);
    await tester.tap(find.byTooltip('موقعي'));
    await tester.pumpAndSettle();
    expect(find.text('لم يتم السماح بالموقع. يمكنك البحث بالخريطة دون تفعيل الموقع.'), findsOneWidget);
    expect(find.byKey(const ValueKey('permission-canvas')), findsOneWidget);
    expect(location.prompts, 1);
    expect(location.positions, 0);
    await closeUx(tester);
  });
}
