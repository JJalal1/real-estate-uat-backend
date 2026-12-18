import 'dart:async';
import 'dart:io';
import 'dart:ui' as ui;

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:real_estate_mobile/core/widgets/app_components.dart';
import 'package:real_estate_mobile/features/account/data/account_request_scope.dart';
import 'package:real_estate_mobile/features/broker/domain/broker_achievement_details.dart';
import 'package:real_estate_mobile/features/broker/domain/broker_models.dart';
import 'package:real_estate_mobile/features/broker/presentation/broker_activity.dart';
import 'package:real_estate_mobile/features/broker/presentation/broker_achievement_carousel.dart';
import 'package:real_estate_mobile/features/broker/presentation/broker_achievement_details_screen.dart';
import 'package:real_estate_mobile/features/broker/presentation/broker_workspaces.dart';
import 'package:real_estate_mobile/features/discovery/presentation/home_promotional_carousel.dart';
import 'package:real_estate_mobile/features/properties/data/property_repository.dart';
import 'package:real_estate_mobile/features/properties/domain/my_listings_page.dart';
import 'package:real_estate_mobile/features/properties/domain/property_details.dart';
import 'package:real_estate_mobile/features/properties/presentation/completed_properties_screen.dart';

import 'broker_experience_ui_test.dart'
    show BrokerTestRepository, brokerTestWorkspace;
import 'support/owner_ux_fixtures.dart';

class _Broker extends BrokerTestRepository {
  int? firstId;
  bool legacyConfirmed = false;
  final openedDeals = <int>[];
  @override
  Future<BrokerDeal> deal(int id) {
    openedDeals.add(id);
    return super.deal(id);
  }

  Completer<BrokerInquiriesPage>? pending;
  bool failOnce = false;
  final periods = <(String?, int)>[];
  @override
  Future<Map<String, dynamic>> workspace() async => {
        ...brokerTestWorkspace(),
        'achievements': {
          'first_confirmed_deal': legacyConfirmed || firstId != null,
          'first_confirmed_deal_id': firstId,
          'first_confirmed_at': null,
          'customer_ratings_count': 2,
          'listing_inquiries_this_month': 2,
          'inquiries_month': '2026-12',
          'completed_properties_count': 3,
        },
      };
  @override
  Future<BrokerRatingSnapshot> achievementRatings() async =>
      const BrokerRatingSnapshot(
        average: 4.5,
        count: 2,
        latest: [
          BrokerRatingEntry(
            id: 1,
            rating: 5,
            customerName: 'عميل الاختبار الأول',
            comment: 'تعامل واضح',
          ),
          BrokerRatingEntry(
            id: 2,
            rating: 4,
            customerName: 'عميل الاختبار الثاني',
            comment: 'متابعة جيدة',
          ),
        ],
      );
  @override
  Future<BrokerInquiriesPage> achievementInquiries({
    String? month,
    int page = 1,
  }) async {
    periods.add((month, page));
    if (pending != null) return pending!.future;
    if (failOnce) {
      failOnce = false;
      throw DioException(
        requestOptions: RequestOptions(),
        type: DioExceptionType.connectionError,
      );
    }
    return BrokerInquiriesPage(
      month: month ?? '2026-12',
      currentPage: page,
      lastPage: 2,
      items: [
        BrokerInquiry(
          threadId: 70 + page,
          propertyId: 20 + page,
          propertyTitle: 'إعلان اختبار $page',
          customerName: 'عميل الاختبار $page',
          messageId: 30 + page,
          body: 'هل العقار ما زال متوفرًا؟',
        ),
      ],
    );
  }
}

class _Properties implements PropertyRepository {
  final queries = <(String, int)>[];
  @override
  Future<MyListingsPage> completedListingsPage({
    String completion = 'all',
    int page = 1,
    int perPage = 50,
    AccountRequestScope? requestScope,
  }) async {
    queries.add((completion, page));
    requestScope?.verify();
    final all = [
      PropertyDetails.fromJson({
        'id': 101,
        'title': 'عقار مباع سابقًا',
        'price': 1500000,
        'purpose': 'sale',
        'availability_status': 'sold',
        'can_edit': false,
        'can_delete': false,
      }),
      PropertyDetails.fromJson({
        'id': 102,
        'title': 'عقار مؤجر سابقًا',
        'price': 50000,
        'purpose': 'rent',
        'monthly_rent': 50000,
        'availability_status': 'rented',
        'can_edit': false,
        'can_delete': false,
      }),
    ];
    final items = all
        .where(
          (item) =>
              completion == 'all' || item.availabilityStatus == completion,
        )
        .toList();
    return MyListingsPage(
      items: items,
      currentPage: page,
      lastPage: 1,
      total: items.length,
    );
  }

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      throw UnimplementedError('$invocation');
}

