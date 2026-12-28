import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import '../features/discovery/presentation/marketplace_search_panel.dart';
import '../features/discovery/presentation/marketplace_search_screen.dart';
import 'package:flutter/material.dart';
import '../features/discovery/presentation/assisted_search_screen.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../features/account/data/auth_controller.dart';
import '../features/account/presentation/access_control_screen.dart';
import '../features/account/presentation/account_safety_screen.dart';
import '../features/account/presentation/account_verification_admin_screen.dart';
import '../features/account/presentation/auth_gate.dart';
import '../features/account/presentation/actor_scoped_page.dart';
import '../features/account/presentation/auth_screen.dart';
import '../features/account/presentation/broker_verification_admin_screen.dart';
import '../features/account/presentation/complete_profile_screen.dart';
import '../features/account/presentation/forgot_password_screen.dart';
import '../features/account/presentation/phone_verification_screen.dart';
import '../features/account/presentation/profile_screen.dart';
import '../features/admin/presentation/admin_dashboard_screen.dart';
import '../features/admin/presentation/audit_log_screen.dart';
import '../features/admin/presentation/platform_settings_screen.dart';
import '../features/agreements/presentation/agreement_detail_screen.dart';
import '../features/agreements/presentation/rental_contract_detail_screen.dart';
import '../features/app_shell/presentation/app_shell_screen.dart';
import '../features/broker/presentation/broker_workspaces.dart';
import '../features/broker/presentation/broker_achievement_details_screen.dart';
import '../features/broker/presentation/broker_activity.dart';
import '../features/broker/presentation/broker_directory.dart';
import '../features/messages/presentation/conversation_screen.dart';
import '../features/messages/presentation/conversation_profile_navigation.dart';
import '../features/messages/presentation/messages_screen.dart';
import '../features/messages/presentation/notifications_screen.dart';
import '../features/properties/domain/property_details.dart';
import '../features/discovery/domain/smart_search_filters.dart';
import '../features/discovery/presentation/marketplace_categories_screen.dart';
import '../features/discovery/presentation/marketplace_section_screen.dart';
import '../features/financial/presentation/receivable_payment_screen.dart';
import '../features/financial/presentation/financial_account_screen.dart';
import '../features/properties/presentation/add_property_wizard_screen.dart';
import '../features/properties/presentation/favorites_screen.dart';
import '../features/properties/presentation/my_listings_screen.dart';
import '../features/properties/presentation/completed_properties_screen.dart';
import '../features/properties/presentation/property_details_sheet.dart';
import '../features/properties/presentation/recent_properties_screen.dart';
import '../features/regions/presentation/regions_management_screen.dart';
import '../features/reviews/presentation/listing_review_screen.dart';
import '../features/services/presentation/services_screen.dart';
import '../features/support/presentation/support_center_screen.dart';
import '../features/support/presentation/support_help_screen.dart';
import '../features/support/presentation/support_staff_messages.dart';
import '../features/moderation/presentation/content_moderation_screen.dart';
import '../features/admin/presentation/general_manager_operations_screen.dart';
import '../features/support/presentation/support_tasks_screen.dart';
import '../features/support/presentation/support_users_screen.dart';
import '../features/support/presentation/support_work_log_screen.dart';
import '../features/support/presentation/support_workspace_screen.dart';
import '../core/network/legal_documents.dart';
import '../core/widgets/public_policy_links.dart';
import 'app_deep_links.dart';

