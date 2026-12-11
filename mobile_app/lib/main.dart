import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'core/theme/app_theme.dart';
import 'core/offline/offline_coordinator.dart';
import 'core/theme/theme_controller.dart';
import 'core/release/release_gate.dart';
import 'core/push/push_launch_coordinator.dart';
import 'core/firebase/firebase_signals.dart';
import 'core/widgets/content_moderation_notice.dart';
import 'router/app_router.dart';
import 'features/map/presentation/aqer_map.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  final startup = Stopwatch()..start();
  FirebaseSignals.installErrorHandlers();
  if (AqerMap.iosGoogleMapsRequested) {
    await AqerMap.initializeIosGoogleMaps();
  }
  runApp(const ProviderScope(child: RealEstateApp()));
  WidgetsBinding.instance.addPostFrameCallback((_) {
    FirebaseSignals.elapsed(FirebaseSignal.startup,startup.elapsedMilliseconds);
  });
}

class RealEstateApp extends ConsumerWidget {
  const RealEstateApp({super.key, this.acceptanceWrapper});

  // Used only by the separately compiled, opt-in UAT acceptance entrypoint.
  final Widget Function(BuildContext, Widget)? acceptanceWrapper;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final router = ref.watch(appRouterProvider);
    final themeMode = ref.watch(appThemeModeProvider);

    return MaterialApp.router(
      debugShowCheckedModeBanner: false,
      title: 'عقاري',
      locale: const Locale('ar'),
      supportedLocales: const [Locale('ar')],
      localizationsDelegates: const [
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
        final content = ContentModerationNoticeHost(child: OfflineCoordinator(child: PushLaunchCoordinator(
          child: ReleaseGate(
            child: child ?? const SizedBox.shrink(),
          ),
        )));
        return acceptanceWrapper?.call(context, content) ?? content;
      },
    );
  }
}
