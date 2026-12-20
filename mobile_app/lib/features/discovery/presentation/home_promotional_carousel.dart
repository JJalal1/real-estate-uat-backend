import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'dart:async';

import 'package:flutter/material.dart';

import 'home_ai_search_entry.dart';

/// Home-only rotation. No network request or new assistant/search journey is
/// started by a timer; actions stay explicit and keep their existing handlers.
class HomePromotionalCarousel extends StatefulWidget {
  const HomePromotionalCarousel({
    required this.onOpenMap,
    this.professional = false,
    this.onOpenAssistant,
    super.key,
  });

  final VoidCallback onOpenMap;
  final VoidCallback? onOpenAssistant;
  final bool professional;

  @override
  State<HomePromotionalCarousel> createState() =>
      _HomePromotionalCarouselState();
}

class _HomePromotionalCarouselState extends State<HomePromotionalCarousel>
    with WidgetsBindingObserver {
  Timer? _timer;
  int _index = 0;
  bool _foreground = true, _motion = true, _visible = true;
  bool _focused = false, _hovered = false;
  final _pointers = <int>{};
  ModalRoute<dynamic>? _route;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    final state = WidgetsBinding.instance.lifecycleState;
    _foreground = state == null || state == AppLifecycleState.resumed;
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    _route = ModalRoute.of(context);
    _visible = TickerMode.of(context);
    _motion = !MediaQuery.disableAnimationsOf(context) &&
        !MediaQuery.accessibleNavigationOf(context);
    _schedule();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    _foreground = state == AppLifecycleState.resumed;
    _schedule();
  }

  void _schedule() {
    _timer?.cancel();
    if (!_foreground ||
        !_visible ||
        !_motion ||
        _focused ||
        _hovered ||
        _pointers.isNotEmpty) {
      return;
    }
    _timer = Timer(const Duration(seconds: 5), () {
      if (!mounted) return;
      if (_route?.isCurrent != false) setState(() => _index = (_index + 1) % 3);
      _schedule();
    });
  }

  void _release(PointerEvent event) {
    _pointers.remove(event.pointer);
    _schedule();
  }

  void _select(int index) {
    setState(() => _index = index);
    _schedule();
  }

  @override
  void dispose() {
    _timer?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return AppDirectionality(

      child: Focus(
        canRequestFocus: false,
        onFocusChange: (value) {
          _focused = value;
          _schedule();
        },
        child: MouseRegion(
          onEnter: (_) {
            _hovered = true;
            _schedule();
          },
          onExit: (_) {
            _hovered = false;
            _schedule();
          },
          child: Listener(
            onPointerDown: (event) {
              _pointers.add(event.pointer);
              _schedule();
            },
            onPointerUp: _release,
            onPointerCancel: _release,
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                // An IndexedStack keeps every card at the same measured size,
                // including large Arabic text, without a vertical feed jump.
                LayoutBuilder(builder: (context, constraints) {
                  final heights = [
                    HomeFeatureBanner.heightFor(context, constraints.maxWidth,
                        'المساعد الذكي', 'ابحث عن عقار أو جهّز إعلانك'),
                    HomeFeatureBanner.heightFor(context, constraints.maxWidth,
                        'استكشف الخريطة', 'شاهد العقارات القريبة منك'),
                    HomeFeatureBanner.heightFor(context, constraints.maxWidth,
                        'نصيحة عقارية', 'حدّد احتياجك قبل البحث'),
                  ];
                  final height = heights.reduce((a, b) => a > b ? a : b);
                  return SizedBox(
                      height: height,
                      child: IndexedStack(
                        key: const ValueKey('home-promotional-cards'),
                        sizing: StackFit.expand,
                        index: _index,
                        alignment: AlignmentDirectional.center,
                        children: [
                          HomeAiSearchEntry(
                            wide: true,
                            homeCopy: true,
                            professional: widget.professional,
                            onPressed: widget.onOpenAssistant,
                          ),
                          HomeFeatureBanner(
                            actionKey: const ValueKey('home-explore-map'),
                            title: 'استكشف الخريطة',
                            description: 'شاهد العقارات القريبة منك',
                            background: const Color(0xFFE3F2F6),
                            onPressed: widget.onOpenMap,
                            illustration: const Icon(
                              Icons.map_outlined,
                              color: Color(0xFF007C86),
                              size: 52,
                            ),
                          ),
                          const HomeFeatureBanner(
                            actionKey: ValueKey('home-property-tip'),
                            title: 'نصيحة عقارية',
                            description: 'حدّد احتياجك قبل البحث',
                            background: Color(0xFFF1F2E3),
                            illustration: Icon(
                              Icons.home_work_outlined,
                              color: Color(0xFF6A7754),
                              size: 52,
                            ),
                          ),
                        ],
                      ));
                }),
                SizedBox(
                  height: 24,
                  child: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      for (var i = 0; i < 3; i++)
                        Semantics(
                          label: [
                            'المساعد الذكي',
                            'استكشف الخريطة',
                            'نصيحة عقارية',
                          ][i],
                          selected: _index == i,
                          button: true,
                          child: InkResponse(
                            key: ValueKey('home-promotion-dot-$i'),
                            onTap: () => _select(i),
                            radius: 20,
                            child: SizedBox(
                              width: 32,
                              height: 24,
                              child: Center(
                                child: Container(
                                  width: _index == i ? 14 : 5,
                                  height: 5,
                                  decoration: BoxDecoration(
                                    color: _index == i
                                        ? scheme.primary
                                        : scheme.outlineVariant,
                                    borderRadius: BorderRadius.circular(4),
                                  ),
                                ),
                              ),
                            ),
                          ),
                        ),
                    ],
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
