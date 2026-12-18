import 'dart:io';
import 'dart:ui' as ui;
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/offline/offline_connection.dart';
import 'package:real_estate_mobile/core/theme/app_theme.dart';
import 'package:real_estate_mobile/features/discovery/data/marketplace_repository.dart';
import 'package:real_estate_mobile/features/discovery/presentation/marketplace_categories_screen.dart';
import 'support/wave3_fakes.dart';
import 'package:real_estate_mobile/core/widgets/app_components.dart';
import 'package:real_estate_mobile/core/widgets/ebroker_widgets.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/account/presentation/account_screen.dart';
import 'package:real_estate_mobile/features/account/presentation/profile_screen.dart';
import 'package:real_estate_mobile/features/app_shell/presentation/app_shell_screen.dart';
import 'package:real_estate_mobile/features/broker/data/broker_repository.dart';
import 'package:real_estate_mobile/features/broker/domain/broker_models.dart';
import 'package:real_estate_mobile/features/broker/presentation/broker_achievement_carousel.dart';
import 'package:real_estate_mobile/features/broker/presentation/broker_workspaces.dart';
import 'package:real_estate_mobile/features/broker/presentation/broker_activity.dart';
import 'package:real_estate_mobile/features/broker/presentation/broker_directory.dart';
import 'package:real_estate_mobile/features/broker/presentation/broker_public_profile.dart';
import 'package:real_estate_mobile/features/properties/data/property_repository.dart';
import 'package:real_estate_mobile/features/properties/domain/property_details.dart';
import 'package:real_estate_mobile/features/account/data/private_collection.dart';
import 'package:real_estate_mobile/features/support/data/support_repository.dart';
import 'package:real_estate_mobile/features/support/domain/support_models.dart';

// Synthetic fixtures are confined to tests; production reads authorized backend data.
final exampleBroker = BrokerProfile.fromJson({'id': 1, 'name': 'دلال عرض تجريبي', 'account_type': 'broker', 'verified': true,
  'governorate': 'أمانة العاصمة', 'bio': 'وساطة عقارية في حدة والسنينة، بيانات تجريبية لاختبار الواجهة.',
  'rating_average': 4.6, 'rating_count': 7, 'completed_deals': 12, 'active_listings': 8,
  'work_areas': ['حدة', 'السنينة'], 'specializations': ['بيع', 'إيجار'], 'joined_at': '2026-07-01'});

AuthUser brokerTestUser([int id = 1, Map<String, Object?> changes = const {}]) => AuthUser.fromJson({'id': id, 'name': 'حساب عرض تجريبي', 'email': 'preview@example.test',
  'phone': '+967700000000', 'account_status': 'active', 'phone_verified_at': '2026-10-12T00:00:00Z', 'profile_completed_at': '2026-10-12T00:00:00Z',
  if (id == 1) 'verification_profile': {'type': 'broker', 'status': 'approved', 'reviewed_at': '2026-10-12T00:00:00Z'},
  ...changes});
class BrokerTestAuth extends AuthController {
  BrokerTestAuth([this.id = 1]);
  final int id;
  Map<String, Object?>? savedPrivateProfile;
  @override
  Future<AuthUser?> build() async => brokerTestUser(id);
  @override
  Future<void> refresh() async {}
  @override
  Future<void> updateProfile({String? name, String? phone, String? email}) async {
    final changes = <String, Object?>{
      if (name != null) 'name': name,
      if (phone != null) 'phone': phone,
      if (email != null) 'email': email,
    };
    savedPrivateProfile = changes;
    state = AsyncData(brokerTestUser(id, changes));
  }
}

Map<String, dynamic> brokerTestWorkspace() => {
  'broker_profile': {'id': 1, 'name': exampleBroker.name, 'account_type': 'broker', 'verified': true, 'rating_average': 4.6, 'rating_count': 7,
    'completed_deals': 12, 'active_listings': 8, 'governorate': 'أمانة العاصمة'},
  'listings': {'published': 8, 'draft': 1}, 'customer_activity': {'unread_conversations': 3, 'new_customers_this_week': 4, 'active_viewings': 2, 'completed_deals': 12},
  'needs_attention': {'availability_count': 2, 'correction_listings': [{'id': 3}], 'pending_deal_count': 1},
  'financial_summary': {'listing_creation_blocked': false},
};

