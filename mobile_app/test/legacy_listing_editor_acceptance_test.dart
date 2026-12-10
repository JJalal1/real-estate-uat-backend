import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:real_estate_mobile/core/local/listing_recovery_store.dart';
import 'package:real_estate_mobile/core/offline/offline_connection.dart';
import 'package:real_estate_mobile/core/platform/voice_input.dart';
import 'package:real_estate_mobile/core/widgets/app_components.dart';
import 'package:real_estate_mobile/features/properties/data/listing_account_draft_repository.dart';
import 'package:real_estate_mobile/features/properties/data/property_repository.dart';
import 'package:real_estate_mobile/features/properties/domain/listing_account_draft.dart';
import 'package:real_estate_mobile/features/properties/domain/listing_contact_policy.dart';
import 'package:real_estate_mobile/features/properties/domain/property_details.dart';
import 'package:real_estate_mobile/features/properties/domain/property_sai.dart';
import 'package:real_estate_mobile/features/properties/presentation/listing_editor_screen.dart';
import 'package:real_estate_mobile/features/properties/presentation/property_location_preview.dart';

import 'support/owner_ux_fixtures.dart';
import 'support/wave3_fakes.dart';
import 'support/wave6_fakes.dart';
import 'wave6_product_ui_test.dart' show textField;

PropertyDetails _listing({int id = 44, String type = 'apartment', String floor = '8',
  bool owner = true, String purpose = 'sale', double? monthlyRent}) => PropertyDetails.fromJson({
  'id': id, 'is_owner': owner, 'title': 'عنوان الإعلان الأصلي', 'description': 'وصف أصلي محفوظ',
  'type': type, 'purpose': purpose, 'price': purpose == 'rent' ? 360000 : 10000000,
  'currency': 'YER', 'monthly_rent': monthlyRent, 'listing_input_version': 4,
  'rental_term_months': purpose == 'rent' ? 12 : null, 'advance_months': purpose == 'rent' ? 3 : null,
  'floor_number': floor, 'unit_number': type == 'floor' ? null : '2',
  'building_reference': 'المبنى المحفوظ', 'tenure_type': 'freehold',
  'area_value': 160, 'area_unit': 'sqm', 'bedrooms': 3, 'bathrooms': 2,
  'has_parking': false, 'building_facade': 'north', 'contact_phone': '771234567',
  'address': 'صنعاء، حدة', 'latitude': 15.37, 'longitude': 44.19,
  'status': 'draft', 'review_status': 'draft', 'can_edit': owner,
  'images': [{'id': 81, 'url': 'https://real-estate-uat-api-frankfurt.onrender.com/api/property-media/81',
    'sort_order': 0, 'is_primary': true}],
});

Map<String, dynamic> _snapshot({int? propertyId = 44, String type = 'apartment',
  String floor = 'الثامن', String purpose = 'sale', String monthlyRent = '', int step = 2}) => {
  'editor_version': 11, 'draft_kind': 'saved', 'type_confirmed': true, 'purpose_confirmed': true,
  'step': step, 'type': type, 'purpose': purpose, 'currency': 'YER', 'tenure_type': 'freehold',
  'latitude': 15.37, 'longitude': 44.19, 'parking': 'no', 'facade': 'north', 'area_unit': 'sqm',
  if (propertyId != null) 'server_property_id': propertyId,
  'media_version': 1, 'image_order': propertyId == null ? <String>[] : ['property-81'],
  'rental_conditions': purpose == 'rent' ? [{'kind': 'duration', 'months': 12}, {'kind': 'advance', 'months': 3}] : [],
  'fields': {'title': 'عنوان من مسودة الحساب', 'description': 'وصف لم نفقده بعد الاستعادة',
    'price': '10000000', 'monthly_rent': monthlyRent, 'area': '160', 'bedrooms': '3', 'bathrooms': '2',
    'governorate': 'صنعاء', 'neighborhood': 'حدة', 'building_reference': 'المبنى المحفوظ',
    'unit_number': type == 'floor' ? '' : '2', 'floor_number': floor, 'phone': '771234567'},
};

