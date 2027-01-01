import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/features/discovery/presentation/marketplace_categories_screen.dart';
import 'package:real_estate_mobile/features/discovery/data/marketplace_repository.dart';
import 'package:real_estate_mobile/features/discovery/data/marketplace_search_session.dart';
import 'package:real_estate_mobile/features/discovery/data/smart_search_session.dart';
import 'package:real_estate_mobile/features/discovery/domain/smart_search_filters.dart';
import 'package:real_estate_mobile/features/properties/data/property_repository.dart';
import 'support/owner_ux_fixtures.dart';
import 'support/wave3_fakes.dart';
import 'wave2_home_search_test.dart' show Listings, row;

void main() {
  setUpAll(loadUxFixtures);
  test('map attribute changes never wait on a new Home GPS attempt', () async {
    final repo = Wave3PropertiesFake();
    final home = SmartSearchSession(Wave3AiFake(), repo), map = SmartSearchSession(Wave3AiFake(), repo);
    var gpsAttempts = 0;
    final pending = Completer<HomeLocation>();
    final owner = MarketplaceSearchController(home, map, () => const HomeLocation(),
      refreshLocation: () { gpsAttempts++; return pending.future; });
    addTearDown(() { owner.dispose(); home.dispose(); map.dispose(); });
    owner.enterMap();
    owner.chooseType('house',onMap:true);
    await Future<void>.delayed(Duration.zero);
    expect(map.snapshot.filters.values['type'],'house');
    expect(gpsAttempts,0);
    owner.choosePurpose('rent',onMap:true);
    await Future<void>.delayed(Duration.zero);
    expect(map.snapshot.filters.values['purpose'],'rent');
    expect(gpsAttempts,0);
  });
  testWidgets('first categories entry uses all purposes and retains two rental choices without a type migration', (tester) async {
    final listings = Listings()..respond = (_, __) async => ([row(1)], false);
    final scope = uxContainer(extra: [propertyRepositoryProvider.overrideWithValue(listings)]);
    await pumpUx(tester, scope, const MarketplaceCategoriesScreen());
    expect(listings.calls.single, {'ranked_search': 0, 'page': 1});
    expect(find.byKey(const ValueKey('section-property-1')), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('marketplace-category-purpose-rent')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('marketplace-category-type-apartment')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('marketplace-category-type-house')));
    await tester.pumpAndSettle();
    expect(listings.calls.last['types'], ['apartment', 'house']);
    expect(listings.calls.last, isNot(contains('type')));
    expect(listings.calls.last['purpose'], 'rent');
    await tester.tap(find.byKey(const ValueKey('marketplace-category-filters')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('section-filter-min_area_m2')), findsNothing);
    expect(find.byKey(const ValueKey('section-filter-min_bedrooms-3')), findsOneWidget);
    expect(find.byKey(const ValueKey('section-filter-location')), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('section-filter-apply')));
    await tester.pumpAndSettle();
    expect(listings.calls.last['types'], ['apartment', 'house']);
    expect(tester.takeException(), isNull);
    await closeUx(tester);
  });

  test('stale area is removed for rented apartments, the rental pair, and legacy floors only', () {
    for (final scope in [ {'type': 'apartment'}, {'types': ['apartment', 'house']}, {'type': 'floor'} ]) {
      final cleaned = SmartSearchFilters.fromMap({...scope, 'purpose': 'rent', 'min_area_m2': 500, 'max_area_m2': 900});
      expect(cleaned.values, isNot(contains('min_area_m2')));
      expect(cleaned.values, isNot(contains('max_area_m2')));
    }
    expect(SmartSearchFilters.fromMap({'type':'house','purpose':'rent','min_area_m2':50}).values['min_area_m2'],50);
    expect(SmartSearchFilters.fromMap({'type':'apartment','purpose':'sale','min_area_m2':50}).values['min_area_m2'],50);
  });

  test('map return applies current filters, ignores stale pop, and retains no child transfer', () async {
    final repo = Wave3PropertiesFake();
    final home = SmartSearchSession(Wave3AiFake(), repo), map = SmartSearchSession(Wave3AiFake(), repo);
    final owner = MarketplaceSearchController(home, map, () => const HomeLocation(label:'صنعاء',manual:true));
    addTearDown(() { owner.dispose(); home.dispose(); map.dispose(); });
    owner.applyFilters(SmartSearchFilters.fromMap({'purpose':'sale','min_price':100,'currency':'YER'}));
    await Future<void>.delayed(Duration.zero);
    final token = owner.enterMap();
    owner.choosePurpose('rent', onMap:true);
    owner.chooseType('apartment', onMap:true);
    map.updateViewport(south:15,west:44,north:16,east:45);
    await Future<void>.delayed(Duration.zero);
    owner.leaveMap(token);
    await Future<void>.delayed(Duration.zero);
    expect(home.snapshot.filters.values['purpose'],'rent');
    expect(home.snapshot.filters.values['type'],'apartment');
    expect(home.snapshot.filters.values['min_price'],100);
    expect(home.snapshot.filters.hasMapArea,isTrue);
    expect(owner.uiFor().mapEditor,isNull);
    final current = owner.enterMap();
    owner.leaveMap(token);
    expect(owner.isMapJourneyCurrent(current),isTrue);
  });
}