class BrokerTestRepository implements BrokerRepository {
  BrokerTestRepository({this.viewerId = 1, this.rentDue = false});
  final int viewerId;
  final bool rentDue;
  Map<String, dynamic>? savedPublicProfile;
  @override
  Future<void> updateProfile({String? bio, String? governorate, bool? isOffice, String? officeName}) async {
    savedPublicProfile = {
      if (bio != null) 'bio': bio,
      if (governorate != null) 'governorate': governorate,
      if (isOffice != null) 'is_office': isOffice,
      if (officeName != null) 'office_name': officeName,
    };
  }
  final availabilityChanges = <(List<int>, String)>[];
  final reportedDeals = <(int, double?)>[];
  final decisions = <(int, bool)>[];
  final seenDeals = <(int, int)>[];
  int? dealViewRevision;
  String dealStatus = 'pending_customer';
  bool priceConfirmationRequired = false;
  String transactionType = 'sale';
  bool renterOwesPlatform = false;
  @override
  Future<Map<String, dynamic>> workspace() async => brokerTestWorkspace();
  @override
  Future<BrokerProfile> profile(int id) async => exampleBroker;
  @override
  Future<BrokerPage<BrokerProfile>> directory({String? governorate, int page = 1, int perPage = 15, bool regionOnly = false, String? search, String? accountType, double? minRating}) async => BrokerPage(items: [exampleBroker], page: 1, lastPage: 1);
  @override
  Future<List<BrokerAvailability>> availability() async => [
    BrokerAvailability(id: 11, title: 'شقة حدة', purpose: 'sale', status: 'available', needsConfirmation: true),
    BrokerAvailability(id: 12, title: 'منزل السنينة', purpose: 'rent', status: 'available', needsConfirmation: rentDue),
  ];
  @override
  Future<PrivateCollectionPage<BrokerAvailability>> availabilityPage({int page = 1, bool onlyDue = false}) async {
    final updated = availabilityChanges.expand((change) => change.$1).toSet();
    final items = (await availability()).where((item) =>
        !updated.contains(item.id) &&
        (!onlyDue || item.needsConfirmation || item.status == 'confirmation_paused')).toList();
    return PrivateCollectionPage(items: items, currentPage: 1, lastPage: 1, total: items.length);
  }
  @override
  Future<void> updateAvailability(List<int> ids, String state) async { availabilityChanges.add((List.of(ids), state)); }
  @override
  Future<BrokerPage<BrokerCustomer>> customers({String? stage, int? propertyId, int page = 1, String? filter, bool includeOtherThreads = false}) async => const BrokerPage(items: [
    BrokerCustomer(threadId: 19, customerName: 'عميل تجريبي', propertyId: 11, propertyTitle: 'شقة حدة', stage: 'new'),
  ], page: 1, lastPage: 1);
  @override
  Future<BrokerDeal> reportDeal(int threadId, {double? amount}) async {
    reportedDeals.add((threadId, amount));
    return deal(4);
  }
  @override
  Future<BrokerDeal> previewDeal(int threadId, {double? amount}) async =>
      BrokerDeal(
        id: 0, threadId: threadId, propertyId: 11, advertiserId: 1,
        propertyTitle: 'شقة حدة', customerName: 'عميل تجريبي',
        advertiserName: exampleBroker.name, status: 'preview', amount: amount ?? 100000000,
        currency: 'YER', canConfirm: false, canRate: false, listingPrice: 100000000,
        listingCurrency: 'YER', saiAmount: 0, platformShareAmount: 50000,
        debtorRole: 'buyer', transactionType: transactionType,
      );
  @override
  Future<BrokerDeal> deal(int id) async => BrokerDeal(id: id, threadId: 19, propertyId: 11, advertiserId: 1, propertyTitle: 'شقة حدة',
    customerName: 'عميل تجريبي', advertiserName: exampleBroker.name, status: dealStatus, amount: 100000000, currency: 'YER',
    canConfirm: viewerId == 2 && dealStatus == 'pending_customer', canRate: viewerId == 2 && dealStatus == 'confirmed',
    advertiserViewRevision: viewerId == 1 ? dealViewRevision : null,
    priceConfirmationRequired: priceConfirmationRequired, transactionType: transactionType,
    listingPrice: renterOwesPlatform ? 80000 : null,
    listingCurrency: renterOwesPlatform ? 'YER' : null,
    platformShareAmount: renterOwesPlatform ? 14000 : null,
    debtorRole: renterOwesPlatform ? 'renter' : null,
    platformDueStatus: renterOwesPlatform ? 'pending_payment' : null,
    receivableId: renterOwesPlatform && viewerId == 2 ? 42 : null);
  @override
  Future<void> markDealSeen(int id, int revision) async {
    seenDeals.add((id, revision));
  }
  @override
  Future<BrokerDeal> decide(int id, bool confirmed) async { decisions.add((id, confirmed)); dealStatus = confirmed ? 'confirmed' : 'disputed'; return deal(id); }
  @override
  Future<BrokerPage<BrokerDeal>> activity({int? threadId, int page = 1}) async => BrokerPage(items: [await deal(4)], page: 1, lastPage: 1);
  @override
  Future<Map<String, dynamic>> finance() async => {'balances': [{'currency': 'YER', 'open': 50000, 'paid': 10000}], 'receivables': [
    {'id': 8, 'reference': 'DUE-PREVIEW', 'property_title': 'شقة حدة', 'basis_amount': 100000000, 'sai_amount': 2000000,
      'amount_total': 50000, 'amount_paid': 0, 'remaining_amount': 50000, 'currency': 'YER', 'status': 'open', 'due_at': '2026-10-13T10:00:00Z'},
  ]};
  @override
  dynamic noSuchMethod(Invocation invocation) => throw UnimplementedError('${invocation.memberName}');
}
class BrokerTestProperties implements PropertyRepository {
  @override
  Future<PropertyDetails> details(int propertyId) async => PropertyDetails.fromJson({
    'id': propertyId,
    'title': 'شقة حدة',
    'purpose': 'sale',
    'type': 'apartment',
    'price': 100000000,
    'currency': 'YER',
    'latitude': 15.37,
    'longitude': 44.19,
    'status': 'published',
    'is_owner': true,
  });
  @override
  Future<(List<PropertySummary>, bool)> advertiserListings(int id, {int page = 1, String? purpose}) async => ([PropertySummary.fromJson({
    'id': 11, 'title': 'شقة حدة', 'purpose': 'sale', 'type': 'apartment', 'price': 100000000, 'currency': 'YER', 'latitude': 15.37, 'longitude': 44.19,
  })], false);
  @override
  dynamic noSuchMethod(Invocation invocation) => throw UnimplementedError();
}