class _Properties extends Wave6Properties {
  _Properties(this.property);
  final PropertyDetails property;
  final detailsRequests = <int>[], saiRequests = <int>[];
  final updates = <({int id, Map<String, dynamic> data, String? key, int? revision})>[];
  int creates = 0;
  Completer<PropertyDetails>? pendingDetails;
  @override
  Future<PropertyDetails> details(int id) async {
    detailsRequests.add(id);
    return pendingDetails == null ? property : pendingDetails!.future;
  }
  @override
  Future<PropertySaiEnvelope> saiForEditor(int id) async {
    saiRequests.add(id);
    return const PropertySaiEnvelope();
  }
  @override
  Future<ListingContactPolicy> listingContactPolicy() async => const ListingContactPolicy();
  @override
  Future<PropertyDetails> updateListing(int propertyId, PropertyListingInput input, {
    List<String> imagePaths = const [], bool replaceImages = false, bool submitForReview = false,
    List<String> proofPaths = const [], String? ownerIdFrontPath, String? ownerIdBackPath,
    String? ownerSelfiePath, String? ownershipProofPath, String? editorDraftKey, int? editorDraftRevision,
  }) async {
    expect(submitForReview, isFalse);
    expect(imagePaths, isEmpty);
    expect(replaceImages, isFalse);
    updates.add((id: propertyId, data: input.toMap(), key: editorDraftKey, revision: editorDraftRevision));
    return property;
  }
  @override
  Future<PropertyDetails> createListing(PropertyListingInput input, {
    List<String> imagePaths = const [], bool submitForReview = false, List<String> proofPaths = const [],
    String? ownerIdFrontPath, String? ownerIdBackPath, String? ownerSelfiePath,
    String? ownershipProofPath, String? editorDraftKey, int? editorDraftRevision,
  }) async {
    creates++;
    throw StateError('An invalid legacy identity must not create a listing');
  }
}

Future<void> _pump(WidgetTester tester, ListingEditorScreen editor, {
  required _Properties properties, required Wave6Drafts drafts, Wave6Recovery? recovery,
  UxAuth? auth, bool pending = false, OfflineConnectionController? connection,
}) async {
  final container = uxContainer(auth: auth ?? UxAuth(uxUser(id: 1, type: 'broker')), extra: [
    propertyRepositoryProvider.overrideWithValue(properties),
    listingAccountDraftRepositoryProvider.overrideWithValue(drafts),
    listingRecoveryStoreProvider.overrideWithValue(recovery ?? Wave6Recovery()),
    voiceInputProvider.overrideWithValue(Wave3VoiceFake()),
    if (connection != null) offlineConnectionProvider.overrideWith((ref) => connection),
    propertyMapPreviewBuilderProvider.overrideWithValue((context, latitude, longitude) => const SizedBox.shrink()),
  ]);
  final router = GoRouter(initialLocation: '/home', routes: [
    GoRoute(path: '/home', builder: (_, __) => const Scaffold(body: Text('قبول محلي'))),
    GoRoute(path: '/edit', builder: (_, __) => editor),
    GoRoute(path: '/my-listings', builder: (_, __) => const Scaffold(body: Text('إعلانات الحساب'))),
  ]);
  addTearDown(router.dispose);
  await pumpUx(tester, container, const SizedBox.shrink(), router: router);
  unawaited(router.push<void>('/edit'));
  await uxFrames(tester);
  if (!pending) await tester.pumpAndSettle();
}

Future<void> _save(WidgetTester tester) async {
  if (find.byTooltip('خيارات المسودة').evaluate().isEmpty) {
    await tester.tap(find.text('التالي'));
    await tester.pumpAndSettle();
  }
  await tester.tap(find.byTooltip('خيارات المسودة'));
  await tester.pumpAndSettle();
  await tester.tap(find.text('حفظ مسودة'));
  await tester.pumpAndSettle();
}