GoRouter _router() => GoRouter(
      routes: [
        GoRoute(path: '/', builder: (_, __) => const BrokerDashboardScreen()),
        GoRoute(
          path: '/broker/activity',
          builder: (_, __) =>
              const Scaffold(body: Text('قائمة الصفقات القائمة')),
        ),
        GoRoute(
          path: '/broker/achievements/first-deal',
          builder: (_, __) => const BrokerFirstDealScreen(),
        ),
        GoRoute(
          path: '/broker/achievements/ratings',
          builder: (_, __) => const BrokerAchievementRatingsScreen(),
        ),
        GoRoute(
          path: '/broker/achievements/inquiries',
          builder: (_, state) => BrokerAchievementInquiriesScreen(
            month: state.uri.queryParameters['month'],
          ),
        ),
        GoRoute(
          path: '/completed-properties',
          builder: (_, __) => const CompletedPropertiesScreen(),
        ),
        GoRoute(
          path: '/messages/:id',
          builder: (_, state) =>
              Scaffold(body: Text('محادثة ${state.pathParameters['id']}')),
        ),
        GoRoute(
          path: '/properties/:id',
          builder: (_, state) =>
              Scaffold(body: Text('تفاصيل ${state.pathParameters['id']}')),
        ),
      ],
    );