class _BrokerSupportInbox extends Fake implements SupportRepository {
  @override
  Future<SupportCasePage> mine({int page = 1, int perPage = 30}) async =>
      const SupportCasePage(
        items: [
          SupportCaseSummary(
            id: 62,
            reference: 'SUP-PREVIEW',
            kind: 'support_ticket',
            channel: 'chat',
            subject: 'محادثة سابقة مع الدعم',
            status: 'in_progress',
            priority: 'normal',
            escalationLevel: 0,
            unreadCount: 2,
          ),
        ],
        currentPage: 1,
        lastPage: 1,
        total: 1,
        unreadCount: 2,
      );
}

Future<void> _pump(WidgetTester tester, Widget screen, BrokerTestRepository repo, {int userId = 1, double scale = 1, Size size = const Size(412, 915), GlobalKey? boundary, List<Override> overrides = const []}) async {
  tester.view.devicePixelRatio = 1;
  tester.view.physicalSize = size;
  addTearDown(tester.view.resetPhysicalSize); addTearDown(tester.view.resetDevicePixelRatio);
  await tester.pumpWidget(ProviderScope(overrides: [authControllerProvider.overrideWith(() => BrokerTestAuth(userId)), brokerRepositoryProvider.overrideWithValue(repo),
    propertyRepositoryProvider.overrideWithValue(BrokerTestProperties()),
    marketplaceRepositoryProvider.overrideWithValue(Wave3MarketplaceFake()), homeLocationAttemptedProvider.overrideWith((_) => true),
    ...overrides], child: MaterialApp(theme: AppTheme.light, builder: (context, child) =>
      MediaQuery(data: MediaQuery.of(context).copyWith(textScaler: TextScaler.linear(scale)), child: RepaintBoundary(key: boundary, child: child!)), home: screen)));
  await tester.pumpAndSettle();
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUpAll(() async {
    final arabic = FontLoader('NotoSansArabic')..addFont(rootBundle.load('assets/fonts/NotoSansArabic-Regular.ttf'))..addFont(rootBundle.load('assets/fonts/NotoSansArabic-Bold.ttf'));
    await arabic.load();
    final manrope = FontLoader('PrimaryFont');
    for (final weight in ['Regular', 'Medium', 'SemiBold', 'Bold', 'ExtraBold']) { manrope.addFont(rootBundle.load('assets/ebroker/fonts/Manrope-$weight.ttf')); }
    await manrope.load();
    final root = Platform.environment['FLUTTER_ROOT']!;
    final directory = '$root/bin/cache/artifacts/material_fonts';
    final icons = await File('$directory/MaterialIcons-Regular.otf').readAsBytes();
    await (FontLoader('MaterialIcons')..addFont(Future.value(icons.buffer.asByteData()))).load();
    final latin = await File('$directory/Roboto-Regular.ttf').readAsBytes();
    for (final name in ['Arial', 'sans-serif']) {
      final font = FontLoader(name)..addFont(Future.value(latin.buffer.asByteData()));
      if (name == 'sans-serif') font.addFont(rootBundle.load('assets/fonts/NotoSansArabic-Regular.ttf'));
      await font.load();
    }
  });
  testWidgets('a broker edits one governorate and an optional office from the public profile', (tester) async {
    final repo = BrokerTestRepository();
    await _pump(tester, const BrokerPublicProfileScreen(id: 1), repo);
    await tester.tap(find.text('المحافظة واسم المكتب'));
    await tester.pumpAndSettle();
    expect(find.text('المحافظة'), findsOneWidget);
    expect(find.byKey(const ValueKey('public-profile-bio')), findsNothing);
    expect(find.textContaining('مناطق العمل'), findsNothing);
    expect(find.textContaining('التخصصات'), findsNothing);
    await tester.tap(find.text('أعمل باسم مكتب عقاري'));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('public-office-name')), findsOneWidget);
    await tester.tap(find.text('حفظ'));
    await tester.pumpAndSettle();
    expect(find.text('أدخل اسم المكتب'), findsOneWidget);
    await tester.enterText(find.byKey(const ValueKey('public-office-name')), 'مكتب الأمانة');
    await tester.tap(find.text('حفظ'));
    await tester.pumpAndSettle();
    expect(repo.savedPublicProfile, {'governorate': 'صنعاء', 'is_office': true, 'office_name': 'مكتب الأمانة'});
  });

  testWidgets('profile summaries show only professional role chips and keep marketplace stats', (tester) async {
    final roleIcon = find.byWidgetPredicate(
      (widget) => widget is EbrokerImage && widget.name == 'following',
    );
    final verificationIcon = find.byWidgetPredicate(
      (widget) => widget is EbrokerImage && widget.name == 'agent_badge',
    );
    for (final (type, label) in const [
      ('individual', null),
      ('owner', null),
      ('broker', 'دلال'),
      ('office', 'مكتب عقاري'),
    ]) {
      await tester.pumpWidget(MaterialApp(
        theme: AppTheme.light,
        home: Scaffold(
          body: SingleChildScrollView(
            child: BrokerPublicProfileSummary(
              profile: BrokerProfile(
                id: 1,
                name: 'اسم الحساب للاختبار',
                type: type,
                verified: true,
                rating: 4.3,
                ratingCount: 2,
                completedDeals: 7,
                activeListings: 3,
                soldListings: 2,
                rentedListings: 1,
              ),
            ),
          ),
        ),
      ));
      await tester.pumpAndSettle();

      expect(roleIcon, label == null ? findsNothing : findsOneWidget);
      if (label != null) expect(find.text(label), findsOneWidget);
      expect(verificationIcon, findsNothing);
      expect(find.text('7 صفقات مؤكدة · 3 عقارات نشطة'), findsOneWidget);
      expect(find.text('إعلانات أُغلقت: 2 مباع · 1 مؤجر'), findsOneWidget);
    }
  });

  testWidgets('public biography edits are capped at 150 and saved separately', (tester) async {
    final repo = BrokerTestRepository();
    await _pump(tester, const BrokerPublicProfileScreen(id: 1), repo);
    await tester.tap(find.text('تعديل النبذة'));
    await tester.pumpAndSettle();
    final field = find.byKey(const ValueKey('public-profile-bio'));
    expect(tester.widget<TextField>(find.descendant(of: field, matching: find.byType(TextField))).maxLength, 150);
    expect(find.text('أعمل باسم مكتب عقاري'), findsNothing);
    await tester.enterText(field, 'نبذة عامة محدثة');
    await tester.tap(find.text('حفظ'));
    await tester.pumpAndSettle();
    expect(repo.savedPublicProfile, {'bio': 'نبذة عامة محدثة'});
  });

  testWidgets('ordinary account can edit an optional bio before its first public listing', (tester) async {
    final repo = BrokerTestRepository(viewerId: 2);
    await _pump(tester, const ProfileScreen(), repo, userId: 2);
    expect(find.text('تغيير الصورة العامة'), findsNothing);
    expect(find.text('المحافظة واسم المكتب'), findsNothing);
    await tester.tap(find.text('تعديل النبذة'));
    await tester.pumpAndSettle();
    final field = find.byKey(const ValueKey('public-profile-bio'));
    final editor = tester.widget<TextField>(find.descendant(of: field, matching: find.byType(TextField)));
    expect(editor.maxLength, 150);
    expect(editor.controller!.text, isEmpty);
    await tester.enterText(field, 'نبذتي الاختيارية');
    await tester.tap(find.descendant(of: find.byType(AlertDialog), matching: find.text('حفظ')));
    await tester.pumpAndSettle();
    expect(repo.savedPublicProfile, {'bio': 'نبذتي الاختيارية'});
  });

  testWidgets('private profile shows an editable saved name and no active listings section', (tester) async {
    await _pump(tester, const ProfileScreen(), BrokerTestRepository());
    expect(find.text(exampleBroker.name), findsOneWidget);
    expect(find.text('العقارات النشطة'), findsNothing);
    final name = find.byKey(const ValueKey('profile-field-fullName'));
    final edit = find.byKey(const ValueKey('profile-edit-fullName'));
    final editableName = find.descendant(of: name, matching: find.byType(TextField));
    final scrollable = find.byType(Scrollable).first;
    final save = find.ancestor(of: find.text('حفظ'), matching: find.byType(MaterialButton));
    await tester.scrollUntilVisible(edit, 120, scrollable: scrollable);
    await tester.pumpAndSettle();
    expect(tester.widget<TextField>(editableName).readOnly, isTrue);
    await tester.tap(edit);
    await tester.pumpAndSettle();
    expect(tester.widget<TextField>(editableName).readOnly, isFalse);
    await tester.enterText(name, 'محمد أحمد علي صالح');
    await tester.pumpAndSettle();
    expect(tester.widget<TextField>(editableName).controller?.text, 'محمد أحمد علي صالح');
    await tester.scrollUntilVisible(save, 120, scrollable: scrollable);
    await tester.pumpAndSettle();
    expect(save.hitTestable(), findsOneWidget);
    expect(tester.widget<MaterialButton>(save).onPressed, isNotNull);
    final ref = ProviderScope.containerOf(tester.element(find.byType(ProfileScreen)));
    final auth = ref.read(authControllerProvider.notifier) as BrokerTestAuth;
    await tester.tap(save);
    await tester.pumpAndSettle();
    expect(auth.savedPrivateProfile, {'name': 'محمد أحمد علي صالح'});
  });

  testWidgets('verified broker keeps support under Account and opens ordinary messages directly', (tester) async {
    await _pump(tester, const AppShellScreen(), BrokerTestRepository(), overrides: [
      supportRepositoryProvider.overrideWithValue(_BrokerSupportInbox()),
      offlineConnectionProvider.overrideWith((_) => OfflineConnectionController()..online()),
    ]);
    final nav = tester.widget<AppNavigationBar>(find.byType(AppNavigationBar));
    expect(nav.destinations.map((d) => d.label), ['الرئيسية', 'إعلاناتي', 'الرسائل', 'حسابي']);
    expect(nav.onCreate, isNotNull);
    Future<void> openTab(String label) async {
      final tab = find.descendant(of: find.byType(AppNavigationBar), matching: find.byTooltip(label));
      await tester.tap(tab);
      await tester.pumpAndSettle();
    }
    expect(find.text('مهام تحتاج إجراء'), findsNothing);
    expect(find.byKey(const ValueKey('home-search')), findsOneWidget);
    await openTab('إعلاناتي');
    expect(find.byType(BrokerDashboardScreen), findsOneWidget);
    expect(find.byKey(const ValueKey('broker-achievement-carousel')), findsOneWidget);
    expect(find.text('أدوات عملك'), findsOneWidget);
    expect(find.text('أكمل مسودة'), findsNothing);
    expect(find.text('مشاركة إعلان منشور'), findsNothing);
    expect(find.byKey(const ValueKey('broker-tool-badge-الصفقات')), findsNothing);
    expect(find.byKey(const ValueKey('broker-tool-badge-المستحقات')), findsNothing);
    await openTab('حسابي');
    final account = find.byType(AccountScreen);
    expect(account, findsOneWidget);
    expect(find.descendant(of: account, matching: find.text('تصفّح العقارات')), findsOneWidget);
    expect(find.descendant(of: account, matching: find.text('لوحة العمل')), findsNothing);
    expect(find.descendant(of: account, matching: find.text('إدارة العملاء')), findsNothing);
    final supportEntry = find.text('المساعدة والدعم');
    await tester.scrollUntilVisible(supportEntry, 140,
        scrollable: find.descendant(of: account, matching: find.byType(Scrollable)).first);
    await Scrollable.ensureVisible(tester.element(supportEntry), alignment: 0.6);
    await tester.pumpAndSettle();
    expect(supportEntry.hitTestable(), findsOneWidget);
    expect(find.text('رسائل دعم غير مقروءة (2)'), findsOneWidget);
    await openTab('الرسائل');
    expect(find.byType(TabBar), findsNothing);
    expect(find.text('كل الحالات'), findsOneWidget);
    expect(find.text('عميل تجريبي'), findsOneWidget);
    expect(find.text('إدارة العملاء'), findsNothing);
    expect(find.text('محادثات الدعم'), findsNothing);
    expect(find.text('محادثة سابقة مع الدعم'), findsNothing);

    final filter = find.byKey(const ValueKey('broker-message-filter-appointment_set'));
    await tester.tap(filter);
    await tester.pumpAndSettle();
    expect(tester.widget<ChoiceChip>(filter).selected, isTrue);
    await openTab('حسابي');
    await openTab('الرسائل');
    expect(tester.widget<ChoiceChip>(filter).selected, isTrue);
    expect(tester.takeException(), isNull);
  });
  testWidgets('regular account opens categories from the old messages slot', (tester) async {
    await _pump(tester, const AppShellScreen(), BrokerTestRepository(viewerId: 2), userId: 2);
    final nav = tester.widget<AppNavigationBar>(find.byType(AppNavigationBar));
    expect(nav.destinations.map((destination) => destination.label), ['الرئيسية', 'الأقسام', 'الرسائل', 'حسابي']);
    nav.onSelected(1);
    await tester.pumpAndSettle();
    expect(find.byType(MarketplaceCategoriesScreen), findsOneWidget);
    expect(find.text('للإيجار'), findsOneWidget);
    expect(find.text('للبيع'), findsOneWidget);
    expect(find.text('عقارات للإيجار'), findsOneWidget);
    nav.onSelected(2);
    await tester.pumpAndSettle();
    expect(find.byType(TabBar), findsNothing);
    expect(find.text('محادثات الدعم'), findsNothing);
  });
  testWidgets('availability starts empty and confirms only chosen listing IDs', (tester) async {
    final repo = BrokerTestRepository();
    await _pump(tester, const BrokerAvailabilityScreen(initiallyDue: true), repo);
    expect(find.text('التحديثات'), findsOneWidget);
    expect(find.textContaining('أكد إعلانات البيع'), findsNothing);
    expect(find.text('منزل السنينة'), findsNothing);
    final confirm = find.byKey(const ValueKey('broker-availability-confirm'));
    final row = find.byKey(const ValueKey('broker-availability-available-11'));
    expect(tester.widget<AppButton>(confirm).onPressed, isNull);
    expect(tester.widget<AppButton>(row).style, AppButtonStyle.outlined);
    expect(repo.availabilityChanges, isEmpty);

    await tester.tap(row);
    await tester.pumpAndSettle();
    expect(find.text('تحديث (1)'), findsOneWidget);
    expect(find.text('هل ما زال العقار متوفرًا؟'), findsOneWidget);
    expect(find.text('كل إعلاناتي'), findsNothing);
    expect(tester.widget<AppButton>(row).style, AppButtonStyle.tonal);
    await tester.tap(confirm);
    await tester.pumpAndSettle();
    expect(repo.availabilityChanges, hasLength(1));
    expect(repo.availabilityChanges.single.$1, [11]);
    expect(repo.availabilityChanges.single.$2, 'available');
    expect(row, findsNothing);
  });

  testWidgets('updates close only the chosen sale or rental outside the platform', (tester) async {
    final repo = BrokerTestRepository(rentDue: true);
    await _pump(tester, const BrokerAvailabilityScreen(), repo);
    for (final (id, expected) in [(11, 'sold'), (12, 'rented')]) {
      final action = find.byKey(ValueKey('broker-availability-close-$id'));
      await tester.ensureVisible(action);
      await tester.tap(action);
      await tester.pumpAndSettle();
      expect(find.byType(AlertDialog), findsOneWidget);
      expect(find.text('كيف تمت الصفقة؟'), findsOneWidget);
      expect(find.text('مع عميل من التطبيق'), findsOneWidget);
      final before = repo.availabilityChanges.length;
      await tester.tap(find.text('خارج التطبيق'));
      await tester.pumpAndSettle();
      expect(repo.availabilityChanges.length, before + 1);
      expect(repo.availabilityChanges.last.$1, [id]);
      expect(repo.availabilityChanges.last.$2, expected);
      expect(find.text('التحديثات'), findsOneWidget);
    }
    expect(repo.reportedDeals, isEmpty);
  });

  testWidgets('updates can record the advertised price for an app customer', (tester) async {
    final repo = BrokerTestRepository()..dealStatus = 'confirmed';
    await _pump(tester, const BrokerAvailabilityScreen(), repo);
    await tester.tap(find.byKey(const ValueKey('broker-availability-close-11')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('مع عميل من التطبيق'));
    await tester.pumpAndSettle();
    expect(find.text('اختر عميل الصفقة'), findsOneWidget);
    await tester.tap(find.text('الصفقة مع هذا العميل'));
    await tester.pumpAndSettle();
    expect(find.text('مبلغ الصفقة'), findsOneWidget);
    expect(repo.reportedDeals, isEmpty);
    expect(tester.widget<AppButton>(find.widgetWithText(AppButton, 'تسجيل الصفقة')).onPressed, isNull);
    await tester.tap(find.text('بنفس السعر المعروض'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('تسجيل الصفقة'));
    await tester.pumpAndSettle();
    expect(repo.reportedDeals, [(19, null)]);
    expect(repo.availabilityChanges, isEmpty);
    expect(find.text('التحديثات'), findsOneWidget);
  });

  for (final (amount, action, status) in [
    (90000000.0, 'تسجيل الصفقة', 'confirmed'),
    (110000000.0, 'تسجيل الصفقة', 'confirmed'),
  ]) {
    testWidgets('updates send manual amount with action $action', (tester) async {
      final repo = BrokerTestRepository()..dealStatus = status;
      await _pump(tester, const BrokerAvailabilityScreen(), repo);
      await tester.tap(find.byKey(const ValueKey('broker-availability-close-11')));
      await tester.pumpAndSettle();
      await tester.tap(find.text('مع عميل من التطبيق'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('الصفقة مع هذا العميل'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('إدخال المبلغ'));
      await tester.pumpAndSettle();
      await tester.enterText(find.byType(TextFormField), amount.toStringAsFixed(0));
      await tester.pump(const Duration(milliseconds: 300));
      await tester.pumpAndSettle();
      final submit = find.widgetWithText(AppButton, action);
      await tester.ensureVisible(submit);
      await tester.tap(submit);
      await tester.pumpAndSettle();
      expect(repo.reportedDeals, [(19, amount)]);
      expect(find.text('التحديثات'), findsOneWidget);
    });
  }

  testWidgets('a customer approves the lower monthly amount explicitly', (tester) async {
    final repo = BrokerTestRepository(viewerId: 2)
      ..priceConfirmationRequired = true
      ..transactionType = 'rent';
    await _pump(tester, const BrokerDealScreen(id: 4), repo, userId: 2);

    expect(find.textContaining('هل توافق على الإيجار الشهري'), findsOneWidget);
    expect(find.text('نعم، تمت الصفقة'), findsNothing);
    await tester.tap(find.text('أوافق على المبلغ'));
    await tester.pumpAndSettle();
    expect(find.text('تأكيد المبلغ'), findsOneWidget);
    expect(repo.decisions, isEmpty);
    await tester.tap(find.text('أؤكد المبلغ'));
    await tester.pumpAndSettle();
    expect(repo.decisions, [(4, true)]);
  });

  testWidgets('customer affirmation is explicit and rating stays locked until confirmed', (tester) async {
    final repo = BrokerTestRepository(viewerId: 2);
    await _pump(tester, const BrokerDealScreen(id: 4), repo, userId: 2);
    expect(find.text('تقييم المعلن'), findsNothing);
    await tester.tap(find.text('نعم، تمت الصفقة')); await tester.pumpAndSettle();
    expect(repo.decisions, isEmpty);
    await tester.tap(find.text('نعم، تمت')); await tester.pumpAndSettle();
    expect(repo.decisions, [(4, true)]);
    expect(repo.seenDeals, isEmpty);
    expect(find.text('تقييم المعلن'), findsOneWidget);
  });
  testWidgets('opening a deal records the displayed advertiser revision once', (tester) async {
    final repo = BrokerTestRepository()..dealViewRevision = 7;
    await _pump(tester, const BrokerDealScreen(id: 4), repo);
    expect(find.text('شقة حدة'), findsOneWidget);
    expect(repo.seenDeals, [(4, 7)]);
    await tester.pump(const Duration(milliseconds: 250));
    expect(repo.seenDeals, [(4, 7)]);
  });

  for (final actor in [1, 2]) {
    testWidgets('deal shows renter dues and limits the payment button to their account ($actor)', (tester) async {
      final repo = BrokerTestRepository(viewerId: actor)
        ..dealStatus = 'confirmed'
        ..transactionType = 'rent'
        ..renterOwesPlatform = true;
      await _pump(tester, const BrokerDealScreen(id: 4), repo, userId: actor);
      expect(find.text('سعر الإعلان'), findsOneWidget);
      expect(find.text('الإيجار الشهري المسجل'), findsOneWidget);
      expect(find.text('على المستأجر'), findsOneWidget);
      expect(find.text('الانتقال للسداد'), actor == 2 ? findsOneWidget : findsNothing);
    });
  }
  testWidgets('public profile leaves a small gap above the active listing filters', (tester) async {
    await _pump(tester, const BrokerPublicProfileScreen(id: 1), BrokerTestRepository());
    final heading = find.text('العقارات النشطة');
    await tester.scrollUntilVisible(heading, 120, scrollable: find.byType(Scrollable).first);
    await tester.pumpAndSettle();
    final all = find.widgetWithText(AppFilterChip, 'الكل');
    expect(tester.getTopLeft(all).dy - tester.getBottomLeft(heading).dy, closeTo(8, .1));
  });

  testWidgets('achievement dots follow RTL pages on automatic advance, swipe and wrap', (tester) async {
    await _pump(tester, const BrokerDashboardScreen(), BrokerTestRepository());
    final rail = find.byKey(const ValueKey('broker-achievement-carousel'));
    final pageView = find.descendant(of: rail, matching: find.byType(PageView));
    final pages = tester.widget<PageView>(pageView);
    final first = find.byKey(const ValueKey('achievement-dot-0'));
    final second = find.byKey(const ValueKey('achievement-dot-1'));
    final scheme = Theme.of(tester.element(rail)).colorScheme;
    Color? color(Finder dot) =>
        (tester.widget<Container>(dot).decoration as BoxDecoration).color;

    expect(find.text('دلال · صنعاء'), findsOneWidget);
    expect(find.byIcon(Icons.pause_circle_outline), findsNothing);
    expect(find.byIcon(Icons.play_circle_outline), findsNothing);
    expect(tester.getCenter(first).dx, greaterThan(tester.getCenter(second).dx));
    expect((tester.getCenter(first).dx + tester.getCenter(find.byKey(const ValueKey('achievement-dot-3'))).dx) / 2,
        closeTo(tester.getCenter(rail).dx, .1));
    expect(color(first), scheme.onSurface);
    expect(color(second), scheme.outlineVariant);
    expect(pages.controller!.page, 0);
    await tester.pump(const Duration(seconds: 3));
    expect(pages.controller!.page, 0);
    await tester.pump(const Duration(seconds: 1));
    await tester.pumpAndSettle();
    expect(pages.controller!.page, 1);
    expect(color(second), scheme.onSurface);
    expect(color(first), scheme.outlineVariant);
    await tester.drag(pageView, const Offset(270, 0));
    await tester.pumpAndSettle();
    expect(pages.controller!.page, 2);
    expect(color(find.byKey(const ValueKey('achievement-dot-2'))), scheme.onSurface);
    await tester.pump(const Duration(seconds: 4)); await tester.pumpAndSettle();
    expect(pages.controller!.page, 3);
    await tester.pump(const Duration(seconds: 4)); await tester.pumpAndSettle();
    expect(pages.controller!.page, 0);
    expect(color(first), scheme.onSurface);
    expect(color(second), scheme.outlineVariant);
  });

  testWidgets('reduced motion keeps achievement indicators and permits manual navigation', (tester) async {
    await tester.pumpWidget(MaterialApp(home: Builder(builder: (context) =>
        MediaQuery(data: MediaQuery.of(context).copyWith(disableAnimations: true),
          child: const BrokerScaffold(body: BrokerAchievementCarousel(achievements: [
            BrokerAchievement(BrokerAchievementKind.firstDeal, 1),
            BrokerAchievement(BrokerAchievementKind.replies, 3),
          ])),
        ))));
    await tester.pumpAndSettle();
    await tester.pump(const Duration(seconds: 5));
    expect(find.bySemanticsLabel('الإنجاز 1 من 2'), findsOneWidget);
    await tester.drag(find.byType(PageView), const Offset(580, 0));
    await tester.pumpAndSettle();
    expect(find.bySemanticsLabel('الإنجاز 2 من 2'), findsOneWidget);
  });
  final screens = <String, Widget>{'dashboard': const BrokerDashboardScreen(), 'customers': const BrokerCustomersScreen(),
    'availability': const BrokerAvailabilityScreen(), 'deals': const BrokerScaffold(appBar: AppAppBar(title: 'نشاطي'), body: BrokerDealsList()), 'finance': const BrokerFinanceScreen(),
    'public-profile': const BrokerPublicProfileScreen(id: 1), 'directory': const BrokerDirectoryScreen(), 'account': const AccountScreen()};
  for (final entry in screens.entries) {
    testWidgets('${entry.key} remains usable at 320 width with large Arabic', (tester) async {
      await _pump(tester, entry.value, BrokerTestRepository(), scale: 2.4, size: const Size(320, 640));
      expect(tester.takeException(), isNull);
      final scrollables = find.byType(Scrollable);
      if (scrollables.evaluate().isNotEmpty) { await tester.drag(scrollables.first, const Offset(0, -380)); await tester.pumpAndSettle(); expect(tester.takeException(), isNull); }
    });
  }
  testWidgets('exports rendered broker screens with synthetic fixtures', (tester) async {
    final old = debugDisableShadows; debugDisableShadows = false;
    try {
      for (final entry in screens.entries) {
        final key = GlobalKey();
        await _pump(tester, entry.value, BrokerTestRepository(), boundary: key);
        await tester.runAsync(() async {
          final render = key.currentContext!.findRenderObject() as RenderRepaintBoundary;
          final picture = await render.toImage(pixelRatio: 2);
          final data = await picture.toByteData(format: ui.ImageByteFormat.png);
          final file = File('build/broker-preview/${entry.key}.png'); await file.parent.create(recursive: true); await file.writeAsBytes(data!.buffer.asUint8List()); picture.dispose();
        });
        expect(tester.takeException(), isNull);
        await tester.pumpWidget(const SizedBox.shrink());
      }
    } finally { debugDisableShadows = old; }
  });
}
