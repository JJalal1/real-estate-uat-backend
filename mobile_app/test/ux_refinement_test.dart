import 'package:dio/dio.dart';
import 'support/wave6_fakes.dart';
import 'package:real_estate_mobile/features/properties/data/listing_account_draft_repository.dart';
import 'package:real_estate_mobile/features/properties/domain/listing_account_draft.dart';
import 'dart:io';
import 'dart:convert';
import 'dart:ui' as ui;
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'support/sai_menu.dart';
import 'package:go_router/go_router.dart';
import 'package:real_estate_mobile/core/local/listing_recovery_store.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/core/theme/app_theme.dart';
import 'package:real_estate_mobile/features/properties/presentation/property_summary_card.dart';
import 'package:real_estate_mobile/features/discovery/data/ai_repository.dart';
import 'support/wave3_fakes.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/discovery/domain/assisted_property_search.dart';
import 'package:real_estate_mobile/features/discovery/presentation/assisted_search_screen.dart';
import 'package:real_estate_mobile/features/messages/data/message_repository.dart';
import 'package:real_estate_mobile/features/messages/domain/message_models.dart';
import 'package:real_estate_mobile/features/messages/domain/notification_destination.dart';
import 'package:real_estate_mobile/features/messages/presentation/notifications_screen.dart';
import 'package:real_estate_mobile/features/properties/data/property_repository.dart';
import 'package:real_estate_mobile/features/properties/domain/property_details.dart';
import 'package:real_estate_mobile/features/properties/domain/property_sai.dart';
import 'package:real_estate_mobile/features/properties/presentation/listing_editor_screen.dart';
import 'broker_experience_ui_test.dart' show BrokerTestAuth;

const _policy = PropertySaiManagement(configured: false, advertiserType: 'broker',
  fixedRatePercent: 1, brokerMaxRatePercent: 5, fallbackPlatformSharePercent: 100, professionalPlatformSharePercent: 10,
  platformTermsMessage: 'للتطبيق نسبة مقدارها 10% من مبلغ السعي عند إتمام الصفقة.');

class _Recovery extends ListingRecoveryStore {
  @override
  Future<List<Map<String,dynamic>>> saved(int userId) async => [];
  @override
  Future<void> pinExplicitSave(int userId, {bool preserveUnclassified = false}) async {}
  @override
  Future<void> deleteSaved(int userId, String key) async {}

  _Recovery(this.snapshot);
  Map<String, dynamic>? snapshot;
  @override
  Future<Map<String, dynamic>?> read(int userId, int? listingId) async => snapshot;
  @override
  Future<void> write(int userId, int? listingId, Map<String, dynamic> value, List<String> paths) async { snapshot = value; }
  @override
  Future<void> clear(int userId, int? listingId) async { snapshot = null; }
}