void main() {
  setUpAll(loadUxFixtures);

  testWidgets(
    'four achievement cards are ordered RTL, swipeable and their whole surface opens the correct destination',
    (tester) async {
      final broker = _Broker(), properties = _Properties();
      final container = uxContainer(
        user: uxUser(type: 'broker'),
        broker: broker,
        extra: [propertyRepositoryProvider.overrideWithValue(properties)],
      );
      final router = _router();
      addTearDown(router.dispose);
      await pumpUx(tester, container, const SizedBox(), router: router);
      for (var index = 0; index < 4; index++) {
        expect(find.byKey(ValueKey('achievement-dot-$index')), findsOneWidget);
      }
      const kinds = ['firstDeal', 'ratings', 'inquiries', 'completed'];
      for (var index = 0; index < kinds.length; index++) {
        final pageView = find.descendant(
          of: find.byKey(const ValueKey('broker-achievement-carousel')),
          matching: find.byType(PageView),
        );
        if (index > 0) {
          await tester.drag(pageView, const Offset(290, 0));
          await tester.pumpAndSettle();
        }
        final card = find
            .byKey(ValueKey('achievement-card-${kinds[index]}'))
            .hitTestable()
            .first;
        expect(card, findsOneWidget);
        // Tap its blank padded edge, rather than only a label or icon.
        await tester.tapAt(
          tester.getRect(card).topRight - const Offset(18, -14),
        );
        await tester.pumpAndSettle();
        if (index == 0) expect(find.text('لم تُؤكّد صفقة بعد'), findsOneWidget);
        if (index == 1) {
          expect(find.text('4.5 من 5'), findsOneWidget);
          expect(find.text('2 تقييم'), findsOneWidget);
          expect(find.text('تعامل واضح'), findsOneWidget);
        }
        if (index == 2) {
          expect(find.text('الفترة: 2026-12'), findsOneWidget);
          expect(broker.periods.first, ('2026-12', 1));
          await tester.tap(find.text('فتح المحادثة').first);
          await tester.pumpAndSettle();
          expect(find.text('محادثة 71'), findsOneWidget);
          router.pop();
          await tester.pumpAndSettle();
        }
        if (index == 3) expect(find.text('العقارات المكتملة'), findsOneWidget);
        router.pop();
        await tester.pumpAndSettle();
      }
      expect(tester.takeException(), isNull);
      await closeUx(tester);
    },
  );

  testWidgets(
    'legacy confirmed achievement without an ordered id keeps truthful history and never invents a deal',
    (tester) async {
      final broker = _Broker()..legacyConfirmed = true;
      final container =
          uxContainer(user: uxUser(type: 'broker'), broker: broker);
      final router = _router();
      addTearDown(router.dispose);
      await pumpUx(tester, container, const SizedBox(), router: router);
      expect(find.text('توجد صفقة مؤكدة سابقة'), findsOneWidget);
      expect(find.text('لم تُؤكّد صفقة بعد'), findsNothing);
      await tester.tap(find
          .byKey(const ValueKey('achievement-card-firstDeal'))
          .hitTestable());
      await tester.pumpAndSettle();
      expect(find.text('توجد صفقة مؤكدة سابقة'), findsOneWidget);
      expect(find.text('لم تُؤكّد صفقة بعد'), findsNothing);
      expect(find.byType(BrokerDealScreen), findsNothing);
      expect(broker.openedDeals, isEmpty);
      await tester.tap(find.text('سجل الصفقات'));
      await tester.pumpAndSettle();
      expect(find.text('قائمة الصفقات القائمة'), findsOneWidget);
      expect(broker.openedDeals, isEmpty);
      await closeUx(tester);
    },
  );

  testWidgets(
      'first achievement opens exactly the server-selected earliest confirmed deal',
      (tester) async {
    final broker = _Broker()
      ..firstId = 42
      ..dealStatus = 'confirmed';
    final container = uxContainer(user: uxUser(type: 'broker'), broker: broker);
    await pumpUx(tester, container, const BrokerFirstDealScreen());
    await tester.pumpAndSettle();
    expect(broker.openedDeals, [42]);
    expect(
        tester.widget<BrokerDealScreen>(find.byType(BrokerDealScreen)).id, 42);
    expect(find.text('شقة حدة'), findsOneWidget);
    await closeUx(tester);
  });

  testWidgets(
    'completed history uses server filters and opens the retained listing, without edit menus',
    (tester) async {
      final properties = _Properties();
      final container = uxContainer(
        user: uxUser(type: 'broker'),
        extra: [propertyRepositoryProvider.overrideWithValue(properties)],
      );
      final router = _router()..go('/completed-properties');
      addTearDown(router.dispose);
      await pumpUx(tester, container, const SizedBox(), router: router);
      expect(find.text('عقار مباع سابقًا'), findsOneWidget);
      expect(find.text('عقار مؤجر سابقًا'), findsOneWidget);
      expect(find.byTooltip('خيارات البطاقة'), findsNothing);
      await tester.tap(find.byKey(const ValueKey('completed-filter-sold')));
      await tester.pumpAndSettle();
      expect(properties.queries, contains(('sold', 1)));
      expect(find.text('عقار مؤجر سابقًا'), findsNothing);
      await tester.tap(find.byKey(const ValueKey('completed-filter-rented')));
      await tester.pumpAndSettle();
      expect(properties.queries, contains(('rented', 1)));
      expect(find.text('عقار مباع سابقًا'), findsNothing);
      await tester.tap(find.text('عقار مؤجر سابقًا'));
      await tester.pumpAndSettle();
      expect(find.text('تفاصيل 102'), findsOneWidget);
      expect(tester.takeException(), isNull);
      await closeUx(tester);
    },
  );

  testWidgets(
    'inquiries retry a weak connection, keep the month when paging and preserve first page',
    (tester) async {
      final broker = _Broker()..failOnce = true;
      final container = uxContainer(
        user: uxUser(type: 'broker'),
        broker: broker,
      );
      await pumpUx(
        tester,
        container,
        const BrokerAchievementInquiriesScreen(month: '2026-11'),
      );
      expect(find.byType(AppErrorState), findsOneWidget);
      await tester.tap(find.text('إعادة المحاولة'));
      await tester.pumpAndSettle();
      expect(find.text('إعلان اختبار 1'), findsOneWidget);
      await tester.tap(find.text('تحميل المزيد'));
      await tester.pumpAndSettle();
      expect(find.text('إعلان اختبار 1'), findsOneWidget);
      expect(find.text('إعلان اختبار 2'), findsOneWidget);
      expect(broker.periods, [('2026-11', 1), ('2026-11', 1), ('2026-11', 2)]);
      await closeUx(tester);
    },
  );

  testWidgets(
    'an outstanding inquiry response cannot expose the old account conversation after switching accounts',
    (tester) async {
      final broker = _Broker()..pending = Completer<BrokerInquiriesPage>();
      final auth = UxAuth(uxUser(type: 'broker'));
      final container = uxContainer(auth: auth, broker: broker);
      await pumpUx(
        tester,
        container,
        const BrokerAchievementInquiriesScreen(month: '2026-12'),
      );
      expect(find.byType(AppLoadingState), findsOneWidget);
      auth.change(uxUser(id: 2, type: 'broker'));
      await tester.pumpAndSettle();
      broker.pending!.complete(
        const BrokerInquiriesPage(
          month: '2026-12',
          currentPage: 1,
          lastPage: 1,
          items: [
            BrokerInquiry(
              threadId: 11,
              propertyId: 7,
              propertyTitle: 'عنوان خاص سابق',
              customerName: 'العميل السابق',
              body: 'رسالة خاصة سابقة',
              messageId: 18,
            ),
          ],
        ),
      );
      await tester.pumpAndSettle();
      expect(find.text('رسالة خاصة سابقة'), findsNothing);
      expect(find.text('عنوان خاص سابق'), findsNothing);
      expect(find.text('فتح المحادثة'), findsNothing);
      expect(find.text('تغيّر الحساب'), findsOneWidget);
      await closeUx(tester);
    },
  );

  for (final screen in const <String, Widget>{
    'ratings': BrokerAchievementRatingsScreen(),
    'inquiries': BrokerAchievementInquiriesScreen(month: '2026-12'),
    'completed': CompletedPropertiesScreen(),
  }.entries) {
    testWidgets('${screen.key} remains readable with large Arabic at320', (
      tester,
    ) async {
      final container = uxContainer(
        user: uxUser(type: 'broker'),
        broker: _Broker(),
        extra: [propertyRepositoryProvider.overrideWithValue(_Properties())],
      );
      await pumpUx(
        tester,
        container,
        screen.value,
        size: const Size(320, 800),
        scale: 2.4,
      );
      expect(tester.takeException(), isNull);
      final scroll = find.byType(Scrollable).first;
      await tester.drag(scroll, const Offset(0, -350));
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);
      await closeUx(tester);
    });
  }

  for (final width in [320.0, 360.0]) {
    for (final scale in [1.0, 2.4]) {
      testWidgets(
          'all four achievement cards fit width $width at Arabic scale $scale',
          (tester) async {
        final container =
            uxContainer(user: uxUser(type: 'broker'), broker: _Broker());
        await pumpUx(tester, container, const BrokerDashboardScreen(),
            size: Size(width, 844), scale: scale);
        const kinds = ['firstDeal', 'ratings', 'inquiries', 'completed'];
        if (scale == 1) {
          final pages = find.descendant(
              of: find.byType(BrokerAchievementCarousel),
              matching: find.byType(PageView));
          final controller = tester.widget<PageView>(pages).controller!;
          Size? railCardSize;
          for (var index = 0; index < kinds.length; index++) {
            controller.jumpToPage(index);
            await tester.pumpAndSettle();
            final card = find
                .byKey(ValueKey('achievement-card-${kinds[index]}'))
                .hitTestable()
                .first;
            final size = tester.getSize(card);
            railCardSize ??= size;
            expect(size, railCardSize);
            expect(tester.widget<AppSurface>(card).onTap, isNotNull);
            expect(tester.takeException(), isNull);
          }
        } else {
          // Retain the accepted accessible layout: full-width stacked cards.
          expect(
              find.descendant(
                  of: find.byType(BrokerAchievementCarousel),
                  matching: find.byType(PageView)),
              findsNothing);
          for (final kind in kinds) {
            final card = find.byKey(ValueKey('achievement-card-$kind'));
            await tester.ensureVisible(card);
            await tester.pumpAndSettle();
            expect(card.hitTestable(), findsOneWidget);
            expect(tester.widget<AppSurface>(card).onTap, isNotNull);
            expect(tester.getSize(card).width, width - 32);
            expect(tester.takeException(), isNull);
          }
        }
        await closeUx(tester);
      });
    }
  }

  testWidgets(
    'capture actual package C widgets with synthetic fixtures for visual review',
    (tester) async {
      final output = Platform.environment['AQER_OWNER_C_SCREENSHOT_DIR'];
      if (output == null) return;
      final container = uxContainer(
        user: uxUser(type: 'broker'),
        broker: _Broker(),
        extra: [propertyRepositoryProvider.overrideWithValue(_Properties())],
      );
      Future<void> capture(String name, Widget child) async {
        final key = GlobalKey();
        await pumpUx(
          tester,
          container,
          child,
          boundary: key,
          size: const Size(390, 844),
        );
        await tester.pumpAndSettle();
        final banner = find.byType(HomePromotionalCarousel);
        if (banner.evaluate().isNotEmpty) {
          await tester.runAsync(() => precacheImage(
                const AssetImage('assets/brand/home-smart-assistant.webp'),
                tester.element(banner),
              ));
          await tester.pump();
        }
        final boundary =
            key.currentContext!.findRenderObject()! as RenderRepaintBoundary;
        await tester.runAsync(() async {
          final image = await boundary.toImage(pixelRatio: 2);
          final bytes = await image.toByteData(format: ui.ImageByteFormat.png);
          final path = File('$output/$name.png');
          await path.parent.create(recursive: true);
          await path.writeAsBytes(bytes!.buffer.asUint8List());
          image.dispose();
        });
        await closeUx(tester);
      }

      await capture('owner-c-achievements', const BrokerDashboardScreen());
      await capture('owner-c-completed', const CompletedPropertiesScreen());
      await capture('owner-c-ratings', const BrokerAchievementRatingsScreen());
      await capture(
        'owner-c-inquiries',
        const BrokerAchievementInquiriesScreen(month: '2026-12'),
      );
      await capture(
        'owner-c-home-banner',
        Scaffold(
          body: Padding(
            padding: const EdgeInsets.all(18),
            child: HomePromotionalCarousel(
              professional: true,
              onOpenMap: () {},
            ),
          ),
        ),
      );
    },
  );
}