ListingAccountDraft _draft(Map<String, dynamic> payload, {int? propertyId = 44}) =>
    ListingAccountDraft(key: newListingDraftKey(), propertyId: propertyId, revision: 3, payload: payload);

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUpAll(loadUxFixtures);

  for (final type in ['apartment', 'floor']) {
    for (final payloadLink in [true, false]) {
      testWidgets('owned legacy $type with payload link $payloadLink restores floor and photos then sends the full v9 update', (tester) async {
        final property = _listing(type: type), properties = _Properties(_listing(type: type));
        final payload = _snapshot(type: type);
        if (!payloadLink) payload.remove('server_property_id');
        final draft = _draft(payload);
        final drafts = Wave6Drafts()..drafts[draft.key] = draft;
        await _pump(tester, ListingEditorScreen(accountDraft: draft), properties: properties, drafts: drafts);
        expect(properties.detailsRequests, [property.id]);
        final field = find.byKey(const ValueKey('listing-floor-select'));
        final selector = tester.widget<AppSelectField<String>>(field);
        expect(selector.value, '8');
        expect(selector.items.where((item) => item.value == '8'), hasLength(1));
        expect(selector.items.any((item) => item.value == '9'), isFalse);
        expect(find.text('اختر دورًا من الأرضي إلى السابع.'), findsNothing);
        expect(find.text('صور الإعلان (1/12)'), findsOneWidget);
        expect(tester.widget<TextField>(textField('وصف العقار (اختياري)')).controller!.text,
          'وصف لم نفقده بعد الاستعادة');
        await _save(tester);
        expect(properties.updates, hasLength(1));
        final sent = properties.updates.single;
        expect(sent.id, 44);
        expect(sent.key, draft.key);
        expect(sent.revision, greaterThan(3));
        expect(sent.data['listing_input_version'], 9);
        expect(sent.data['type'], type);
        expect(sent.data['floor_number'], '8');
        expect(sent.data['title'], 'عنوان من مسودة الحساب');
        expect(sent.data['description'], 'وصف لم نفقده بعد الاستعادة');
        expect(sent.data['price'], 10000000);
        expect(drafts.saves.last['type'], type);
        expect((drafts.saves.last['fields'] as Map)['floor_number'], '8');
        expect(drafts.saves.last['image_order'], ['property-81']);
        expect(properties.creates, 0);
        expect(tester.takeException(), isNull);
        await closeUx(tester);
      });
    }
  }

  for (final scenario in ['new', 'changed', 'public', 'public-floor-top-only']) {
    testWidgets('$scenario cannot acquire an out of range floor from recovery input', (tester) async {
      final property = _listing(owner: !scenario.startsWith('public'),
        type: scenario == 'public-floor-top-only' ? 'floor' : 'apartment');
      final properties = _Properties(property);
      final linked = scenario != 'new';
      final payload = _snapshot(propertyId: linked ? 44 : null, type: property.type,
        floor: scenario == 'changed' ? '9' : '8');
      if (scenario == 'public-floor-top-only') payload.remove('server_property_id');
      final draft = _draft(payload, propertyId: linked ? 44 : null);
      final drafts = Wave6Drafts()..drafts[draft.key] = draft;
      await _pump(tester, ListingEditorScreen(accountDraft: draft), properties: properties, drafts: drafts);
      final selector = tester.widget<AppSelectField<String>>(find.byKey(const ValueKey('listing-floor-select')));
      expect(selector.value, isNull);
      expect(selector.items.any((item) => item.value == '8' || item.value == '9'), isFalse);
      expect(find.text('اختر دورًا من الأرضي إلى السابع.'), findsOneWidget);
      await tester.tap(find.text('التالي'));
      await tester.pumpAndSettle();
      expect(find.text('3/4'), findsOneWidget);
      expect(properties.updates, isEmpty);
      expect(properties.creates, 0);
      expect(tester.widget<TextField>(textField('وصف العقار (اختياري)')).controller!.text,
        'وصف لم نفقده بعد الاستعادة');
      expect(find.text('صور الإعلان (${linked ? 1 : 0}/12)'), findsOneWidget);
      expect(tester.takeException(), isNull);
      await closeUx(tester);
    });
  }

  for (final payloadLink in [true, false]) {
    testWidgets('offline legacy floor with payload link $payloadLink waits for owned details and completes after reconnect without reopening', (tester) async {
      final property = _listing(type: 'floor'), properties = _Properties(_listing(type: 'floor'));
      final payload = _snapshot(type: 'floor', step: 3);
      if (!payloadLink) payload.remove('server_property_id');
      final draft = _draft(payload);
      final drafts = Wave6Drafts()..drafts[draft.key] = draft;
      final recovery = Wave6Recovery();
      final connection = OfflineConnectionController()..offline();
      await _pump(tester, ListingEditorScreen(accountDraft: draft), properties: properties,
        drafts: drafts, recovery: recovery, connection: connection);
      expect(properties.detailsRequests, isEmpty);
      await _save(tester);
      expect(properties.updates, isEmpty);
      expect(drafts.saves, isEmpty);
      expect(recovery.snapshot!['type'], 'floor');
      expect(recovery.snapshot!['unit_occupies_entire_floor'], isTrue);
      expect(recovery.snapshot!['image_order'], ['property-81']);
      expect((recovery.snapshot!['fields'] as Map)['description'], 'وصف لم نفقده بعد الاستعادة');
      connection.online();
      await tester.pumpAndSettle();
      await _save(tester);
      expect(properties.detailsRequests, [property.id]);
      expect(properties.updates, hasLength(1));
      final sent = properties.updates.single;
      expect(sent.id, property.id);
      expect(sent.data['listing_input_version'], 9);
      expect(sent.data['type'], 'floor');
      expect(sent.data['floor_number'], '8');
      expect(sent.data['title'], 'عنوان من مسودة الحساب');
      expect(sent.data['description'], 'وصف لم نفقده بعد الاستعادة');
      expect(drafts.saves.last['image_order'], ['property-81']);
      expect(properties.creates, 0);
      expect(tester.takeException(), isNull);
      await closeUx(tester);
    });
  }

  testWidgets('a payload cannot borrow the linked property identity from another draft', (tester) async {
    final properties = _Properties(_listing(id: 45, floor: '3'));
    final draft = _draft(_snapshot(propertyId: 44), propertyId: 45);
    final drafts = Wave6Drafts()..drafts[draft.key] = draft;
    await _pump(tester, ListingEditorScreen(accountDraft: draft), properties: properties, drafts: drafts);
    expect(find.byKey(const ValueKey('listing-floor-select')), findsNothing);
    expect(find.byTooltip('خيارات المسودة'), findsNothing);
    expect(find.text('عنوان من مسودة الحساب'), findsNothing);
    expect(properties.detailsRequests, isEmpty);
    expect(properties.updates, isEmpty);
    expect(drafts.saves, isEmpty);
    expect(tester.takeException(), isNull);
    await closeUx(tester);
  });

  testWidgets('an old account details response cannot unlock a legacy floor after account switching', (tester) async {
    final auth = UxAuth(uxUser(id: 1, type: 'broker'));
    final properties = _Properties(_listing())..pendingDetails = Completer<PropertyDetails>();
    final draft = _draft(_snapshot());
    final drafts = Wave6Drafts()..drafts[draft.key] = draft;
    await _pump(tester, ListingEditorScreen(accountDraft: draft), properties: properties,
      drafts: drafts, auth: auth, pending: true);
    expect(properties.detailsRequests, [44]);
    auth.change(uxUser(id: 2, type: 'broker'));
    await tester.pump();
    properties.pendingDetails!.complete(_listing());
    await tester.pumpAndSettle();
    expect(find.text('تغيّر الحساب. عُد وافتح مسودات الحساب الحالي.'), findsOneWidget);
    expect(find.byKey(const ValueKey('listing-floor-select')), findsNothing);
    expect(find.text('عنوان من مسودة الحساب'), findsNothing);
    expect(properties.saiRequests, isEmpty);
    expect(properties.updates, isEmpty);
    expect(drafts.saves, isEmpty);
    expect(tester.takeException(), isNull);
    await closeUx(tester);
  });

  for (final monthly in <double?>[null, 0]) {
    testWidgets('title changes with monthly rent $monthly stay a checkpoint without inferring a price', (tester) async {
      final property = _listing(floor: '3', purpose: 'rent', monthlyRent: monthly);
      final properties = _Properties(property);
      final draft = _draft(_snapshot(floor: '3', purpose: 'rent', monthlyRent: monthly == null ? '' : '0', step: 3));
      final drafts = Wave6Drafts()..drafts[draft.key] = draft;
      await _pump(tester, ListingEditorScreen(accountDraft: draft), properties: properties, drafts: drafts);
      await _save(tester);
      expect(properties.updates, isEmpty);
      expect(properties.creates, 0);
      expect((drafts.saves.last['fields'] as Map)['monthly_rent'], monthly == null ? '' : '0');
      expect((drafts.saves.last['fields'] as Map)['title'], 'عنوان من مسودة الحساب');
      expect(drafts.saves.last['image_order'], ['property-81']);
      expect(property.editablePrice, 360000);
      expect(property.monthlyRent, monthly);
      expect(tester.takeException(), isNull);
      await closeUx(tester);
    });
  }
}
