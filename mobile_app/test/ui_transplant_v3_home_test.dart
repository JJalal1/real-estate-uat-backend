import 'dart:async';
import 'dart:io';
import 'dart:ui' as ui;

import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:real_estate_mobile/core/theme/app_theme.dart';
import 'package:real_estate_mobile/core/widgets/app_components.dart';
import 'package:real_estate_mobile/core/widgets/ebroker_widgets.dart';
import 'package:real_estate_mobile/core/widgets/property_card_gallery.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/account/presentation/auth_gate.dart';
import 'package:real_estate_mobile/features/broker/data/broker_repository.dart';
import 'package:real_estate_mobile/features/broker/domain/broker_models.dart';
import 'package:real_estate_mobile/features/discovery/presentation/marketplace_home_screen.dart';
import 'package:real_estate_mobile/features/discovery/presentation/marketplace_search_screen.dart';
import 'package:real_estate_mobile/features/discovery/data/marketplace_repository.dart';
import 'package:real_estate_mobile/features/properties/data/recent_properties_store.dart';
import 'package:real_estate_mobile/features/properties/domain/property_details.dart';
import 'support/wave3_fakes.dart';
import 'package:real_estate_mobile/features/properties/domain/property_marker.dart';

final _exampleProperty = PropertyMarker.fromJson({
  'id': 37,
  'title': 'منزل للعائلة في حدة',
  'price': 100000000,
  'display_price': 102000000,
  'currency': 'YER',
  'latitude': 15.3694,
  'longitude': 44.1910,
  'distance_km': 2,
  'purpose': 'sale',
  'address': 'صنعاء، حدة',
  'price_display_note': 'السعر المعروض يشمل السعي',
});

class _TestAuthController extends AuthController {
  _TestAuthController(this.user);

  final AuthUser? user;

  @override
  Future<AuthUser?> build() async => user;
}

