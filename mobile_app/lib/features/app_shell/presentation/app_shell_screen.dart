import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'dart:async';

import 'package:flutter/material.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/theme/messaging_system_navigation.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/widgets/app_components.dart';
import '../../../core/offline/offline_connection.dart';
import '../../account/data/auth_controller.dart';
import '../../properties/data/property_repository.dart';
import '../../account/domain/auth_user.dart';
import '../../account/presentation/account_screen.dart';
import '../../account/presentation/auth_gate.dart';
import '../../admin/presentation/general_manager_finance_screens.dart';
import '../../admin/presentation/general_manager_operations_screen.dart';
import '../../admin/presentation/manager_administration_screen.dart';
import '../../admin/presentation/manager_market_screen.dart';
import '../../discovery/presentation/marketplace_categories_screen.dart';
import '../../discovery/presentation/marketplace_home_screen.dart';
import '../../messages/data/unread_inbox_repository.dart';
import '../../messages/presentation/messages_screen.dart';
import '../../messages/presentation/unread_inbox_badge.dart';
import '../../broker/presentation/broker_workspaces.dart';
import '../../discovery/presentation/marketplace_search_panel.dart';
import '../../discovery/presentation/smart_search_assistant.dart';
import 'listing_creation_menu.dart';
import '../../support/data/support_workspace_repository.dart';
import '../../support/presentation/support_tasks_screen.dart';
import '../../support/presentation/support_staff_messages.dart';
import '../../support/presentation/support_map_screen.dart';
import '../../support/presentation/support_workspace_pages.dart';

class AppShellScreen extends ConsumerStatefulWidget {
  const AppShellScreen({super.key});

  @override
  ConsumerState<AppShellScreen> createState() => _AppShellScreenState();
}

class _AppShellScreenState extends ConsumerState<AppShellScreen> with WidgetsBindingObserver {
  int _index = 0;
  bool _exitDialogOpen = false, _createMenuOpen = false, _openingEditor = false;
  String? _lastMode;
  final Set<int> _visitedIndices = <int>{0};

