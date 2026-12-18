import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:real_estate_mobile/core/theme/app_theme.dart';
import 'package:real_estate_mobile/features/discovery/presentation/home_ai_search_entry.dart';
import 'package:real_estate_mobile/features/discovery/presentation/home_promotional_carousel.dart';

final _assistant = find.byKey(const ValueKey('home-smart-search'));
final _map = find.byKey(const ValueKey('home-explore-map'));
final _tip = find.byKey(const ValueKey('home-property-tip'));

Future<void> _open(
  WidgetTester tester, {
  VoidCallback? assistant,
  VoidCallback? map,
  bool reduced = false,
  double scale = 1,
  bool dark = false,
}) async {
  tester.view.physicalSize = Size(scale == 1 ? 390 : 320, 820);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);
  await tester.pumpWidget(
    MaterialApp(
      theme: dark ? AppTheme.dark : AppTheme.light,
      home: Builder(
        builder: (context) => MediaQuery(
          data: MediaQuery.of(context).copyWith(
            disableAnimations: reduced,
            textScaler: TextScaler.linear(scale),
          ),
          child: Scaffold(
            body: Padding(
              padding: const EdgeInsets.all(18),
              child: HomePromotionalCarousel(
                professional: true,
                onOpenAssistant: assistant ?? () {},
                onOpenMap: map ?? () {},
              ),
            ),
          ),
        ),
      ),
    ),
  );
  await tester.pumpAndSettle();
}

void main() {
  testWidgets(
      'normal home banner preserves the existing assistant entry dimensions',
      (tester) async {
    tester.view.physicalSize = const Size(390, 820);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    await tester.pumpWidget(MaterialApp(
      theme: AppTheme.light,
      home: const Scaffold(
          body: Padding(
        padding: EdgeInsets.all(18),
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          HomeAiSearchEntry(wide: true, professional: true),
        ]),
      )),
    ));
    await tester.pumpAndSettle();
    final acceptedSize = tester.getSize(_assistant);
    await _open(tester);
    expect(tester.getSize(_assistant), acceptedSize);
    await tester.pumpWidget(const SizedBox());
  });

  testWidgets(
    'three home cards rotate every five seconds in order with stable geometry and explicit actions',
    (tester) async {
      var assistant = 0, map = 0;
      await _open(tester, assistant: () => assistant++, map: () => map++);
      expect(_assistant.hitTestable(), findsOneWidget);
      expect(
        find.text('ابحث عن عقار أو جهّز إعلانك').hitTestable(),
        findsOneWidget,
      );
      final size = tester.getSize(_assistant);
      await tester.tap(_assistant);
      expect(assistant, 1);
      expect(map, 0);
      await tester.pump(const Duration(milliseconds: 4999));
      expect(_assistant.hitTestable(), findsOneWidget);
      await tester.pump(const Duration(milliseconds: 1));
      expect(_map.hitTestable(), findsOneWidget);
      expect(tester.getSize(_map), size);
      expect(
        find.text('شاهد العقارات القريبة منك').hitTestable(),
        findsOneWidget,
      );
      await tester.tap(_map);
      expect(map, 1);
      await tester.pump(const Duration(seconds: 5));
      expect(_tip.hitTestable(), findsOneWidget);
      expect(tester.getSize(_tip), size);
      expect(tester.widget<InkWell>(_tip).onTap, isNull);
      expect(find.text('حدّد احتياجك قبل البحث').hitTestable(), findsOneWidget);
      await tester.tap(_tip);
      expect(assistant, 1);
      expect(map, 1);
      await tester.pump(const Duration(seconds: 5));
      expect(_assistant.hitTestable(), findsOneWidget);
      final dots = List.generate(
        3,
        (i) => find.byKey(ValueKey('home-promotion-dot-$i')),
      );
      expect(
        tester.getCenter(dots.first).dx,
        greaterThan(tester.getCenter(dots.last).dx),
      );
      await tester.pumpWidget(const SizedBox());
      await tester.pump(const Duration(seconds: 15));
      expect(tester.takeException(), isNull);
    },
  );

  testWidgets(
    'home rotation pauses for held touch and application background',
    (tester) async {
      await _open(tester);
      final gesture = await tester.startGesture(tester.getCenter(_assistant));
      await tester.pump(const Duration(seconds: 10));
      expect(_assistant.hitTestable(), findsOneWidget);
      await gesture.cancel();
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.paused);
      await tester.pump(const Duration(seconds: 10));
      expect(_assistant.hitTestable(), findsOneWidget);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
      await tester.pump(const Duration(seconds: 5));
      expect(_map.hitTestable(), findsOneWidget);
      await tester.pumpWidget(const SizedBox());
    },
  );

  testWidgets('offscreen home cannot advance or launch a destination', (
    tester,
  ) async {
    final router = GoRouter(
      routes: [
        GoRoute(
          path: '/',
          builder: (context, _) => Scaffold(
            body: HomePromotionalCarousel(
              onOpenAssistant: () => context.push('/next'),
              onOpenMap: () => context.push('/map'),
            ),
          ),
        ),
        GoRoute(
          path: '/next',
          builder: (_, __) => const Scaffold(body: Text('next page')),
        ),
        GoRoute(
          path: '/map',
          builder: (_, __) => const Scaffold(body: Text('map page')),
        ),
      ],
    );
    addTearDown(router.dispose);
    await tester.pumpWidget(
      MaterialApp.router(theme: AppTheme.light, routerConfig: router),
    );
    await tester.pumpAndSettle();
    await tester.tap(_assistant);
    await tester.pumpAndSettle();
    await tester.pump(const Duration(seconds: 15));
    expect(find.text('next page'), findsOneWidget);
    router.pop();
    await tester.pumpAndSettle();
    expect(_assistant.hitTestable(), findsOneWidget);
    await tester.pumpWidget(const SizedBox());
  });

  testWidgets(
    'reduced motion leaves first card steady and retains manual access to all three',
    (tester) async {
      var openedMap = 0;
      await _open(tester, reduced: true, map: () => openedMap++);
      await tester.pump(const Duration(seconds: 20));
      expect(_assistant.hitTestable(), findsOneWidget);
      await tester.tap(find.byKey(const ValueKey('home-promotion-dot-1')));
      await tester.pump();
      await tester.tap(_map);
      expect(openedMap, 1);
      await tester.tap(find.byKey(const ValueKey('home-promotion-dot-2')));
      await tester.pump();
      expect(_tip.hitTestable(), findsOneWidget);
      await tester.pumpWidget(const SizedBox());
    },
  );

  for (final dark in [false, true]) {
    testWidgets(
      'all cards retain equal dimensions with large Arabic at320 (${dark ? 'dark' : 'light'})',
      (tester) async {
        await _open(tester, reduced: true, scale: 2.4, dark: dark);
        final size = tester.getSize(_assistant);
        for (var i = 0; i < 3; i++) {
          await tester.tap(find.byKey(ValueKey('home-promotion-dot-$i')));
          await tester.pump();
          expect(tester.getSize([_assistant, _map, _tip][i]), size);
          expect(tester.takeException(), isNull);
        }
        await tester.pumpWidget(const SizedBox());
      },
    );
  }
}
