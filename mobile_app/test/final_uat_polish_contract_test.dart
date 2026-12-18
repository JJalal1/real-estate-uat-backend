import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/features/map/presentation/property_map_results_sheet.dart';
import 'package:real_estate_mobile/features/properties/domain/property_marker.dart';

void main() {
  test('property gallery and trust UI expose only real product capabilities', () {
    final source = File(
      'lib/features/properties/presentation/property_details_screen.dart',
    ).readAsStringSync();

    expect(source, contains('PropertyFullscreenGallery'));
    final gallery = File('lib/features/properties/presentation/property_fullscreen_gallery.dart').readAsStringSync();
    expect(gallery, contains('InteractiveViewer'));
    expect(source, contains('هوية المعلن متحققة'));
    expect(source, contains("verificationFlag('identity_reviewed')"));
    expect(source, isNot(contains('مشاهدات العقار')));
  });

  test('professional workspace prioritizes real next actions', () {
    final source = File(
      'lib/features/broker/presentation/broker_workspaces.dart',
    ).readAsStringSync();

    expect(source, contains('أدوات عملك'));
    expect(source, contains('brokerWorkspaceProvider'));
    expect(source, contains("brokerMap(data['needs_attention'])"));
    expect(source, isNot(contains('active_viewings')));
    expect(source, contains("badge: availability"));
    expect(source, contains("attention['availability_count']"));
    expect(source, contains("badge: unseenDeals"));
    expect(source, contains("attention['unseen_deal_count']"));
    expect(source, contains("badge: receivables"));
    expect(source, contains("attention['outstanding_receivables_count']"));
    expect(source, isNot(contains('activeAgreements')));
  });

  testWidgets('discovery remembers recent searches and reports result count clearly', (tester) async {
    final mapSource = File(
      'lib/features/map/presentation/map_screen.dart',
    ).readAsStringSync();
    final historySource = File(
      'lib/features/map/data/property_discovery_history_store.dart',
    ).readAsStringSync();

    expect(mapSource, contains('بحثت مؤخراً'));
    expect(mapSource, contains('_restoreDiscoveryHistory'));
    expect(historySource, contains('property_discovery_history_v1.json'));
    expect(historySource, contains('recent_searches'));
    expect(historySource, contains('last_filters'));

    const listing = PropertyMarker(id: 1, title: 'عقار اصطناعي', price: 100,
      currency: 'YER', latitude: 15.33, longitude: 44.22, distanceKm: 0);
    await tester.pumpWidget(MaterialApp(home: Scaffold(body: PropertyMapResultsSheet(
      items: const [listing], total: 3, more: true, collapsed: true,
      itemBuilder: (_) => const Text('عقار اصطناعي'),
    ))));
    final count = find.byKey(const ValueKey('map-results-count'));
    expect(tester.widget<Text>(count).data, '٣ نتيجة');
  });

  test('UAT network observability correlates slow calls without request payloads', () {
    final source = File('lib/core/network/api_client.dart').readAsStringSync();
    expect(source, contains('_RequestTimingInterceptor'));
    expect(source, contains('x-request-id'));
    expect(source, contains('duration_ms='));
    expect(source, isNot(contains('queryParameters.toString')));
  });
}