  Timer? _marketTimer;
  int? _marketVersion;
  bool _checkingMarket = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    ref.listenManual(offlineConnectionProvider, (previous, current) {
      if (previous != current && current == OfflineConnection.offline) {
        ref.read(propertyDataRevisionProvider.notifier).state++;
      }
      if (previous == OfflineConnection.offline && current == OfflineConnection.online) {
        unawaited(_checkMarket());
      }
    });
    WidgetsBinding.instance.addPostFrameCallback((_) {
      final lifecycle = WidgetsBinding.instance.lifecycleState;
      if (mounted && (lifecycle == null || lifecycle == AppLifecycleState.resumed)) {
        _startMarketChecks();
      }
    });
  }

  void _startMarketChecks() {
    _marketTimer?.cancel();
    unawaited(_checkMarket());
    _marketTimer = Timer.periodic(const Duration(seconds: 20), (_) => _checkMarket());
  }

  Future<void> _checkMarket() async {
    if (_checkingMarket || !mounted) return;
    final user = ref.read(authControllerProvider).asData?.value;
    final mode = _modeFor(user);
    if (mode == 'agent' && user != null) {
      ref.invalidate(supportNavigationCountsProvider(
        (user.id, Stage6SecureSessionStore.instance.sessionEpoch),
      ));
      return;
    }
    if (user != null) ref.invalidate(supportUnreadPageProvider);
    if (!const {'anonymous', 'regular', 'advertiser', 'broker', 'platform'}.contains(mode)) return;
    _checkingMarket = true;
    try {
      final version = await ref.read(propertyRepositoryProvider).inventoryVersion();
      if (!mounted || version == null) return;
      if (_marketVersion != version) {
        ref.read(propertyDataRevisionProvider.notifier).state++;
      }
      _marketVersion = version;
    } catch (_) {
      // Discovery reports its own connection state. Recheck after reconnecting.
    } finally {
      _checkingMarket = false;
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      _startMarketChecks();
    } else {
      _marketTimer?.cancel();
    }
  }

  @override
  void dispose() {
    _marketTimer?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  Future<void> _confirmExit() async {
    if (_exitDialogOpen || !mounted) return;
    _exitDialogOpen = true;
    final shouldExit = await showDialog<bool>(
      context: context,
      barrierDismissible: false,
      builder: (dialogContext) => AppDirectionality(

        child: AlertDialog(
          title: const AppText('الخروج من التطبيق؟'),
          content: const AppText('هل تريد إغلاق التطبيق الآن؟ يمكنك اختيار إلغاء للمتابعة.'),
          actions: [
            TextButton(
              onPressed: () => Navigator.of(dialogContext).pop(false),
              child: const AppText('إلغاء'),
            ),
            EbrokerFilledButton.icon(
              onPressed: () => Navigator.of(dialogContext).pop(true),
              icon: const EbrokerIcon(Icons.exit_to_app),
              label: const AppText('خروج'),
            ),
          ],
        ),
      ),
    );
    _exitDialogOpen = false;
    if (shouldExit == true && mounted) await SystemNavigator.pop();
  }

  void _createListing() {
    if (_openingEditor) return;
    FocusManager.instance.primaryFocus?.unfocus();
    ref.read(brokerAssistantMenuProvider.notifier).state = false;
    setState(() => _createMenuOpen = !_createMenuOpen);
  }

  void _closeCreationMenu() {
    if (_createMenuOpen) setState(() => _createMenuOpen = false);
  }

  Future<void> _selectCreationMode(bool assisted) async {
    if (!_createMenuOpen || _openingEditor) return;
    setState(() => _createMenuOpen = false);
    await _openListingEditor('/add-property?assistant=${assisted ? 1 : 0}');
  }

  Future<void> _openListingEditor(String route) async {
    _openingEditor = true;
    try {
      await context.push<void>(route);
    } finally {
      _openingEditor = false;
    }
  }

  void _selectTab(int value) {
    _closeCreationMenu();
    ref.read(brokerAssistantMenuProvider.notifier).state = false;
    if (value == _index) return;
    setState(() {
      _visitedIndices.add(value);
      _index = value;
    });
  }

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(authControllerProvider).asData?.value;
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final actorKey = '${user?.id ?? 'guest'}:$epoch';
    final mode = _modeFor(user);
    final shell = _shellFor(mode);
    final unreadCount = shell.items.any((item) => item.showsUnreadMessages)
        ? ref.watch(messageUnreadCountProvider)
        : 0;
    final supportCounts = mode == 'agent' && user != null
        ? ref.watch(supportNavigationCountsProvider((user.id, epoch))).valueOrNull
        : null;

    final accountScope = '$mode:$actorKey';
    if (_lastMode != accountScope) {
      _lastMode = accountScope;
      _index = 0;
      _createMenuOpen = false;
      _visitedIndices
        ..clear()
        ..add(0);
    }
    if (_index >= shell.pages.length) {
      _index = 0;
      _visitedIndices
        ..clear()
        ..add(0);
    }

    final lazyPages = List<Widget>.generate(
      shell.pages.length,
      (pageIndex) => _visitedIndices.contains(pageIndex)
          ? TickerMode(enabled: pageIndex == _index,
              child: KeyedSubtree(key: ValueKey('$accountScope:$pageIndex'),
                child: shell.pages[pageIndex] is MarketplaceSearchMapScreen
                  ? MarketplaceSearchMapScreen(embedded: true, active: pageIndex == _index)
                  : shell.pages[pageIndex]))
          : const SizedBox.shrink(),
      growable: false,
    );

    return AppDirectionality(

      child: PopScope(
        canPop: false,
        onPopInvokedWithResult: (didPop, result) {
          if (!didPop) {
            if (ref.read(brokerAssistantMenuProvider)) {
              ref.read(brokerAssistantMenuProvider.notifier).state = false;
            } else if (_createMenuOpen) {
              _closeCreationMenu();
            } else {
              _confirmExit();
            }
          }
        },
        child: MessagingSystemNavigation(
          enabled: shell.items[_index].showsUnreadMessages,
          child: Scaffold(
            body: Stack(children: [
              ExcludeSemantics(excluding: _createMenuOpen,
                child: IndexedStack(index: _index, children: lazyPages)),
              if (const ['anonymous', 'regular', 'advertiser', 'broker'].contains(mode))
                ListingCreationMenu(isOpen: _createMenuOpen,
                  onClose: _closeCreationMenu, onSelected: _selectCreationMode),
            ]),
            bottomNavigationBar: AppNavigationBar(
              destinations: shell.items
                  .map((item) {
                    final supportBadge = item.supportBadge;
                    final staffCount = switch (supportBadge) {
                      _SupportBadge.inbox => supportCounts?.inbox ?? 0,
                      _SupportBadge.messages => supportCounts?.unreadConversations ?? 0,
                      null => 0,
                    };
                    return AppNavDestination(
                      label: item.label,
                      icon: item.icon,
                      unreadCount: item.showsUnreadMessages ? unreadCount : staffCount,
                      unreadNoun: supportBadge?.noun ?? 'رسالة غير مقروءة',
                      decorateIcon: item.showsUnreadMessages
                          ? (icon) => MessageUnreadBadge(child: icon)
                          : supportBadge == null ? null : (icon) => InboxCountBadge(
                              count: staffCount,
                              noun: supportBadge.noun,
                              badgeKey: ValueKey('support-${supportBadge.name}-count'),
                              child: icon,
                            ),
                    );
                  })
                  .toList(growable: false),
              selectedIndex: _index,
              onSelected: _selectTab,
              onCreate: const ['anonymous', 'regular', 'advertiser', 'broker'].contains(mode)
                  ? _createListing
                  : null,
              createExpanded: _createMenuOpen,
            ),
          ),
        ),
      ),
    );
  }

  String _modeFor(AuthUser? user) {
    if (user == null) return 'anonymous';
    final roles = user.roles;
    if (user.isPlatformOwner == true || roles.contains('super_admin')) {
      return 'platform';
    }
    if (roles.contains('support_agent')) return 'agent';
    if (user.hasMarketplaceProfessionalProfile == true) {
      return user.isBroker == true ? 'broker' : 'advertiser';
    }
    return 'regular';
  }

  _ShellData _shellFor(String mode) {
    const account = AccountScreen();
    switch (mode) {
      case 'broker':
        return _ShellData(pages: [
          const MarketplaceHomeScreen(),
          const Stage6AuthGate(requireProfessional: true, child: BrokerDashboardScreen()),
          const Stage6AuthGate(requireProfessional: true, child: MessagesScreen()),
          account,
        ], items: const [
          _NavItemData(label: 'الرئيسية', icon: Icons.home_outlined),
          _NavItemData(label: 'إعلاناتي', icon: Icons.inventory_2_outlined),
          _NavItemData(label: 'الرسائل', icon: Icons.chat_bubble_outline, showsUnreadMessages: true),
          _NavItemData(label: 'حسابي', icon: Icons.account_circle_outlined),
        ]);
      case 'agent':
        return _ShellData(
          pages: [
            const SupportAgentHomeScreen(),
            SupportTasksScreen(
              initialScope: 'inbox',
              title: 'الوارد',
              onSupportConversationClaimed: () => _selectTab(3),
            ),
            const SupportMapScreen(),
            const SupportMessagesScreen(),
            account,
          ],
          items: const [
            _NavItemData(label: 'لوحة الدعم', icon: Icons.dashboard_outlined),
            _NavItemData(label: 'الوارد', icon: Icons.inbox_outlined, supportBadge: _SupportBadge.inbox),
            _NavItemData(label: 'الخريطة', icon: Icons.map_outlined),
            _NavItemData(label: 'الرسائل', icon: Icons.chat_bubble_outline, supportBadge: _SupportBadge.messages),
            _NavItemData(label: 'حسابي', icon: Icons.account_circle_outlined),
          ],
        );
      case 'platform':
        return const _ShellData(
          pages: [
            GeneralManagerOperationsScreen(GeneralManagerSection.home),
            ManagerMarketScreen(),
            ManagerAdministrationScreen(),
            GeneralManagerFinanceWorkspaceScreen(),
            AccountScreen(),
          ],
          items: [
            _NavItemData(label: 'الرئيسية', icon: Icons.space_dashboard_outlined),
            _NavItemData(label: 'السوق', icon: Icons.storefront_outlined),
            _NavItemData(label: 'الإدارة', icon: Icons.account_tree_outlined),
            _NavItemData(label: 'المالية', icon: Icons.wallet_outlined),
            _NavItemData(label: 'حسابي', icon: Icons.account_circle_outlined),
          ],
        );
      case 'advertiser':
        return _ShellData(pages: [
          const MarketplaceHomeScreen(), const MarketplaceSearchMapScreen(embedded: true), const Stage6AuthGate(guestIcon: Icons.chat_bubble_outline, child: MessagesScreen()), account,
        ], items: const [
          _NavItemData(label: 'الرئيسية', icon: Icons.home_outlined),
          _NavItemData(label: 'الخريطة', icon: Icons.map_outlined),
          _NavItemData(label: 'الرسائل', icon: Icons.chat_bubble_outline, showsUnreadMessages: true),
          _NavItemData(label: 'حسابي', icon: Icons.account_circle_outlined),
        ]);
      case 'regular':
      default:
        return _ShellData(
          pages: [
            const MarketplaceHomeScreen(),
            const MarketplaceCategoriesScreen(),
            const Stage6AuthGate(guestIcon: Icons.chat_bubble_outline, child: MessagesScreen()),
            account,
          ],
          items: const [
            _NavItemData(label: 'الرئيسية', icon: Icons.travel_explore_outlined),
            _NavItemData(label: 'الأقسام', icon: Icons.grid_view_outlined),
            _NavItemData(label: 'الرسائل', icon: Icons.chat_bubble_outline, showsUnreadMessages: true),
            _NavItemData(label: 'حسابي', icon: Icons.account_circle_outlined),
          ],
        );
    }
  }
}

class _ShellData {
  const _ShellData({required this.pages, required this.items});
  final List<Widget> pages;
  final List<_NavItemData> items;
}

class _NavItemData {
  const _NavItemData({required this.label, required this.icon, this.showsUnreadMessages = false,
    this.supportBadge});
  final String label;
  final IconData icon;
  final bool showsUnreadMessages;
  final _SupportBadge? supportBadge;
}

enum _SupportBadge {
  inbox('مهمة بانتظار الاستلام'),
  messages('محادثة دعم غير مقروءة');

  const _SupportBadge(this.noun);
  final String noun;
}
