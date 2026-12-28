import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'core/theme/app_theme.dart';
import 'core/localization/app_language.dart';
import 'core/localization/app_localizations.dart';
import 'core/offline/offline_coordinator.dart';
import 'core/theme/theme_controller.dart';
import 'core/release/release_gate.dart';
import 'core/push/push_launch_coordinator.dart';
import 'core/firebase/firebase_signals.dart';
import 'core/widgets/content_moderation_notice.dart';
import 'core/network/private_acceptance.dart';
import 'core/network/private_acceptance_gate.dart';
import 'router/app_router.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  final startup = Stopwatch()..start();
  FirebaseSignals.installErrorHandlers();
  runApp(const ProviderScope(child: _AppEntry()));
  WidgetsBinding.instance.addPostFrameCallback((_) {
    FirebaseSignals.elapsed(FirebaseSignal.startup,startup.elapsedMilliseconds);
  });
}

class _AppEntry extends ConsumerWidget {
  const _AppEntry();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    const app = RealEstateApp();
    final acceptance = ref.watch(privateAcceptanceProvider);
    return acceptance == null ? app : PrivateAcceptanceGate(transport: acceptance, child: app);
  }
}

class RealEstateApp extends ConsumerWidget {
  const RealEstateApp({super.key, this.acceptanceWrapper});

  // Used only by the separately compiled, opt-in UAT acceptance entrypoint.
  final Widget Function(BuildContext, Widget)? acceptanceWrapper;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final router = ref.watch(appRouterProvider);
    final themeMode = ref.watch(appThemeModeProvider);
    final language = ref.watch(appLanguageProvider);

    return MaterialApp.router(
      debugShowCheckedModeBanner: false,
      title: language == AppLanguage.english ? 'AQARI' : 'عقاري',
      locale: language.locale,
      supportedLocales: const [Locale('ar'), Locale('en')],
      localizationsDelegates: const [
        AqariLocalizations.delegate,
        GlobalMaterialLocalizations.delegate,
        GlobalWidgetsLocalizations.delegate,
        GlobalCupertinoLocalizations.delegate,
      ],
      theme: AppTheme.light,
      darkTheme: AppTheme.dark,
      themeMode: themeMode,
      routerConfig: router,
      scaffoldMessengerKey: ref.watch(contentModerationMessengerKeyProvider),
      builder: (context, child) {
        final content = ContentModerationNoticeHost(
          openRestriction: (id) => router.push<void>('/support/moderation/$id'),
          child: OfflineCoordinator(
            child: PushLaunchCoordinator(
              child: ReleaseGate(child: child ?? const SizedBox.shrink()),
            ),
          ),
        );
        return acceptanceWrapper?.call(context, content) ?? content;
      },
    );
  }
}
