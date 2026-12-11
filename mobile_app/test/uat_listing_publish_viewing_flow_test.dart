import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/features/properties/data/property_repository.dart';
import 'package:real_estate_mobile/features/properties/domain/property_details.dart';

class _FixtureAuth extends AuthRepository {
  _FixtureAuth(super.dio);

  @override
  Future<Options> requiredAuthOptions() async => Options(headers: {'Authorization': 'Bearer synthetic-owner'});
}

PropertyListingInput _input({bool? parking, bool evidence = false}) => PropertyListingInput(
  title: 'منزل اختبار', purpose: 'sale', type: 'house', price: 100000, latitude: 15.3, longitude: 44.2,
  hasParking: parking, ownershipDocumentType: evidence ? 'purchase_deed' : null,
  documentOwnerName: evidence ? 'اسم اصطناعي' : null, ownerRelationshipType: evidence ? 'heir' : null,
  ownerRelationshipNote: evidence ? 'إثبات اصطناعي' : null,
);

Dio _capture(List<RequestOptions> requests) {
  final dio = Dio();
  addTearDown(() => dio.close(force: true));
  dio.interceptors.add(InterceptorsWrapper(onRequest: (request, handler) {
    requests.add(request);
    handler.resolve(Response(requestOptions: request, data: <String, dynamic>{'data': {'id': 34}}));
  }));
  return dio;
}

void main() {
  group('Listing publish and ordinary conversation flow source guards', () {
    test('Phase 2 editor preserves explicit parking serialization', () async {
      final editor = await File(
        'lib/features/properties/presentation/listing_editor_screen.dart',
      ).readAsString();
      expect(editor, contains('String? _parkingChoice;'));
      expect(editor, contains("_parkingChoice == 'yes'"));
      expect(editor, contains('hasParking: _requiresStructure ? _parkingValue : null'));
      final requests = <RequestOptions>[];
      final dio = _capture(requests);
      final repo = PropertyRepository(dio, _FixtureAuth(dio));
      for (final parking in [true, false, null]) {
        await repo.createListing(_input(parking: parking));
      }
      final sent = requests.map((request) => Map.fromEntries((request.data as FormData).fields)['has_parking']);
      expect(sent.toList(), ['1', '0', null]);
    });

    test('listing editor separates draft preview and submit actions', () async {
      final legacyEntry = await File(
        'lib/features/properties/presentation/add_property_wizard_screen.dart',
      ).readAsString();
      final editor = await File(
        'lib/features/properties/presentation/listing_editor_screen.dart',
      ).readAsString();

      expect(legacyEntry, contains('ListingDraftEntryScreen'));
      expect(editor, contains("value: 'freehold'"));
      expect(editor, contains("value: 'waqf'"));
      expect(editor, contains("label: 'حفظ مسودة'"));
      expect(editor, contains("label: 'معاينة'"));
      expect(editor, contains('label: _submitLabel'));
      expect(editor, contains("'إعادة الإرسال للمراجعة' : 'نشر الإعلان'"));
      expect(editor, contains('submitForReview: false'));
      expect(editor, contains('publishListing(context, ref, draft.id)'));
      expect(editor, isNot(contains('submitForReview: true')));
      expect(editor, contains('هذه المعاينة لا تحفظ ولا تغيّر حالة الإعلان'));
    });

    test('legacy property-specific owner evidence can only use authenticated listing writes', () async {
      final listings = await File(
        'lib/features/properties/presentation/my_listings_screen.dart',
      ).readAsString();

      expect(listings, isNot(contains('إضافة إثبات')));
      expect(listings, isNot(contains('uploadProofDocuments')));
      final directory = await Directory.systemTemp.createTemp('synthetic-owner-evidence-');
      addTearDown(() => directory.delete(recursive: true));
      final file = await File('${directory.path}/synthetic.jpg').writeAsBytes([255, 216, 255, 217]);
      final requests = <RequestOptions>[];
      final dio = _capture(requests);
      final repo = PropertyRepository(dio, _FixtureAuth(dio));
      await repo.updateListing(34, _input(evidence: true), ownershipProofPath: file.path);
      final request = requests.single;
      final form = request.data as FormData;
      expect(request.path, '/properties/34');
      expect(request.headers['Authorization'], 'Bearer synthetic-owner');
      expect(Map.fromEntries(form.fields), containsPair('ownership_document_type', 'purchase_deed'));
      expect(Map.fromEntries(form.fields), containsPair('document_owner_name', 'اسم اصطناعي'));
      expect(Map.fromEntries(form.fields), containsPair('owner_relationship_type', 'heir'));
      expect(Map.fromEntries(form.fields), containsPair('owner_relationship_note', 'إثبات اصطناعي'));
      expect(Map.fromEntries(form.fields).containsKey('submit_for_review'), isFalse);
      expect(form.files.map((entry) => entry.key), ['ownership_proof']);
    });

    test('property conversation remains available while independent viewing actions retire', () async {
      final details = await File(
        'lib/features/properties/presentation/property_details_screen.dart',
      ).readAsString();
      final conversation = await File(
        'lib/features/messages/presentation/conversation_screen.dart',
      ).readAsString();

      expect(details, contains('startForProperty(property.id)'));
      expect(details, contains("context.push('/messages/\${thread.id}?property_id=\${property.id}')"));
      expect(conversation, contains('BrokerConversationTools'));
      expect(conversation, isNot(contains('bookingRepositoryProvider')));
      expect(conversation, isNot(contains('طلب معاينة مرتبط بهذه المحادثة')));
      expect(conversation, isNot(contains('_bookingAction')));
      expect(conversation, contains('تنسيق زيارة العقار'));
    });
  });
}