final appRouterProvider = Provider<GoRouter>((ref) {
  final router = GoRouter(
    observers: [ref.watch(accountPopupObserverProvider)],
    initialLocation: '/',
    redirect: (context, state) {
      final location = internalLocationForAppLink(state.uri);
      if (LegalDocumentLocation.fromUri(state.uri) != null) return location;
      final user = ref.read(authControllerProvider).asData?.value;
      final id = user?.paymentOnlyReceivableId;
      if (id != null && id > 0) {
        final paymentPath = '/finance/receivables/$id';
        final path = state.uri.path;
        final suspensionRights = user?.hasAutomaticSuspension == true &&
            (path == '/support' || path == '/notifications' ||
             RegExp(r'^/support/moderation/[1-9]\d{0,11}$').hasMatch(path));
        return state.uri.toString() == paymentPath || path == '/account-safety' || suspensionRights ? null : paymentPath;
      }
      return location;
    },
    errorBuilder: (context, state) => const _RouteErrorScreen(),
    routes: [
      GoRoute(path: '/', builder: (context, state) => const AppShellScreen(), routes: [
        GoRoute(path: 'legal', builder: _publicLegalScreen),
        GoRoute(path: 'legal/:key', builder: _publicLegalScreen),
        GoRoute(path: 'legal/:key/:version', builder: _publicLegalScreen),
        // Keep a home page below a directly opened property link as well as
        // normal pushes, so dragging the sheet closed always has a destination.
        GoRoute(path: 'properties/:id', pageBuilder: (context, state) {
          final propertyId = int.tryParse(state.pathParameters['id'] ?? '');
          if (propertyId == null || propertyId <= 0) {
            return MaterialPage<void>(key: state.pageKey, child: const _RouteErrorScreen());
          }
          return PropertyDetailsSheetPage(key: state.pageKey, propertyId: propertyId,
            summary: state.extra is PropertySummary ? state.extra as PropertySummary : null);
        }),
      ]),
      GoRoute(path: '/smart-search', builder: (context, state) => AssistedSearchScreen(
        // Only an explicit caller copy (for example a temporary map journey)
        // seeds AI. Opening AI from Home never inherits its old text/filters.
        entryFilters: state.extra is SmartSearchFilters
          ? SmartSearchFilters.fromMap(Map<String, dynamic>.from((state.extra as SmartSearchFilters).values)) : null)),
      GoRoute(path: '/marketplace-search', builder: (context, state) => MarketplaceSearchScreen(
        openFilters: state.uri.queryParameters['filters'] == '1')),
      GoRoute(path: '/marketplace-categories/:purpose', builder: (context, state) =>
        MarketplaceCategoriesScreen(
          key: ValueKey(state.uri.toString()),
          initialPurpose: state.pathParameters['purpose'] ?? 'rent',
          initialType: state.uri.queryParameters['type'],
        )),
      GoRoute(path: '/marketplace-section', builder: (context, state) => MarketplaceSectionScreen(
        section: state.uri.queryParameters['section'] ?? 'latest',
        governorate: state.uri.queryParameters['governorate'], type: state.uri.queryParameters['type'],
        filters: state.extra is SmartSearchFilters ? state.extra as SmartSearchFilters : const SmartSearchFilters(),
        purpose: const ['sale', 'rent'].contains(state.uri.queryParameters['purpose']) ? state.uri.queryParameters['purpose'] : null,
        latitude:double.tryParse(state.uri.queryParameters['lat']??''),longitude:double.tryParse(state.uri.queryParameters['lon']??''))),
      GoRoute(path: '/brokers', builder: (context, state) => const BrokerDirectoryScreen()),
      GoRoute(path: '/advertisers/:id', builder: (context, state) {
        final id = int.tryParse(state.pathParameters['id'] ?? '') ?? 0;
        return id > 0 ? BrokerPublicProfileScreen(id: id) : const _RouteErrorScreen();
      }),
      GoRoute(path: '/broker/achievements/first-deal', builder: (_, __) => const Stage6AuthGate(
        requireListingManagement: true, requireProfessional: true, child: BrokerFirstDealScreen())),
      GoRoute(path: '/broker/achievements/ratings', builder: (_, __) => const Stage6AuthGate(
        requireListingManagement: true, requireProfessional: true, child: BrokerAchievementRatingsScreen())),
      GoRoute(path: '/broker/achievements/inquiries', builder: (_, state) => Stage6AuthGate(
        requireListingManagement: true, requireProfessional: true,
        child: BrokerAchievementInquiriesScreen(month: state.uri.queryParameters['month']))),
      GoRoute(path: '/completed-properties', builder: (_, __) => const Stage6AuthGate(child: CompletedPropertiesScreen())),
      GoRoute(path: '/broker/workspace', builder: (context, state) => const Stage6AuthGate(requireListingManagement: true, requireProfessional: true, child: BrokerDashboardScreen())),
      GoRoute(path: '/broker/customers', builder: (context, state) => Stage6AuthGate(requireListingManagement: true, requireProfessional: true,
        child: BrokerCustomersScreen(propertyId: int.tryParse(state.uri.queryParameters['property'] ?? ''), initialFilter: state.uri.queryParameters['filter'] ?? 'all'))),
      GoRoute(path: '/broker/availability', builder: (context, state) => Stage6AuthGate(requireListingManagement: true, child: BrokerAvailabilityScreen(initiallyDue: state.uri.queryParameters['due'] == '1'))),
      GoRoute(path: '/broker/finance', builder: (context, state) => const Stage6AuthGate(requireListingManagement: true, child: BrokerFinanceScreen())),
      GoRoute(path: '/finance/platform-dues', builder: (_, __) => const Stage6AuthGate(
        allowAutomaticSuspension: true,
        child: FinancialAccountScreen(platformDuesOnly: true),
      )),
      GoRoute(path: '/finance/receivables/:id', builder: (context, state) {
        final id = int.tryParse(state.pathParameters['id'] ?? '') ?? 0;
        if (id <= 0) return const _RouteErrorScreen();
        return Stage6AuthGate(
          allowAutomaticSuspension: true,
          paymentReceivableId: id,
          child: ReceivablePaymentScreen(receivableId: id),
        );
      }),
      GoRoute(path: '/broker/activity', builder: (_, __) => const Stage6AuthGate(child: BrokerActivityScreen())),
      GoRoute(path: '/broker/deals/:id', builder: (context, state) {
        final id = int.tryParse(state.pathParameters['id'] ?? '') ?? 0;
        return id > 0 ? Stage6AuthGate(child: BrokerDealScreen(id: id)) : const _RouteErrorScreen();
      }),
      GoRoute(
        path: '/auth',
        builder: (context, state) => AuthScreen(
          startWithRegister: state.uri.queryParameters['register'] == '1',
          startWithEmail: state.uri.queryParameters['email'] == '1',
        ),
      ),
      GoRoute(
        path: '/verify-phone',
        builder: (context, state) => const PhoneVerificationScreen(),
      ),
      GoRoute(
        path: '/complete-profile',
        builder: (context, state) => const Stage6AuthGate(
          requireActive: false,
          child: CompleteProfileScreen(),
        ),
      ),
      GoRoute(
        path: '/account-verification',
        redirect: (_, __) => '/my-listings',
      ),
      GoRoute(
        path: '/forgot-password',
        builder: (context, state) => const ForgotPasswordScreen(),
      ),
      GoRoute(path: '/account-deleted',
        redirect: (_, __) => ref.read(accountErasureReceiptProvider) == null ||
            ref.read(authControllerProvider).asData?.value != null ? '/' : null,
        builder: (_, __) => const AccountDeletedScreen()),
      GoRoute(path: '/account-safety', builder: (context, state) => const Stage6AuthGate(requireActive: false, child: AccountSafetyScreen())),
      GoRoute(
        path: '/profile',
        builder: (context, state) => const Stage6AuthGate(
          requireActive: false,
          child: ProfileScreen(),
        ),
      ),
      GoRoute(
        path: '/admin/access',
        builder: (context, state) => const Stage6AuthGate(
          child: AccessControlScreen(),
        ),
      ),
      GoRoute(
        path: '/admin/dashboard',
        builder: (context, state) => const Stage6AuthGate(
          child: AdminDashboardScreen(),
        ),
      ),
      GoRoute(
        path: '/admin/settings',
        builder: (context, state) => const Stage6AuthGate(
          child: PlatformSettingsScreen(),
        ),
      ),
      GoRoute(
        path: '/admin/audit-log',
        builder: (context, state) => const Stage6AuthGate(
          child: AuditLogScreen(),
        ),
      ),
      GoRoute(
        path: '/admin/listing-review',
        builder: (context, state) => const Stage6AuthGate(
          child: ListingReviewScreen(),
        ),
      ),
      GoRoute(
        path: '/broker/account-verification',
        redirect: (_, __) => '/my-listings',
      ),
      GoRoute(
        path: '/admin/broker-account-verifications',
        builder: (context, state) => const Stage6AuthGate(
          child: BrokerVerificationAdminScreen(),
        ),
      ),
      GoRoute(
        path: '/admin/account-verifications',
        builder: (context, state) => const Stage6AuthGate(
          child: AccountVerificationAdminScreen(),
        ),
      ),
      GoRoute(
        path: '/admin/regions',
        builder: (context, state) => const Stage6AuthGate(
          child: RegionsManagementScreen(),
        ),
      ),
      GoRoute(
        path: '/messages',
        builder: (context, state) =>
            const Stage6AuthGate(child: MessagesScreen()),
      ),
      GoRoute(
        path: '/messages/:id/profile',
        builder: (context, state) {
          final threadId = int.tryParse(state.pathParameters['id'] ?? '') ?? 0;
          if (threadId <= 0) return const _RouteErrorScreen();
          final extra = state.extra;
          final origin = extra is ConversationProfileOrigin ? extra : null;
          return Stage6AuthGate(child: ActorBoundPage(
            title: 'الملف العام',
            actorId: origin?.actorId,
            sessionEpoch: origin?.sessionEpoch,
            builder: (_) => ConversationParticipantProfileScreen(threadId: threadId),
          ));
        },
      ),
      GoRoute(
        path: '/messages/:id',
        builder: (context, state) {
          final threadId = int.tryParse(state.pathParameters['id'] ?? '');
          if (threadId == null || threadId <= 0) {
            return const _RouteErrorScreen();
          }
          return Stage6AuthGate(
            child: ConversationScreen(threadId: threadId,
              propertyId: int.tryParse(state.uri.queryParameters['property_id'] ?? '')),
          );
        },
      ),
      // Legacy index links lead to the inbox. Individual transactions stay
      // available to their participants through their own authenticated routes.
      GoRoute(path: '/agreements', redirect: (_, __) => '/messages'),
      GoRoute(
        path: '/agreements/:id',
        builder: (context, state) {
          final agreementId = int.tryParse(state.pathParameters['id'] ?? '');
          if (agreementId == null || agreementId <= 0) {
            return const _RouteErrorScreen();
          }
          return Stage6AuthGate(
            child: AgreementDetailScreen(agreementId: agreementId),
          );
        },
      ),
      GoRoute(
        path: '/rental-contracts/:id',
        builder: (context, state) {
          final contractId = int.tryParse(state.pathParameters['id'] ?? '');
          if (contractId == null || contractId <= 0) {
            return const _RouteErrorScreen();
          }
          return Stage6AuthGate(
            child: RentalContractDetailScreen(contractId: contractId),
          );
        },
      ),
      GoRoute(
        path: '/notifications',
        builder: (context, state) => Stage6AuthGate(
          allowTemporarySuspension: true,
          child: NotificationsScreen(workOnly: state.uri.queryParameters['work'] == '1')),
      ),
      GoRoute(
        path: '/admin/message-reports',
        redirect: (_, __) => '/support/workspace',
      ),
      GoRoute(path: '/admin/content-moderation', builder: (_, __) =>
        const Stage6AuthGate(child: ContentModerationScreen())),
      GoRoute(path: '/bookings', redirect: (_, __) => '/messages'),
      GoRoute(
        path: '/services',
        builder: (context, state) =>
            const Stage6AuthGate(child: ServicesScreen()),
      ),
      GoRoute(
        path: '/support',
        builder: (context, state) {
          final caseId = int.tryParse(state.uri.queryParameters['case'] ?? '');
          return Stage6AuthGate(allowAutomaticSuspension: true, child: caseId != null
              ? SupportHelpConversationScreen(key: ValueKey(caseId), caseId: caseId)
              : state.uri.queryParameters['view'] == 'cases' ? const SupportCenterScreen()
              : const SupportHelpScreen());
        },
      ),
      GoRoute(path: '/support/listing-decision/:id', builder: (context, state) {
        final id = int.tryParse(state.pathParameters['id'] ?? '') ?? 0;
        return id > 0 ? Stage6AuthGate(child: SupportDecisionScreen(id: id)) : const _RouteErrorScreen();
      }),
      GoRoute(path: '/support/moderation/:id', builder: (context, state) {
        final id = int.tryParse(state.pathParameters['id'] ?? '') ?? 0;
        return id > 0 ? Stage6AuthGate(allowTemporarySuspension: true,
            child: SupportDecisionScreen(id: id, moderation: true))
            : const _RouteErrorScreen();
      }),
      GoRoute(path: '/support/publication-hold/:id', builder: (context, state) {
        final id = int.tryParse(state.pathParameters['id'] ?? '') ?? 0;
        return id > 0 ? Stage6AuthGate(child: SupportDecisionScreen(id: id, publicationHold: true))
            : const _RouteErrorScreen();
      }),
      GoRoute(path: '/support/internal', builder: (context, state) =>
        const Stage6AuthGate(child: SupportMessagesScreen(executive: true))),
      GoRoute(path: '/support/internal/:id', builder: (context, state) {
        final id = int.tryParse(state.pathParameters['id'] ?? '') ?? 0;
        return id > 0 ? Stage6AuthGate(child: SupportStaffChatScreen(
          threadId: id, linkedTaskId: int.tryParse(state.uri.queryParameters['task'] ?? '')))
          : const _RouteErrorScreen();
      }),
      GoRoute(path: '/admin/general-manager/decisions/:id', builder: (context, state) {
        final id = int.tryParse(state.pathParameters['id'] ?? '') ?? 0;
        return id > 0 ? Stage6AuthGate(child: GeneralManagerDecisionScreen(taskId: id))
            : const _RouteErrorScreen();
      }),
      GoRoute(
        path: '/admin/support',
        redirect: (_, __) => '/support/workspace',
      ),
      GoRoute(
        path: '/support/workspace',
        builder: (context, state) => const Stage6AuthGate(
          child: SupportWorkspaceScreen(),
        ),
      ),
      GoRoute(
        path: '/support/workspace/tasks/:id',
        builder: (context, state) {
          final taskId = int.tryParse(state.pathParameters['id'] ?? '') ?? 0;
          if (taskId <= 0) return const _RouteErrorScreen();
          return Stage6AuthGate(
            child: SupportTasksScreen(
              key: ValueKey(taskId),
              initialTaskId: taskId,
              actingAsAgent: state.uri.queryParameters['manager'] != '1',
              openConversationFirst: state.uri.queryParameters['conversation'] == '1',
              title: 'تفاصيل المهمة',
            ),
          );
        },
      ),
      GoRoute(
        path: '/support/users',
        builder: (context, state) => const Stage6AuthGate(
          child: SupportUsersScreen(),
        ),
      ),
      GoRoute(
        path: '/support/worklog',
        builder: (context, state) => const Stage6AuthGate(
          child: SupportWorkLogScreen(),
        ),
      ),
      GoRoute(
        path: '/add-property',
        pageBuilder: (context, state) => CustomTransitionPage<void>(key: state.pageKey,
          opaque: false, barrierDismissible: true, barrierColor: Colors.black38,
          barrierLabel: MaterialLocalizations.of(context).modalBarrierDismissLabel,
          transitionsBuilder: (context, animation, secondaryAnimation, child) => FadeTransition(opacity: animation, child: child),
          child: Stage6AuthGate(
          requireListingEligible: true,
          child: AddPropertyWizardScreen(
            startWithAssistant: state.uri.queryParameters.containsKey('assistant')
                ? state.uri.queryParameters['assistant'] == '1'
                : null,
            showSavedDrafts: state.uri.queryParameters['drafts'] == '1',
            resumeLatest: state.uri.queryParameters['resume'] == '1',
          ),
        )),
      ),
      GoRoute(
        path: '/my-listings',
        builder: (context, state) => Stage6AuthGate(
          child: MyListingsScreen(
            initiallyShowCorrections: state.uri.queryParameters['corrections'] == '1',
          ),
        ),
      ),
      GoRoute(
        path: '/recent',
        builder: (context, state) => const RecentPropertiesScreen(),
      ),
      GoRoute(
        path: '/favorites',
        builder: (context, state) => Stage6AuthGate(
          child: FavoritesScreen(
            startInCompareMode: state.uri.queryParameters['compare'] == '1',
          ),
        ),
      ),
      GoRoute(path: '/marketplace-search-map', builder: (context, state) => const MarketplaceSearchMapScreen()),
      GoRoute(
        path: '/property-market',
        builder: (context, state) => AssistedSearchScreen(initialMapMode:true,entryFilters:SmartSearchFilters.fromMap({
          if(double.tryParse(state.uri.queryParameters['lat']??'')!=null && double.tryParse(state.uri.queryParameters['lon']??'')!=null) ...{
            'latitude':double.parse(state.uri.queryParameters['lat']!), 'longitude':double.parse(state.uri.queryParameters['lon']!), 'radius_km':30},
          if(state.uri.queryParameters['type']!=null)'type':state.uri.queryParameters['type'],
          if(state.uri.queryParameters['governorate']!=null)'governorate':state.uri.queryParameters['governorate'],
        })),
      ),
    ],
  );
  ref.listen(authControllerProvider, (previous, next) {
    if (previous?.asData?.value?.paymentOnlyReceivableId !=
        next.asData?.value?.paymentOnlyReceivableId) {
      router.refresh();
    }
  });
  return router;
});

Widget _publicLegalScreen(BuildContext context, GoRouterState state) {
  final location = LegalDocumentLocation.fromUri(state.uri);
  return location == null ? const _RouteErrorScreen() : PublicLegalScreen(location: location);
}

class _RouteErrorScreen extends StatelessWidget {
  const _RouteErrorScreen();

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        appBar: AppBar(title: const AppText('الرابط غير صالح')),
        body: Center(
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                const Icon(Icons.link_off_outlined, size: 52),
                const SizedBox(height: 16),
                const AppText(
                  'تعذر فتح هذا الرابط. قد يكون قديمًا أو غير مكتمل.',
                  textAlign: TextAlign.center,
                ),
                const SizedBox(height: 20),
                FilledButton.icon(
                  onPressed: () => context.go('/'),
                  icon: const Icon(Icons.home_outlined),
                  label: const AppText('العودة للرئيسية'),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
