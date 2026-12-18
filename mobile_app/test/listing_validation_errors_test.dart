import 'dart:convert';
import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/features/properties/domain/listing_account_draft.dart';
import 'package:real_estate_mobile/features/properties/domain/listing_validation_error.dart';
import 'package:real_estate_mobile/features/properties/domain/property_details.dart';
import 'package:real_estate_mobile/features/properties/presentation/listing_editor_screen.dart';
import 'package:real_estate_mobile/features/properties/presentation/rental_conditions_editor.dart';

import 'support/owner_ux_fixtures.dart' show loadUxFixtures;
import 'support/wave6_fakes.dart';
import 'wave6_product_ui_test.dart'
    show editorSnapshot, finishWave6, pumpWave6, textField;

DioException _validation(Map<String, dynamic> errors, {int status = 422}) {
  final request = RequestOptions(path: '/properties');
  return DioException(
      requestOptions: request,
      type: DioExceptionType.badResponse,
      response: Response(
          requestOptions: request,
          statusCode: status,
          data: {'message': 'The given data was invalid.', 'errors': errors}));
}

class _RejectedProperties extends Wave6Properties {
  _RejectedProperties(this.errors);
  Map<String, dynamic> errors;
  final inputs = <Map<String, dynamic>>[];

  @override
  Future<PropertyDetails> createListing(
    PropertyListingInput input, {
    List<String> imagePaths = const [],
    bool submitForReview = false,
    List<String> proofPaths = const [],
    String? ownerIdFrontPath,
    String? ownerIdBackPath,
    String? ownerSelfiePath,
    String? ownershipProofPath,
    String? editorDraftKey,
    int? editorDraftRevision,
  }) async {
    expect(submitForReview, isFalse);
    expect(editorDraftKey, isNotNull);
    expect(editorDraftRevision, greaterThan(0));
    inputs.add(input.toMap());
    throw _validation(errors);
  }
}

Future<void> _save(WidgetTester tester) async {
  await tester.tap(find.byTooltip('خيارات المسودة'));
  await tester.pumpAndSettle();
  await tester.tap(find.text('حفظ مسودة'));
  await tester.pumpAndSettle();
}