Future<GoRouter> _pumpHome(
  WidgetTester tester, {
  Future<List<PropertyMarker>> Function()? load,
  Map<String, List<PropertySummary>> sections = const {},
  List<PropertySummary> recent = const [],
  List<PropertySummary> regional = const [],
  List<BrokerProfile> brokers = const [],
  String governorate = 'صنعاء',
  ValueChanged<HomeFeedQuery>? onFeedQuery,
  AuthUser? user,
  double scale = 1,
  GlobalKey? boundaryKey,
}) async {
  final router = GoRouter(
    routes: [
      GoRoute(
        path: '/',
        builder: (_, __) => const MarketplaceHomeScreen(),
      ),
      GoRoute(path: '/marketplace-search', builder: (_, __) => const MarketplaceSearchScreen()),
      GoRoute(path: '/brokers', builder: (_, __) => Consumer(
        builder: (_, ref, __) => Scaffold(
          body: Text(ref.watch(brokerGovernorateProvider) ?? ''),
        ),
      )),
      GoRoute(
        path: '/marketplace-search-map',
        builder: (_, __) => const Scaffold(body: Text('map destination')),
      ),
      GoRoute(
        path: '/properties/:id',
        builder: (_, state) => Scaffold(
          body: Text('property ${state.pathParameters['id']}'),
        ),
      ),
      GoRoute(path: '/recent', builder: (_, __) => const Scaffold(body: Text('recent destination'))),
      GoRoute(
        path: '/favorites',
        builder: (_, state) => Stage6AuthGate(
          child: Scaffold(
            body: Text('favorites compare=${state.uri.queryParameters['compare']}'),
          ),
        ),
      ),
      GoRoute(
        path: '/notifications',
        builder: (_, __) => const Stage6AuthGate(
          child: Scaffold(body: Text('notifications destination')),
        ),
      ),
      GoRoute(
        path: '/add-property',
        builder: (_, __) => const Stage6AuthGate(
          requireListingEligible: true,
          child: Scaffold(body: Text('listing destination')),
        ),
      ),
      GoRoute(
        path: '/auth',
        builder: (_, __) => const Scaffold(body: Text('auth destination')),
      ),
    ],
  );
  addTearDown(router.dispose);
  await tester.pumpWidget(
    ProviderScope(
      overrides: [
        authControllerProvider.overrideWith(() => _TestAuthController(user)),
        homeLocationAttemptedProvider.overrideWith((_) => true),
        homeLocationProvider.overrideWith((_) => HomeLocation(governorate: governorate, manual: true)),
        recentPropertiesProvider.overrideWith((_) async => recent),
        marketplaceRegionalPreviewProvider.overrideWith((_, __) async => regional),
        marketplaceRepositoryProvider.overrideWithValue(Wave3MarketplaceFake(onFeed: (query) async {
          onFeedQuery?.call(query);
          final rows = await (load?.call() ?? Future.value([_exampleProperty]));
          return MarketplaceFeed(label: governorate, governorate: governorate, brokers: brokers, sections: {'latest': rows.map((row) => PropertySummary.fromJson({
            'id': row.id, 'title': row.title, 'price': row.basePrice ?? row.price, 'display_price': row.price,
            'currency': row.currency, 'purpose': row.purpose ?? 'sale', 'type': row.type ?? 'house',
            'address': row.address, 'latitude': row.latitude, 'longitude': row.longitude,
            'price_display_note': row.priceDisplayNote, 'monthly_rent': row.monthlyRent,
          })).toList(), ...sections});
        })),
      ],
      child: MaterialApp.router(
        theme: AppTheme.light,
        routerConfig: router,
        builder: (context, child) => RepaintBoundary(
          key: boundaryKey,
          child: MediaQuery(
            data: MediaQuery.of(context).copyWith(
              textScaler: TextScaler.linear(scale),
            ),
            child: Directionality(
              textDirection: TextDirection.rtl,
              child: child!,
            ),
          ),
        ),
      ),
    ),
  );
  await tester.pump();
  return router;
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUpAll(() async {
    final fonts = FontLoader('NotoSansArabic')
      ..addFont(rootBundle.load('assets/fonts/NotoSansArabic-Regular.ttf'))
      ..addFont(rootBundle.load('assets/fonts/NotoSansArabic-Bold.ttf'));
    await fonts.load();
    final manrope = FontLoader('PrimaryFont');
    for (final weight in ['Regular', 'Medium', 'SemiBold', 'Bold', 'ExtraBold']) {
      manrope.addFont(rootBundle.load('assets/ebroker/fonts/Manrope-$weight.ttf'));
    }
    await manrope.load();
    // Widget tests omit the SDK icon and platform fallback fonts by default.
    // Load the pinned SDK fonts so previews render the same glyphs as Android.
    final flutterRoot = Platform.environment['FLUTTER_ROOT']!;
    final fontDirectory = '$flutterRoot/bin/cache/artifacts/material_fonts';
    final icons = await File('$fontDirectory/MaterialIcons-Regular.otf').readAsBytes();
    await (FontLoader('MaterialIcons')
          ..addFont(Future.value(icons.buffer.asByteData())))
        .load();
    final latin = await File('$fontDirectory/Roboto-Regular.ttf').readAsBytes();
    for (final family in ['Arial', 'sans-serif']) {
      final loader = FontLoader(family)..addFont(Future.value(latin.buffer.asByteData()));
      if (family == 'sans-serif') loader.addFont(rootBundle.load('assets/fonts/NotoSansArabic-Regular.ttf'));
      await loader.load();
    }
  });

  testWidgets('public home uses display price and opens the real property ID',
      (tester) async {
    final router = await _pumpHome(tester);
    await tester.pumpAndSettle();
    await tester.scrollUntilVisible(find.byKey(const ValueKey('home-property-37')), 250, scrollable: find.descendant(of: find.byKey(const PageStorageKey('marketplace-home')), matching: find.byType(Scrollable)).first);
    await tester.pumpAndSettle();
    // The October20 owner request hides Sai on discovery cards; price and real-ID navigation remain below.
    expect(find.textContaining('السعي'), findsNothing);
    expect(
      find.byWidgetPredicate((widget) => widget is Text &&
          widget.textSpan?.toPlainText().contains('١٠٢٬٠٠٠٬٠٠٠ ريال') == true),
      findsOneWidget,
    );
    expect(find.text('إضافة عقار'), findsNothing);
    final property = find.byKey(const ValueKey('home-property-37'));
    await tester.ensureVisible(property);
    await tester.pumpAndSettle();
    await tester.tap(property);
    await tester.pumpAndSettle();
    expect(router.state.uri.path, '/properties/37');
    expect(find.text('property 37'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  for (final broker in [false, true]) {
    testWidgets('Home shows latest directly below selected types and restores brokers on clear (broker=$broker)', (tester) async {
      final queries = <HomeFeedQuery>[];
      await _pumpHome(tester, user: AuthUser.fromJson({
        'id': 9, 'name': 'مستخدم اختبار', 'account_status': 'active', 'broker_enrolled': broker,
      }), onFeedQuery: queries.add, brokers: const [
        BrokerProfile(id: 71, name: 'وسيط صنعاء', type: 'broker', verified: true,
          rating: 4.8, ratingCount: 6, completedDeals: 7, activeListings: 8),
      ]);
      await tester.pumpAndSettle();
      final directory = find.byKey(const ValueKey('home-broker-directory'));
      final brokerTitle = find.text('أفضل الدلالين في صنعاء');
      final latest = find.widgetWithText(EbrokerTitleHeader, 'أحدث العقارات');
      final apartments = find.widgetWithText(EbrokerCategoryCard, 'شقق');
      final houses = find.widgetWithText(EbrokerCategoryCard, 'منازل');
      expect(directory, findsOneWidget);
      expect(brokerTitle, findsOneWidget);
      await tester.tap(apartments);
      await tester.pumpAndSettle();
      expect(queries.last.filters.selectedTypes, ['apartment']);
      expect(directory, findsNothing);
      expect(brokerTitle, findsNothing);
      expect(tester.getRect(latest).top - tester.getRect(apartments).bottom, inInclusiveRange(0, 12));
      await tester.tap(houses);
      await tester.pumpAndSettle();
      expect(queries.last.filters.selectedTypes, unorderedEquals(['apartment', 'house']));
      await tester.tap(apartments);
      await tester.pumpAndSettle();
      expect(directory, findsNothing);
      await tester.tap(houses);
      await tester.pumpAndSettle();
      expect(directory, findsOneWidget);
      expect(brokerTitle, findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  test('Home discards out-of-area brokers from an older feed response', () {
    final feed = MarketplaceFeed.fromJson({
      'context': {'label': 'ذمار', 'governorate': 'ذمار'},
      'brokers': [
        {'id': 71, 'governorate': 'صنعاء'},
        {'id': 72, 'governorate': 'ذمار'},
        {'id': 73},
      ],
    });
    expect(feed.brokers.map((item) => item.id), [72]);
  });

  testWidgets('Home opens the broker directory for the chosen governorate', (tester) async {
    final router = await _pumpHome(tester, governorate: 'ذمار', brokers: const [
      BrokerProfile(id: 72, name: 'وسيط ذمار', type: 'broker', verified: true,
        rating: 4.8, ratingCount: 6, completedDeals: 7, activeListings: 8),
    ]);
    await tester.pumpAndSettle();
    final header = find.widgetWithText(EbrokerTitleHeader, 'أفضل الدلالين في ذمار');
    final seeAll = find.descendant(of: header, matching: find.text('رؤية الكل'));
    await tester.ensureVisible(seeAll);
    await tester.tap(seeAll);
    await tester.pumpAndSettle();
    expect(router.state.uri.path, '/brokers');
    expect(find.text('ذمار'), findsOneWidget);
  });

  testWidgets('home uses compact property rails and a taller broker photo', (tester) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(412, 915);
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    PropertySummary listing(int id, String title) => PropertySummary.fromJson({
      'id': id, 'title': title, 'purpose': 'sale', 'type': 'house', 'status': 'published',
      'price': 1000000, 'currency': 'YER', 'latitude': 15.3, 'longitude': 44.2,
      'address': 'صنعاء، حدة، الشارع الفرعي', 'area_m2': 135, 'bedrooms': 3, 'bathrooms': 2,
      'published_at': '2024-06-01T13:00:00Z',
    });
    final router = await _pumpHome(tester, sections: {
      'latest': [listing(51, 'آخر إعلان أول'), listing(52, 'آخر إعلان ثانٍ')],
      'rent': [listing(54, 'إعلان قسم الإيجار السابق')],
    }, regional: [listing(53, 'إعلان في المنطقة')], recent: [listing(55, 'إعلان من السجل المحلي')], brokers: const [
      BrokerProfile(id: 71, name: 'وسيط صنعاء', type: 'broker', verified: true,
        rating: 4.8, ratingCount: 6, completedDeals: 7, activeListings: 8),
    ]);
    await tester.pumpAndSettle();

    final brokerCard = find.byKey(const ValueKey('home-broker-71'));
    expect(tester.getSize(brokerCard).width, greaterThan(412 / 2));
    final photo = find.descendant(of: brokerCard, matching: find.byType(AspectRatio));
    expect(tester.getSize(photo).height, greaterThan(110));
    final brokerName = tester.widget<Text>(find.text('وسيط صنعاء'));
    final dealLabel = tester.widget<Text>(find.text('صفقات مؤكدة'));
    final dealCount = tester.widget<Text>(find.descendant(of: brokerCard, matching: find.text('٧')));
    expect(brokerName.style!.fontSize, lessThan(12));
    expect(dealLabel.style!.fontSize, lessThan(9));
    expect(dealCount.style!.fontSize, greaterThan(dealLabel.style!.fontSize!));

    final homeScroll = find.descendant(of: find.byKey(const PageStorageKey('marketplace-home')),
      matching: find.byType(Scrollable)).first;
    final latest = find.byKey(const PageStorageKey('home-properties-latest'));
    await tester.scrollUntilVisible(latest, 140, scrollable: homeScroll);
    expect(tester.widget<SingleChildScrollView>(latest).scrollDirection, Axis.horizontal);
    final latestScroll = find.descendant(of: latest, matching: find.byType(Scrollable));
    expect(tester.state<ScrollableState>(latestScroll).position.maxScrollExtent, greaterThan(0));
    final latestHeader = find.ancestor(of: find.text('أحدث العقارات'), matching: find.byType(EbrokerTitleHeader));
    expect(tester.widget<EbrokerTitleHeader>(latestHeader).compact, isTrue);
    final first = find.byKey(const ValueKey('home-property-51'));
    final second = find.byKey(const ValueKey('home-property-52'));
    final railBounds = tester.getRect(latest);
    final expectedWidth = 412 * 2 / 3;
    expect(tester.getSize(first).width, closeTo(expectedWidth, .1));
    expect(tester.getRect(second).right, greaterThan(railBounds.left));
    expect(tester.getRect(second).left, lessThan(railBounds.left));
    final gallery = find.descendant(of: first, matching: find.byType(PropertyCardGallery));
    expect(tester.widget<PropertyCardGallery>(gallery).height, closeTo(117.78, .1));
    expect(tester.getSize(first).height, lessThan(250));
    final title = tester.widget<Text>(find.text('آخر إعلان أول'));
    expect(title.style!.fontSize, lessThan(17));
    expect(title.maxLines, 1);
    Finder inFirst(String text) => find.descendant(of: first, matching: find.text(text));
    expect(inFirst('صنعاء، حدة'), findsOneWidget);
    expect(inFirst('قبل ٦ أشهر'), findsOneWidget);
    expect(inFirst('صنعاء، حدة، الشارع الفرعي'), findsNothing);
    expect(tester.getCenter(inFirst('٣ غرف')).dy,
      closeTo(tester.getCenter(inFirst('١٣٥ م²')).dy, 1));
    expect(find.descendant(of: first, matching: find.byType(AppPropertyPrice)), findsOneWidget);
    expect(find.byKey(const ValueKey('favorite-property-51')), findsOneWidget);
    expect(find.byKey(const ValueKey('compare-property-51')), findsOneWidget);

    final sale = find.text('بالقرب منك');
    await tester.scrollUntilVisible(sale, 140, scrollable: homeScroll);
    expect(sale, findsOneWidget);
    final nearbyCard = find.byKey(const ValueKey('home-property-53'));
    await tester.scrollUntilVisible(nearbyCard, 140, scrollable: homeScroll);
    expect(tester.getSize(nearbyCard).width, closeTo(expectedWidth, .1));
    expect(find.text('تملّك في منطقتك'), findsNothing);

    final recent = find.byKey(const PageStorageKey('home-properties-recent'));
    await tester.scrollUntilVisible(recent, 140, scrollable: homeScroll);
    final viewed = find.descendant(of: recent, matching: find.byKey(const ValueKey('home-property-55')));
    expect(viewed, findsOneWidget);
    expect(tester.getSize(viewed).width, closeTo(expectedWidth, .1));
    expect(find.descendant(of: viewed, matching: find.text('صنعاء، حدة')), findsOneWidget);
    expect(find.descendant(of: viewed, matching: find.text('قبل ٦ أشهر')), findsNothing);
    expect(find.byKey(const ValueKey('home-property-54')), findsNothing);
    final recentHeader = find.ancestor(of: find.text('شوهد مؤخرًا'), matching: find.byType(EbrokerTitleHeader));
    final seeAll = find.descendant(of: recentHeader, matching: find.text('رؤية الكل'));
    await tester.ensureVisible(seeAll);
    await tester.pumpAndSettle();
    await tester.tap(seeAll);
    await tester.pumpAndSettle();
    expect(router.state.uri.path, '/recent');
  });

  for (final entry in ['home-search', 'floating-map-search']) {
    testWidgets('$entry keeps anonymous map discovery accessible',
        (tester) async {
      final router = await _pumpHome(tester);
      await tester.pumpAndSettle();
      final target = find.byKey(ValueKey(entry));
      await tester.ensureVisible(target);
      await tester.tap(target);
      await tester.pumpAndSettle();
      if (entry == 'home-search') {
        // Wave3 explicitly moves the retained public editor to one pushed page.
        expect(router.state.uri.path, '/marketplace-search');
        expect(tester.widget<TextField>(target).readOnly, isFalse);
        expect(tester.widget<TextField>(target).textInputAction, TextInputAction.search);
        expect(find.text('map destination'), findsNothing);
      } else {
        expect(router.state.uri.path, '/marketplace-search-map');
        expect(find.text('map destination'), findsOneWidget);
      }
    });
  }

  for (final entry in ['home-favorites', 'home-compare']) {
    testWidgets('$entry retains the real account gate', (tester) async {
      final router = await _pumpHome(tester);
      await tester.pumpAndSettle();
      // Favorites/compare moved to the template profile menu; their original
      // protected routes must still enforce account access.
      router.push(entry == 'home-compare' ? '/favorites?compare=1' : '/favorites');
      await tester.pumpAndSettle();
      expect(router.state.uri.path, '/favorites');
      expect(find.text('سجّل الدخول أولاً'), findsOneWidget);
      if (entry == 'home-compare') {
        expect(router.state.uri.queryParameters['compare'], '1');
      }
      expect(find.textContaining('favorites compare='), findsNothing);
    });
  }

  testWidgets('empty home leaves discovery usable', (tester) async {
    final router = await _pumpHome(tester, load: () async => []);
    await tester.pumpAndSettle();
    await tester.scrollUntilVisible(find.text('لا توجد عقارات في هذه المنطقة الآن'), 250, scrollable: find.descendant(of: find.byKey(const PageStorageKey('marketplace-home')), matching: find.byType(Scrollable)).first);
    await tester.pumpAndSettle();
    expect(find.text('لا توجد عقارات في هذه المنطقة الآن'), findsOneWidget);
    final action = find.byKey(const ValueKey('floating-map-search'));
    await tester.pumpAndSettle();
    await tester.tap(action);
    await tester.pumpAndSettle();
    expect(router.state.uri.path, '/marketplace-search-map');
    expect(find.text('map destination'), findsOneWidget);
  });

  testWidgets('a failed feed can be retried without losing navigation',
      (tester) async {
    var calls = 0;
    await _pumpHome(tester, load: () async {
      if (calls++ == 0) throw StateError('offline');
      return [_exampleProperty];
    });
    await tester.pumpAndSettle();
    final retry = find.text('إعادة المحاولة');
    await tester.scrollUntilVisible(retry, 250, scrollable: find.descendant(of: find.byKey(const PageStorageKey('marketplace-home')), matching: find.byType(Scrollable)).first);
    await tester.pumpAndSettle();
    await tester.tap(retry);
    await tester.pumpAndSettle();
    expect(calls, 2);
    expect(find.byKey(const ValueKey('home-property-37')), findsOneWidget);
    await tester.scrollUntilVisible(find.byKey(const ValueKey('home-search')), -300, scrollable: find.descendant(of: find.byKey(const PageStorageKey('marketplace-home')), matching: find.byType(Scrollable)).first);
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('home-search')), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('refresh reloads the existing feed provider', (tester) async {
    var calls = 0;
    await _pumpHome(tester, load: () async {
      calls++;
      return [_exampleProperty];
    });
    await tester.pumpAndSettle();
    await tester.drag(find.byType(CustomScrollView), const Offset(0, 450));
    await tester.pumpAndSettle();
    expect(calls, 2);
    expect(tester.takeException(), isNull);
  });

  testWidgets('removed home shortcut stays absent and its route still enforces publishing eligibility',
      (tester) async {
    final user = AuthUser.fromJson({
      'id': 9,
      'name': 'مستخدم للاختبار',
      'email': 'example@example.invalid',
      'account_status': 'active',
      'phone_verified_at': '2026-10-11T00:00:00Z',
      'profile_completed_at': '2026-10-11T00:00:00Z',
    });
    final router = await _pumpHome(tester, user: user);
    await tester.pumpAndSettle();
    expect(find.text('إضافة عقار'), findsNothing);
    expect(find.text('إدارة عملي'), findsNothing);
    router.push('/add-property');
    await tester.pumpAndSettle();
    expect(find.text('listing destination'), findsOneWidget);
  });

  for (final size in [const Size(320, 640), const Size(412, 915), const Size(800, 1000)]) {
    for (final scale in [1.0, 2.4]) {
      testWidgets('home ${size.width} scale $scale remains RTL and scrollable',
          (tester) async {
        tester.view.devicePixelRatio = 1;
        tester.view.physicalSize = size;
        addTearDown(tester.view.resetPhysicalSize);
        addTearDown(tester.view.resetDevicePixelRatio);
        final pending = Completer<List<PropertyMarker>>();
        await _pumpHome(tester, load: () => pending.future, scale: scale);
        await tester.scrollUntilVisible(find.byKey(const ValueKey('home-feed-loading')), 250, scrollable: find.descendant(of: find.byKey(const PageStorageKey('marketplace-home')), matching: find.byType(Scrollable)).first);
        await tester.pump();
        expect(find.byType(AppSkeleton), findsWidgets);
        expect(Directionality.of(tester.element(find.byType(MarketplaceHomeScreen))),
            TextDirection.rtl);
        pending.complete([_exampleProperty]);
        await tester.pumpAndSettle();
        expect(tester.takeException(), isNull);
        final card = find.byKey(const ValueKey('home-property-37'));
        await tester.scrollUntilVisible(card, 250, scrollable: find.descendant(of: find.byKey(const PageStorageKey('marketplace-home')), matching: find.byType(Scrollable)).first);
        await tester.pumpAndSettle();
        expect(tester.takeException(), isNull);
        tester.state<ScrollableState>(find.descendant(of: find.byKey(const PageStorageKey('marketplace-home')), matching: find.byType(Scrollable)).first).position.jumpTo(0);
        await tester.pumpAndSettle();
        expect(find.byKey(const ValueKey('home-search')), findsOneWidget);
      });
    }
  }

  testWidgets('exports the rendered home with synthetic preview data',
      (tester) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(412, 915);
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    final key = GlobalKey();
    await _pumpHome(tester, boundaryKey: key);
    await tester.pumpAndSettle();
    Future<void> capture(String name) async {
      final boundary = key.currentContext!.findRenderObject()! as RenderRepaintBoundary;
      await tester.runAsync(() async {
        final image = await boundary.toImage(pixelRatio: 2);
        final bytes = await image.toByteData(format: ui.ImageByteFormat.png);
        final output = File('build/v3-preview/$name.png');
        await output.parent.create(recursive: true);
        await output.writeAsBytes(bytes!.buffer.asUint8List());
        image.dispose();
      });
    }

    await capture('home-top');
    await tester.scrollUntilVisible(find.byKey(const ValueKey('home-property-37')), 250, scrollable: find.descendant(of: find.byKey(const PageStorageKey('marketplace-home')), matching: find.byType(Scrollable)).first);
    await tester.pumpAndSettle();
    await capture('home-properties');
    expect(tester.takeException(), isNull);
  });
}