class _Properties implements PropertyRepository {
  _Properties({this.configuredTerms});
  final PropertySaiManagement? configuredTerms;
  final writes = <String>[];
  Map<String, dynamic>? lastInput, lastQuery;
  String? payer, choiceBasis;
  double? rate;
  bool deferred = false;
  bool modernPolicy = true;
  void Function()? onCanonicalDraftWrite;
  String? amountType;
  double? fixedAmount;
  @override
  Future<PropertySaiManagement> saiPolicy(String purpose) async {
    if (!modernPolicy) throw PropertySaiIssue.unsupportedPolicy;
    return purpose == 'sale' ? _policy : const PropertySaiManagement(
      configured: false, advertiserType: 'broker', fixedRatePercent: 20,
      brokerMaxRatePercent: 100, fallbackPlatformSharePercent: 100, professionalPlatformSharePercent: 10);
  }
  @override
  Future<(List<PropertySummary>, bool)> searchListings(Map<String, dynamic> filters, {int page = 1, CancelToken? cancelToken, bool refresh = false}) async {
    lastQuery = filters;
    return ([PropertySummary.fromJson({'id': 11, 'title': 'شقة من نتائج الخادم', 'type': 'apartment',
      'purpose': 'rent', 'price': 300000, 'monthly_rent': 100000, 'currency': 'YER', 'latitude': 13.5, 'longitude': 44.0})], false);
  }
  @override
  Future<PropertyDetails> details(int id) async => PropertyDetails.fromJson({'id': id,
    'title': 'مسودة محفوظة', 'purpose': 'sale', 'type': 'house', 'price': 10000000, 'floors_count':2,'units_per_floor':[2,1], 'contact_phone':'771234567',
    'latitude': 15.3694, 'longitude': 44.1910, 'status': 'draft', 'images': []});
  @override
  Future<PropertySaiEnvelope> saiForEditor(int id) async => PropertySaiEnvelope(management:
    configuredTerms ?? PropertySaiManagement(configured: true, advertiserType: 'broker', purpose: 'sale',
      requestedBrokerRatePercent: rate ?? 2, saiRatePercent: rate ?? 2, brokerMaxRatePercent: 5,
      platformSharePercent: rate == null ? 20 : 10, professionalPlatformSharePercent: 10,
      platformTermsStatus: 'accepted'));
  @override
  dynamic noSuchMethod(Invocation invocation) {
    if (invocation.memberName == #createListing || invocation.memberName == #updateListing) {
      writes.add('draft');
      onCanonicalDraftWrite?.call();
      final input = invocation.positionalArguments.last as PropertyListingInput;
      lastInput = input.toMap();
      return Future<PropertyDetails>.value(PropertyDetails.fromJson({'id': 500, ...lastInput!, 'status': 'draft', 'review_status': 'draft', 'images': [],
        'units_per_floor': input.unitsPerFloor, 'rental_conditions': lastInput!['rental_conditions'] is String ? jsonDecode(lastInput!['rental_conditions'] as String) : const []}));
    }
    if (invocation.memberName == #submitListing) {
      writes.add('submit');
      return Future<PropertyDetails>.value(PropertyDetails.fromJson({
        'id': invocation.positionalArguments.single,
        'title': lastInput!['title'],
        'purpose': lastInput!['purpose'],
        'type': lastInput!['type'],
        'status': 'pending_review',
        'images': [],
      }));
    }
    if (invocation.memberName == #configureSai) {
      choiceBasis = invocation.namedArguments[#choiceBasis] as String?;
      deferred = invocation.namedArguments[#deferPlatformTerms] == true;
      writes.add('sai'); payer = invocation.namedArguments[#payer] as String?;
      rate = invocation.namedArguments[#brokerRatePercent] as double?;
      amountType = invocation.namedArguments[#amountType] as String?;
      fixedAmount = invocation.namedArguments[#fixedAmount] as double?;
      return Future<PropertySaiEnvelope>.value(const PropertySaiEnvelope(management: _policy));
    }
    throw UnimplementedError('$invocation');
  }
}

class _Messages implements MessageRepository {
  bool read = false;
  @override
  Future<List<AppNotificationItem>> notifications() async => [AppNotificationItem.fromJson({
    'id': 8, 'type': 'broker_availability_due', 'title': 'أكد توفر إعلاناتك',
    'body': 'لديك إعلانات تحتاج تأكيد التوفر.', 'created_at': DateTime.now().toUtc().toIso8601String(),
    if (read) 'read_at': DateTime.now().toUtc().toIso8601String(),
  })];
  @override
  Future<NotificationPage> notificationsPage({int page = 1, int perPage = 40,
      bool platformHistory = false, bool unreadOnly = false}) async {
    final rows = (await notifications()).where((item) =>
      platformHistory && !unreadOnly || !item.isRead).toList(growable: false);
    return NotificationPage(items: rows, currentPage: page, lastPage: page,
      total: rows.length, unreadCount: platformHistory ? (read ? 0 : 1) : null);
  }
  @override
  Future<void> readNotification(int id) async { read = true; }
  @override
  Future<void> readAllPlatformNotifications() async { read = true; }
  @override
  dynamic noSuchMethod(Invocation invocation) => throw UnimplementedError();
}

Map<String, dynamic> _snapshot({int step = 2, String type = 'house'}) => {
  'sai_policy_version': 2, 'sai_choice_confirmed': true, 'sai_choice_basis': 'sale|YER|10000000.00',
  'editor_version': 4, if(type=='house'||type=='building') 'units_per_floor':['2','1'], 'step': step, 'type': type, 'purpose': 'sale', 'tenure_type': 'freehold',
  'latitude': 15.3694, 'longitude': 44.1910, 'parking': 'no', 'facade': 'north', 'sai_touched': true, 'sai_terms_accepted': true,
  'fields': {if(type=='house'||type=='building')'floors_count':'2',if(type=='shop')'shop_openings':'2','phone':'771234567','title': 'منزل اختبار التحسين', 'description': 'وصف العقار', 'price': '10000000',
    'area': '160', 'bedrooms': '3', 'bathrooms': '2', 'governorate': 'صنعاء', 'district': 'حدة',
    'floor_number': type == 'floor' || type == 'apartment' ? '3' : '',
    'unit_number': type == 'apartment' ? 'شمالية' : '', 'broker_sai_rate_percent': '2'},
};

Future<void> _pump(WidgetTester tester, Widget child, {Map<String, dynamic>? snapshot, _Properties? properties,
  _Messages? messages, AiRepository? ai, double scale = 1, GlobalKey? boundary, GoRouter? router, Wave6Drafts? drafts}) async {
  tester.view.physicalSize = const Size(412, 915); tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.resetPhysicalSize); addTearDown(tester.view.resetDevicePixelRatio);
  await tester.pumpWidget(ProviderScope(overrides: [
    listingAccountDraftRepositoryProvider.overrideWithValue(drafts ?? Wave6Drafts()),
    authControllerProvider.overrideWith(() => BrokerTestAuth(1)),
    listingRecoveryStoreProvider.overrideWithValue(_Recovery(snapshot)),
    propertyRepositoryProvider.overrideWithValue(properties ?? _Properties()),
    messageRepositoryProvider.overrideWithValue(messages ?? _Messages()),
    aiRepositoryProvider.overrideWithValue(ai ?? Wave3AiFake()),
  ], child: router == null ? MaterialApp(theme: AppTheme.light,
    builder: (context, child) => MediaQuery(data: MediaQuery.of(context).copyWith(textScaler: TextScaler.linear(scale)),
      child: RepaintBoundary(key: boundary, child: child!)), home: child) : MaterialApp.router(theme: AppTheme.light, routerConfig: router)));
  await tester.pumpAndSettle();
}

Future<void> _capture(WidgetTester tester, GlobalKey key, String name) async {
  final boundary = key.currentContext!.findRenderObject()! as RenderRepaintBoundary;
  await tester.runAsync(() async {
    final image = await boundary.toImage(pixelRatio: 2);
    final bytes = await image.toByteData(format: ui.ImageByteFormat.png);
    final out = File('build/broker-preview/refinement-$name.png');
    await out.parent.create(recursive: true); await out.writeAsBytes(bytes!.buffer.asUint8List()); image.dispose();
  });
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUpAll(() async {
    for (final name in ['sans-serif', 'NotoSansArabic']) {
      await (FontLoader(name)..addFont(rootBundle.load('assets/fonts/NotoSansArabic-Regular.ttf'))).load();
    }
    final primary = FontLoader('PrimaryFont');
    for (final weight in ['Regular', 'Medium', 'SemiBold', 'Bold', 'ExtraBold']) { primary.addFont(rootBundle.load('assets/ebroker/fonts/Manrope-$weight.ttf')); }
    await primary.load();
    final root = Platform.environment['FLUTTER_ROOT']!;
    final icons = await File('$root/bin/cache/artifacts/material_fonts/MaterialIcons-Regular.otf').readAsBytes();
    await (FontLoader('MaterialIcons')..addFont(Future.value(icons.buffer.asByteData()))).load();
  });

  test('Arabic brief produces real editable rental filters with monthly price basis', () {
    for (final brief in ['أبغى شقة إيجار في تعز، 3 غرف، أقل من 150 ألف', 'شقة إيجار في تعز، ٣ غرف، حتى ١٥٠٬٠٠٠']) {
      final parsed = AssistedPropertySearch.parse(brief.replaceAll('٬', ','));
      expect(parsed.apiFilters, {'type': 'apartment', 'purpose': 'rent', 'search': 'تعز',
        'min_bedrooms': 3, 'max_monthly_rent': 150000.0, 'currency': 'YER'});
      expect(parsed.without('price').apiFilters.containsKey('max_monthly_rent'), isFalse);
      expect(parsed.without('price').apiFilters.containsKey('currency'), isFalse);
    }
    expect(AssistedPropertySearch.parse('ابحث عن مكان مريح قريب من عملي').isEmpty, isTrue);
    expect(AssistedPropertySearch.parse('فيلا أو شقة للبيع').type, isNull);
  });

  test('commission quote follows supplied policy and zero fallback rather than a hardcoded platform percentage', () {
    const alternate = PropertySaiManagement(configured: false, advertiserType: 'broker',
      fixedRatePercent: 1, brokerMaxRatePercent: 5, fallbackPlatformSharePercent: 100, professionalPlatformSharePercent: 17.5);
    final quote = PropertySaiQuote.calculate(alternate, 2, 10000000)!;
    expect(quote.total, 200000); expect(quote.platform, 35000); expect(quote.net, 165000);
    final fallback = PropertySaiQuote.calculate(alternate, 0, 10000000)!;
    expect(fallback.total, 100000); expect(fallback.net, 0);
    expect(PropertySaiQuote.calculate(alternate, 5.1, 10000000), isNull);
    expect(PropertySaiQuote.calculate(alternate, double.nan, 10000000), isNull);
  });

  for (final type in ['building', 'house', 'apartment', 'shop']) {
    testWidgets('$type asks only meaningful unit and floor questions', (tester) async {
      final key = GlobalKey();
      await _pump(tester, const ListingEditorScreen(), snapshot: _snapshot(type: type), boundary: key);
      expect(find.text('اسم أو رقم المبنى'), findsNothing);
      expect(find.text('رقم الشقة أو موضعها داخل الدور'), type == 'apartment' ? findsOneWidget : findsNothing);
      expect(find.text('الشقة في الدور'), type == 'apartment' || type == 'floor' ? findsOneWidget : findsNothing);
      if (type == 'floor') await _capture(tester, key, 'floor');
      if(type=='shop'){expect(find.byType(CheckboxListTile),findsNothing);expect(find.text('موقف سيارة'),findsNothing);}
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('new apartment removes whole-floor choice even from an old local recovery', (tester) async {
    final recovery = _snapshot(type: 'apartment')..['unit_occupies_entire_floor'] = true;
    await _pump(tester, const ListingEditorScreen(), snapshot: recovery);
    expect(find.text('الوحدة تشغل الدور كاملًا'), findsNothing);
    expect(find.byKey(const ValueKey('unit-whole-floor')), findsNothing);
    expect(find.text('رقم الشقة أو موضعها داخل الدور'), findsOneWidget);
    expect(find.text('الشقة في الدور'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('rental apartment hides area and elevator but photos still gate specifications', (tester) async {
    final recovery = _snapshot(type: 'apartment')..['purpose'] = 'rent';
    (recovery['fields'] as Map<String, String>).addAll({'area': '', 'monthly_rent': '100000'});
    final boundary = GlobalKey();
    await _pump(tester, const ListingEditorScreen(), snapshot: recovery, boundary: boundary);
    await _capture(tester, boundary, 'wave4-specifications');
    expect(find.text('المساحة (اختياري)'), findsNothing);
    expect(find.text('وحدة المساحة'), findsNothing);
    expect(find.text('المصعد'), findsNothing);
    expect(find.text('موضع الشقة داخل الدور (اختياري)'), findsOneWidget);
    expect(find.text('الشقة في الدور'), findsOneWidget);
    expect(find.text('الوحدة تشغل الدور كاملًا'), findsNothing);
    await tester.ensureVisible(find.text('التالي')); await tester.tap(find.text('التالي')); await tester.pumpAndSettle();
    expect(find.text('أضف صورًا حقيقية للعقار قبل المتابعة.'), findsOneWidget);
    expect(find.text('3/4'), findsOneWidget);
    expect(find.text('4/4'), findsNothing);
    await tester.scrollUntilVisible(find.text('يجب أن تكون الصور حقيقية للعقار المعلن عنه.'), 350, scrollable: find.byType(Scrollable).first);
    await tester.pumpAndSettle();
    expect(find.text('يجب أن تكون الصور حقيقية للعقار المعلن عنه.'), findsOneWidget);
    expect(find.text('حسّن الوصف'), findsNothing);
    expect(find.text('وصف العقار (اختياري)'), findsOneWidget);
    await _capture(tester, boundary, 'wave4-specifications-content');
    expect(tester.takeException(), isNull);
  });

  testWidgets('fourth step shows inline monetary commission and preview never saves', (tester) async {
    const navigation = MethodChannel('real_estate/listing_preview_navigation');
    final navigationVisibility = <bool>[];
    tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(navigation, (call) async {
      expect(call.method, 'setHidden');
      navigationVisibility.add((call.arguments as Map)['hidden'] as bool);
      return null;
    });
    addTearDown(() => tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(navigation, null));
    final repository = _Properties(), key = GlobalKey();
    await _pump(tester, const ListingEditorScreen(), snapshot: _snapshot(step: 3), properties: repository, boundary: key);
    expect(find.text('4/4'), findsOneWidget); expect(find.text('من يتحمل السعي؟'), findsNothing);
    await tester.ensureVisible(find.byKey(const ValueKey('listing-sai-total'))); await tester.pumpAndSettle();
    expect(find.textContaining('200,000 ريال'), findsOneWidget);expect(find.textContaining('حصة المنصة 10%'),findsOneWidget);
    expect(find.textContaining('صافي السعي'), findsNothing);
    expect(find.textContaining('مستحق المنصة'), findsNothing);
    expect(find.text('طريقة عرض السعر للباحث'), findsNothing);
    expect(find.text('أشهر المقدم'), findsNothing);
    expect(find.text('مدة التأجير بالأشهر'), findsNothing);
    expect(find.byType(CheckboxListTile), findsNothing);
    expect(find.text('السابق').hitTestable(), findsOneWidget);
    await _capture(tester, key, 'inline-sai');
    await tester.tap(find.byTooltip('خيارات المسودة')); await tester.pumpAndSettle();
    await tester.tap(find.text('معاينة')); await tester.pumpAndSettle();
    expect(find.text('معاينة قبل الإرسال'), findsOneWidget); expect(repository.writes, isEmpty);
    expect(find.byKey(const ValueKey('listing-copy-text')).hitTestable(), findsOneWidget);
    expect(navigationVisibility, [true]);
    await tester.binding.handlePopRoute();
    await tester.pumpAndSettle();
    expect(navigationVisibility, [true, false]);
    expect(repository.writes, isEmpty);
    expect(tester.takeException(), isNull);
  });

  testWidgets('empty description advances and review requires an explicit oath', (tester) async {
    const navigation = MethodChannel('real_estate/listing_preview_navigation');
    tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(navigation, (_) async => null);
    addTearDown(() => tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(navigation, null));
    final repository = _Properties();
    final payload = _snapshot()..['editor_version'] = 9
      ..['type_confirmed'] = true..['purpose_confirmed'] = true;
    (payload['fields'] as Map)['description'] = '';
    final draft = ListingAccountDraft(
      key: newListingDraftKey(),
      revision: 1,
      payload: payload,
      images: const {'photo-test': 'https://fixture.invalid/photo-test.jpg'},
    );
    final drafts = Wave6Drafts()..drafts[draft.key] = draft;
    final router = GoRouter(routes: [
      GoRoute(path: '/', builder: (_, __) => ListingEditorScreen(accountDraft: draft)),
      GoRoute(path: '/my-listings', builder: (_, __) => const Scaffold(body: Text('saved listing'))),
    ]);
    addTearDown(router.dispose);
    await _pump(tester, const SizedBox(), properties: repository, router: router, drafts: drafts);
    await tester.tap(find.text('التالي'));
    await tester.pumpAndSettle();
    expect(find.text('4/4'), findsOneWidget);
    expect(repository.writes, isEmpty);

    await tester.tap(find.text('نشر الإعلان'));
    await tester.pumpAndSettle();
    expect(find.text('القسم قبل الإرسال'), findsOneWidget);
    expect(find.textContaining('سواء من خلال الإعلان أو دون استخدامه'), findsOneWidget);
    expect(repository.writes, isEmpty);
    final dialog = find.byType(AlertDialog);
    await tester.tap(find.descendant(of: dialog, matching: find.text('رجوع')));
    await tester.pumpAndSettle();
    expect(repository.writes, isEmpty);

    await tester.tap(find.byTooltip('خيارات المسودة'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('معاينة'));
    await tester.pumpAndSettle();
    final sendFromPreview = find.byKey(const ValueKey('listing-preview-submit'));
    await tester.ensureVisible(sendFromPreview);
    await tester.tap(sendFromPreview);
    await tester.pumpAndSettle();
    expect(find.text('القسم قبل الإرسال'), findsOneWidget);
    expect(repository.writes, isEmpty);
    await tester.tap(find.text('أقسم بذلك'));
    await tester.pumpAndSettle();
    expect(repository.writes, ['draft', 'sai', 'submit']);
    expect(repository.lastInput!['description'], isEmpty);
    await tester.pump(const Duration(milliseconds: 600));
    await tester.pumpAndSettle();
    expect(find.text('saved listing'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  for (final assistant in [false, true]) {
    testWidgets('a rolled-back SAI server preserves the ${assistant ? 'assisted' : 'manual'} draft for a safe retry', (tester) async {
      const navigation = MethodChannel('real_estate/listing_preview_navigation');
      tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(navigation, (_) async => null);
      addTearDown(() => tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(navigation, null));
      final repository = _Properties();
      final payload = _snapshot(step: 3)
        ..['editor_version'] = 11
        ..['type_confirmed'] = true
        ..['purpose_confirmed'] = true
        ..['completion_only'] = assistant
        ..['sai_amount_type'] = assistant ? 'fixed' : 'percentage';
      (payload['fields'] as Map)['fixed_sai_amount'] = '0';
      (payload['fields'] as Map)['broker_sai_rate_percent'] = '4';
      final draft = ListingAccountDraft(key: newListingDraftKey(), revision: 1,
        payload: payload, images: const {'photo-test': 'https://fixture.invalid/photo-test.jpg'});
      final drafts = Wave6Drafts()..drafts[draft.key] = draft;
      int? checkpointCountAtPromotion;
      repository.onCanonicalDraftWrite = () => checkpointCountAtPromotion = drafts.saves.length;
      final router = GoRouter(routes: [
        GoRoute(path: '/', builder: (_, __) => ListingEditorScreen(accountDraft: draft,
          startWithAssistant: assistant, resumeSavedProgress: true)),
        GoRoute(path: '/my-listings', builder: (_, __) => const Scaffold(body: Text('saved listing'))),
      ]);
      addTearDown(router.dispose);
      await _pump(tester, const SizedBox(), properties: repository, router: router, drafts: drafts);

      Future<void> submit() async {
        if (assistant) {
          await tester.tap(find.text('معاينة الإعلان'));
          await tester.pumpAndSettle();
          final send = find.byKey(const ValueKey('listing-preview-submit'));
          await tester.ensureVisible(send);
          await tester.tap(send);
        } else {
          await tester.tap(find.text('نشر الإعلان'));
        }
        await tester.pumpAndSettle();
        await tester.tap(find.text('أقسم بذلك'));
        await tester.pumpAndSettle();
      }

      repository.modernPolicy = false;
      await submit();
      expect(repository.writes, isEmpty);
      expect(find.textContaining('خدمة السعي على الخادم تحتاج إلى تحديث'), findsWidgets);

      repository.modernPolicy = true;
      final retry = find.text('إعادة تحميل سياسة السعي');
      await tester.ensureVisible(retry);
      await tester.tap(retry);
      await tester.pumpAndSettle();
      await submit();
      expect(repository.writes, ['draft', 'sai', 'submit']);
      expect(drafts.saves, hasLength(checkpointCountAtPromotion!));
      expect(repository.deferred, !assistant);
      expect(repository.fixedAmount, assistant ? 0 : null);
      expect(repository.rate, assistant ? null : 4);
      await tester.pump(const Duration(milliseconds: 600));
      await tester.pumpAndSettle();
      expect(find.text('saved listing'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  for (final currency in ['YER_NEW', 'USD']) {
  testWidgets('explicit draft save carries the $currency basis and advertiser commission without submission', (tester) async {
    final repository = _Properties();
    final router = GoRouter(routes: [GoRoute(path: '/', builder: (_, __) => const ListingEditorScreen()),
      GoRoute(path: '/my-listings', builder: (_, __) => const Scaffold(body: Text('saved listing')))]);
    addTearDown(router.dispose);
    await _pump(tester, const SizedBox(), snapshot: {..._snapshot(step: 3), 'currency': currency, 'sai_choice_basis': 'sale|$currency|10000000.00'}, properties: repository, router: router);
    await tester.tap(find.byTooltip('خيارات المسودة')); await tester.pumpAndSettle();
    await tester.tap(find.text('حفظ مسودة')); await tester.pumpAndSettle();
    expect(repository.writes, ['draft', 'sai']); expect(repository.lastInput!['listing_input_version'], 9);
    expect(repository.lastInput!.containsKey('rental_conditions'), isFalse);
    expect(repository.lastInput!['currency'], currency);
    expect(repository.lastInput!['sai_policy_version'], 2);
    expect(repository.choiceBasis, 'sale|$currency|10000000.00');
    expect(repository.deferred, isTrue);
    expect(repository.payer, 'buyer'); expect(repository.rate, 2);
    expect(find.text('saved listing'), findsOneWidget); expect(tester.takeException(), isNull);
  });
  }

  testWidgets('fixed fee hides the percentage and saves only the selected amount contract', (tester) async {
    final repository = _Properties();
    final recovery = _snapshot(step: 3);
    (recovery['fields'] as Map<String, String>)['broker_sai_rate_percent'] = '';
    final router = GoRouter(routes: [
      GoRoute(path: '/', builder: (_, __) => const ListingEditorScreen()),
      GoRoute(path: '/my-listings', builder: (_, __) => const Scaffold(body: Text('saved listing'))),
    ]);
    addTearDown(router.dispose);
    await _pump(tester, const SizedBox(), snapshot: recovery, properties: repository, router: router);
    await tester.ensureVisible(find.byKey(const ValueKey('listing-sai-percentage')));
    await tester.tap(find.byKey(const ValueKey('listing-sai-percentage'))); await tester.pumpAndSettle();
    await tester.ensureVisible(find.byKey(const ValueKey('listing-sai-rate')));
    expect(tester.widget<DropdownButtonFormField<double>>(saiMenu(false)).initialValue, isNull);
    expect(find.text('اختر السعي'), findsOneWidget);
    await chooseSai(tester,false,'2%');
    await tester.ensureVisible(find.byKey(const ValueKey('listing-sai-fixed')));
    await tester.tap(find.byKey(const ValueKey('listing-sai-fixed'))); await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('listing-sai-rate')), findsNothing);
    await tester.ensureVisible(find.byKey(const ValueKey('listing-sai-amount')));
    await chooseSai(tester,true,'300,000 ريال'); await tester.pump();
    expect(find.text('حصة المنصة 10% وهي 30,000 ريال من سعي المعلن الذي هو 300,000 ريال'),findsOneWidget);
    expect(find.textContaining('المبالغ تقديرية'), findsNothing);
    expect(find.textContaining('صافي السعي'), findsNothing);
    await tester.tap(find.byTooltip('خيارات المسودة')); await tester.pumpAndSettle();
    await tester.tap(find.text('حفظ مسودة')); await tester.pumpAndSettle();
    expect(repository.writes, ['draft', 'sai']);
    expect(repository.amountType, 'fixed'); expect(repository.fixedAmount, 300000);
    expect(repository.rate, isNull); expect(repository.deferred, isTrue);
    expect(find.text('saved listing'), findsOneWidget); expect(tester.takeException(), isNull);
  });

  testWidgets('a rental draft does not require a unit position or submit stale hidden facts', (tester) async {
    final repository = _Properties();
    final recovery = _snapshot(step: 3, type: 'apartment')..['purpose'] = 'rent'..['elevator'] = 'yes';
    (recovery['fields'] as Map<String, String>).addAll({'unit_number': '', 'area': '160', 'monthly_rent': '100000'});
    final router = GoRouter(routes: [
      GoRoute(path: '/', builder: (_, __) => const ListingEditorScreen()),
      GoRoute(path: '/my-listings', builder: (_, __) => const Scaffold(body: Text('saved listing'))),
    ]);
    addTearDown(router.dispose);
    await _pump(tester, const SizedBox(), snapshot: recovery, properties: repository, router: router);
    await tester.tap(find.byTooltip('خيارات المسودة')); await tester.pumpAndSettle();
    await tester.tap(find.text('حفظ مسودة')); await tester.pumpAndSettle();
    expect(repository.lastInput!['listing_input_version'], 9);
    expect(repository.lastInput!['area_value'], isNull);
    expect(repository.lastInput!['has_elevator'], isNull);
    expect(repository.lastInput!.containsKey('unit_number'), isFalse);
    expect(find.text('saved listing'), findsOneWidget); expect(tester.takeException(), isNull);
  });

  for (final edited in [false, true]) {
    testWidgets('recovered draft preserves the server commission until edited (edited=$edited)', (tester) async {
      final repository = _Properties();
      final recovery = _snapshot(step: 3)..['server_property_id'] = 77..['sai_touched'] = false;
      (recovery['fields'] as Map)['broker_sai_rate_percent'] = '0';
      final router = GoRouter(routes: [GoRoute(path: '/', builder: (_, __) => const ListingEditorScreen()),
        GoRoute(path: '/my-listings', builder: (_, __) => const Scaffold(body: Text('saved listing')))]);
      addTearDown(router.dispose);
      await _pump(tester, const SizedBox(), snapshot: recovery, properties: repository, router: router);

      expect(find.text('اختر السعي'),findsOneWidget);
      if (edited) {
        final percentage = find.byKey(const ValueKey('listing-sai-percentage'));
        await tester.ensureVisible(percentage); await tester.tap(percentage); await tester.pumpAndSettle();
        await chooseSai(tester,false,'3%');
        expect(find.text('حصة المنصة 10% وهي 30,000 ريال من سعي المعلن الذي هو 300,000 ريال'), findsOneWidget);
      }
      await tester.tap(find.byTooltip('خيارات المسودة')); await tester.pumpAndSettle();
      await tester.tap(find.text('حفظ مسودة')); await tester.pumpAndSettle();
      expect(repository.writes, edited ? ['draft', 'sai'] : ['draft']);
      final saved = (await repository.saiForEditor(77)).management!;
      expect(saved.requestedBrokerRatePercent, edited ? 3 : 2);
      expect(saved.platformSharePercent, edited ? 10 : 20);
      expect(find.text('saved listing'), findsOneWidget); expect(tester.takeException(), isNull);
    });
  }

  for (final (fixed, serverTerms) in [(false, false), (true, false), (false, true), (true, true)]) {
    testWidgets('an over-limit sale commission must be corrected before preview, save and submit (fixed=$fixed, existing=$serverTerms)', (tester) async {
      final mode = fixed ? 'fixed' : 'percentage';
      final repository = _Properties(configuredTerms: serverTerms ? PropertySaiManagement(
        configured: true, advertiserType: 'broker', purpose: 'sale', amountType: mode,
        saiRatePercent: 55, fixedAmount: fixed ? 500000 : null, fixedCurrency: fixed ? 'SAR' : null,
        brokerMaxRatePercent: 80, platformSharePercent: 20, professionalPlatformSharePercent: 10,
      ) : null);
      final recovery = _snapshot(step: 3)
        ..['currency'] = 'SAR'
        ..['sai_amount_type'] = mode
        ..['sai_touched'] = !serverTerms
        ..['server_property_id'] = 77;
      final fields = recovery['fields'] as Map;
      fields['price'] = '1000000';
      fields[fixed ? 'fixed_sai_amount' : 'broker_sai_rate_percent'] = fixed ? '500000' : '55';
      final router = GoRouter(routes: [
        GoRoute(path: '/', builder: (_, __) => const ListingEditorScreen()),
        GoRoute(path: '/my-listings', builder: (_, __) => const Scaffold(body: Text('saved listing'))),
      ]);
      addTearDown(router.dispose);
      await _pump(tester, const SizedBox(), snapshot: recovery, properties: repository, router: router);

      final chip = find.byKey(ValueKey(fixed ? 'listing-sai-fixed' : 'listing-sai-percentage'));
      await tester.ensureVisible(chip); await tester.tap(chip); await tester.pumpAndSettle();
      expect(find.text('اختر السعي'), findsOneWidget);
      expect(saiMenuValues(tester, fixed).last, fixed ? 50000 : 5);
      expect(find.byKey(const ValueKey('listing-sai-total')), findsNothing);
      for (final action in ['معاينة', 'نشر الإعلان']) {
        if (action != 'نشر الإعلان') {
          await tester.tap(find.byTooltip('خيارات المسودة'));
          await tester.pumpAndSettle();
        }
        await tester.tap(find.text(action));
        await tester.pumpAndSettle();
        expect(find.text('معاينة قبل الإرسال'), findsNothing);
        expect(find.byKey(const ValueKey('listing-copy-text')), findsNothing);
        expect(find.text('القسم قبل الإرسال'), findsNothing);
        expect(repository.writes, isEmpty);
      }
      await chooseSai(tester, fixed, fixed ? '50,000 ريال سعودي' : '5%');
      expect(find.text('حصة المنصة 10% وهي 5,000 ريال سعودي من سعي المعلن الذي هو 50,000 ريال سعودي'), findsOneWidget);
      await tester.tap(find.byTooltip('خيارات المسودة'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('حفظ مسودة'));
      await tester.pumpAndSettle();
      expect(repository.writes, ['draft', 'sai']);
      expect(fixed ? repository.fixedAmount : repository.rate, fixed ? 50000 : 5);
      expect(find.text('saved listing'), findsOneWidget);
    });
  }

  testWidgets('smart search opens its map and shows current listing prices from the public results', (tester) async {
    final repository = _Properties(), key = GlobalKey();
    final transport = Dio()..interceptors.add(InterceptorsWrapper(onRequest: (request, handler) {
      expect(request.path, '/ai/search');
      handler.resolve(Response<Map<String, dynamic>>(
        requestOptions: request,
        statusCode: 200,
        data: {'data': {
          'revision': request.data['revision'],
          'filters': {'type': 'apartment', 'purpose': 'rent', 'search': 'تعز', 'min_bedrooms': 3, 'max_price': 150000},
        }},
      ));
    }));
    addTearDown(() => transport.close(force: true));
    await _pump(tester, const AssistedSearchScreen(), properties: repository, boundary: key,
      ai: AiRepository(transport, AuthRepository(transport)));
    await tester.enterText(find.byKey(const ValueKey('smart-search-description')), 'شقة إيجار في تعز، 3 غرف، أقل من 150 ألف');
    await tester.tap(find.byKey(const ValueKey('smart-search-send'))); await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('smart-search-map')), findsOneWidget);
    expect(repository.lastQuery!['governorate_code'], 'TAIZ');
    expect(repository.lastQuery!['governorate'], 'تعز');
    expect(repository.lastQuery!.containsKey('search'), isFalse);
    await _capture(tester, key, 'smart-filters');
    await tester.scrollUntilVisible(find.text('شقة من نتائج الخادم'), 250, scrollable: find.byType(Scrollable).first);
    await tester.pumpAndSettle();
    expect(repository.lastQuery!['max_monthly_rent'], 150000);
    final resultCard = tester.widget<ListingPropertyCard>(find.byType(ListingPropertyCard));
    expect(double.parse(resultCard.price), 100000);
    expect(resultCard.property.purpose, 'rent');
    expect(resultCard.priceSuffix, 'شهريًا');
    expect(find.textContaining('١٠٠٬٠٠٠ ريال', findRichText: true), findsOneWidget);
    expect(find.text('شقة من نتائج الخادم'), findsOneWidget); expect(tester.takeException(), isNull);
  });

  testWidgets('notification opens due listings directly and its read card remains in history', (tester) async {
    final messages = _Messages();
    final router = GoRouter(routes: [GoRoute(path: '/', builder: (_, __) => const NotificationsScreen()),
      GoRoute(path: '/broker/availability', builder: (_, state) => Scaffold(body: Text('due:${state.uri.queryParameters['due']}')))]);
    addTearDown(router.dispose);
    await _pump(tester, const SizedBox(), messages: messages, router: router);
    await tester.tap(find.text('حدّث إعلاناتك')); await tester.pumpAndSettle();
    expect(messages.read, isTrue); expect(find.text('due:1'), findsOneWidget);
    router.pop(); await tester.pumpAndSettle(); expect(find.text('حدّث إعلاناتك'), findsOneWidget);
    expect(find.byKey(const ValueKey('notification-unread-dot')), findsNothing);
    await tester.tap(find.byKey(const ValueKey('notification-filter-unread'))); await tester.pumpAndSettle();
    expect(find.text('حدّث إعلاناتك'), findsNothing);
    expect(notificationDestination(AppNotificationItem.fromJson({'id': 1, 'title': 'توفر', 'type': 'broker_availability_due'})), '/broker/availability?due=1');
    expect(tester.takeException(), isNull);
  });

  for (final scale in [1.0, 2.4]) {
    testWidgets('notifications and final editor stay readable with Arabic scale $scale', (tester) async {
      final key = GlobalKey();
      await _pump(tester, const NotificationsScreen(), scale: scale, boundary: key);
      await _capture(tester, key, 'notifications-$scale'); expect(tester.takeException(), isNull);
      await _pump(tester, const ListingEditorScreen(), snapshot: _snapshot(step: 3), scale: scale);
      expect(find.text('نشر الإعلان').hitTestable(), findsOneWidget); expect(tester.takeException(), isNull);
    });
  }
}