Future<void> _jump(WidgetTester tester, String field) async {
  final link = find.byKey(ValueKey('listing-server-jump-$field'));
  await tester.ensureVisible(link);
  await tester.pumpAndSettle();
  await tester.tap(link);
  await tester.pumpAndSettle();
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUpAll(loadUxFixtures);
  const channel = MethodChannel('real_estate/media');
  final messenger =
      TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
  setUp(() => messenger.setMockMethodCallHandler(channel, (call) async {
        if (call.method == 'labelListingPhoto') return {'building': .95};
        if (call.method == 'clearTemporaryFiles') return null;
        throw MissingPluginException(call.method);
      }));
  tearDown(() => messenger.setMockMethodCallHandler(channel, null));

  test('422 keeps every message and normalizes nested draft and image paths',
      () {
    final errors = ListingValidationError.fromError(_validation({
      'payload.fields.title': ['أكمل العنوان.', 'العنوان يحتاج توضيحًا.'],
      'images[0]': ['الصورة غير صالحة.'],
      'payload.rental_conditions.1.months': ['اختر مدة صالحة.'],
      'units_per_floor.2': ['عدد الشقق غير صالح.'],
      'fields.phone': ['رقم الاتصال غير صالح.'],
      'new_server_rule': ['مطلوب تحقق إضافي.'],
    }));
    expect(errors.map((e) => e.field), [
      'title',
      'images',
      'rental_conditions',
      'units_per_floor',
      'contact_phone',
      'new_server_rule'
    ]);
    expect(errors.first.messages, ['أكمل العنوان.', 'العنوان يحتاج توضيحًا.']);
    expect(errors.map((e) => e.step), [0, 2, 2, 2, 3, null]);
    expect(errors[1].label, 'الصورة 1');
    expect(errors[2].label, 'شرط الإيجار 2');
    expect(errors[3].label, 'شقق الدور 3');
    expect(errors.last.messages.single, 'مطلوب تحقق إضافي.');
  });

  test('malformed errors and non-422 failures do not create field errors', () {
    expect(
        ListingValidationError.fromError(_validation({
          'title': ['رفض']
        }, status: 403)),
        isEmpty);
    expect(ListingValidationError.fromError(StateError('offline')), isEmpty);
    expect(
        ListingValidationError.fromError(_validation({
          'title': [null, 5, '  ']
        })),
        isEmpty);
    final errors = ListingValidationError.fromError(
        _validation({'contact_phone': 'The contact phone is invalid.'}));
    expect(errors.single.messages.single, 'راجع رقم الاتصال ثم حاول مرة أخرى.');
  });

  for (final scale in [1.0, 2.4]) {
    testWidgets(
        '422 points to fields and steps without losing text or photos at $scale',
        (tester) async {
      final directory =
          Directory.systemTemp.createTempSync('listing-validation-');
      addTearDown(() => directory.deleteSync(recursive: true));
      final photo = File('${directory.path}/property.png')
        ..writeAsBytesSync(base64Decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
      final imageKey = newListingDraftKey();
      final recovery = Wave6Recovery({
        ...editorSnapshot(),
        'step': 3,
        'image_paths': [photo.path],
        'image_tokens': {photo.path: imageKey},
        'image_order': [imageKey],
        'media_version': 1
      });
      final drafts = Wave6Drafts();
      final properties = _RejectedProperties({
        // Deliberately not in editor-step order.
        'contact_phone': ['راجع رقم الاتصال مع المعلن.'],
        'images.0': ['اختر صورة أوضح للعقار.'],
        'area_value': ['المساحة تحتاج مراجعة.'],
        'governorate': ['راجع المحافظة المسجلة.'],
        'has_separate_majlis': ['راجع اختيار المجلس.'],
        'units_per_floor.1': ['راجع عدد شقق الدور الثاني.'],
        'title': ['العنوان يحتاج توضيحًا.', 'اذكر وصفًا مميزًا للعقار.'],
      });
      await pumpWave6(tester, const ListingEditorScreen(),
          properties: properties,
          recovery: recovery,
          drafts: drafts,
          scale: scale);
      await _save(tester);
      expect(properties.inputs, hasLength(1));
      expect(find.text('1/4'), findsOneWidget);
      expect(
          tester.widget<TextField>(textField('عنوان الإعلان')).controller!.text,
          'عقار للاختبار');
      final titleError = tester.widget<Text>(
          find.byKey(const ValueKey('listing-server-error-title')));
      expect(
          titleError.data, 'العنوان يحتاج توضيحًا.\nاذكر وصفًا مميزًا للعقار.');
      expect(recovery.snapshot!['image_paths'], [photo.path]);
      expect(recovery.snapshot!['image_order'], [imageKey]);
      expect(photo.existsSync(), isTrue);
      expect(drafts.drafts.values.single.images.keys, [imageKey]);

      await tester.ensureVisible(textField('عنوان الإعلان'));
      await tester.enterText(textField('عنوان الإعلان'), 'عنوان مصحح محفوظ');
      await tester.pump();
        expect(tester.widget<EditableText>(find.descendant(
          of: textField('عنوان الإعلان'), matching: find.byType(EditableText)))
          .focusNode.hasFocus, isTrue);
      expect(find.byKey(const ValueKey('listing-server-error-title')),
          findsNothing);
      expect(find.byKey(const ValueKey('listing-server-jump-images')),
          findsOneWidget);

      await _jump(tester, 'governorate');
      expect(find.text('2/4'), findsOneWidget);
      expect(tester.widget<TextField>(textField('المحافظة')).controller!.text,
          'صنعاء');
      expect(
          find
              .byKey(const ValueKey('listing-server-error-governorate'))
              .hitTestable(),
          findsOneWidget);
      expect(recovery.snapshot!['latitude'], 15.37);
      expect(recovery.snapshot!['longitude'], 44.19);
      await _jump(tester, 'has_separate_majlis');
      expect(find.text('3/4'), findsOneWidget);
      expect(
          find
              .byKey(const ValueKey('listing-server-error-has_separate_majlis'))
              .hitTestable(),
          findsOneWidget);
      await _jump(tester, 'units_per_floor');
      expect(
          tester
              .widget<Text>(find.byKey(
                  const ValueKey('listing-server-error-units_per_floor')))
              .data,
          'شقق الدور 2: راجع عدد شقق الدور الثاني.');
      expect(recovery.snapshot!['units_per_floor'], ['2', '1']);

      await _jump(tester, 'area_value');
      expect(find.text('3/4'), findsOneWidget);
      expect(find.byKey(const ValueKey('listing-server-error-area_value')),
          findsOneWidget);
      expect(
          tester
              .widget<TextField>(textField('المساحة بالمتر المربع'))
              .controller!
              .text,
          '160');
      expect(
          tester
              .widget<TextField>(textField('وصف العقار (اختياري)'))
              .controller!
              .text,
          'وصف كتبه الدلال');
      await _jump(tester, 'images');
      expect(
          find
              .byKey(const ValueKey('listing-server-error-images'))
              .hitTestable(),
          findsOneWidget);
      expect(
          tester
              .widget<Text>(
                  find.byKey(const ValueKey('listing-server-error-images')))
              .data,
          'الصورة 1: اختر صورة أوضح للعقار.');
      expect(find.text('صور الإعلان (1/12)'), findsOneWidget);
      expect(find.byTooltip('إزالة الصورة'), findsOneWidget);

      await _jump(tester, 'contact_phone');
      expect(find.text('4/4'), findsOneWidget);
      expect(
          tester.widget<TextField>(textField('رقم الاتصال')).controller!.text,
          '771234567');
      expect(find.byKey(const ValueKey('listing-server-error-contact_phone')),
          findsOneWidget);
      // Correcting one field neither dismisses other errors nor sends a listing.
      expect(properties.inputs, hasLength(1));
      properties.errors = {
        'images.0': ['الصورة ما زالت تحتاج مراجعة.']
      };
      await _save(tester);
      expect(properties.inputs, hasLength(2));
      expect(properties.inputs.last['title'], 'عنوان مصحح محفوظ');
      expect(find.byKey(const ValueKey('listing-server-jump-contact_phone')),
          findsNothing);
      expect(find.byKey(const ValueKey('listing-server-error-images')),
          findsOneWidget);
      expect(recovery.snapshot!['image_order'], [imageKey]);
      expect(tester.takeException(), isNull);
      await finishWave6(tester);
    });
  }

  testWidgets(
      'nested rental-condition errors return to the existing conditions with values intact',
      (tester) async {
    final initial = editorSnapshot();
    final conditions = [
      {'kind': 'duration', 'months': 12},
      {'kind': 'advance', 'months': 3},
    ];
    final recovery = Wave6Recovery({
      ...initial,
      'step': 3,
      'purpose': 'rent',
      'rental_conditions': conditions,
      'fields': {...initial['fields'] as Map, 'monthly_rent': '75000'}
    });
    final properties = _RejectedProperties({
      'rental_conditions.1.months': ['راجع أشهر المقدم.'],
    });
    await pumpWave6(tester, const ListingEditorScreen(),
        properties: properties, recovery: recovery, drafts: Wave6Drafts());
    await _save(tester);
    expect(properties.inputs, hasLength(1));
    expect(find.text('3/4'), findsOneWidget);
    expect(
        find
            .byKey(const ValueKey('listing-server-error-rental_conditions'))
            .hitTestable(),
        findsOneWidget);
    expect(
        tester
            .widget<Text>(find.byKey(
                const ValueKey('listing-server-error-rental_conditions')))
            .data,
        'شرط الإيجار 2: راجع أشهر المقدم.');
    expect(
        tester
            .widget<RentalConditionsEditor>(find.byType(RentalConditionsEditor))
            .value,
        conditions);
    expect(recovery.snapshot!['rental_conditions'], conditions);
    expect((recovery.snapshot!['fields'] as Map)['monthly_rent'], '75000');
    expect(tester.takeException(), isNull);
    await finishWave6(tester);
  });
}
