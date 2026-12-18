import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../router/app_router.dart';
import '../../features/account/data/auth_repository.dart';
import '../../features/messages/domain/message_models.dart';
import '../../features/messages/domain/notification_destination.dart';
import '../network/api_client.dart';
import '../../features/account/data/auth_controller.dart';
import '../../features/messages/data/push_registration_repository.dart';
import '../local/stage6_secure_session_store.dart';
import '../firebase/firebase_signals.dart';

class PushLaunchCoordinator extends ConsumerStatefulWidget {
  const PushLaunchCoordinator({required this.child, super.key});

  final Widget child;

  @override
  ConsumerState<PushLaunchCoordinator> createState() =>
      _PushLaunchCoordinatorState();
}

class _PushLaunchCoordinatorState extends ConsumerState<PushLaunchCoordinator>
    with WidgetsBindingObserver {
  static const MethodChannel _channel = MethodChannel('real_estate/push');
  bool _consuming = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _channel.setMethodCallHandler((call) async {
      if (call.method == 'registrationChanged') await _syncRegistration();
      if (call.method == 'notificationOpened') await _consumeRoute();
    });
    WidgetsBinding.instance.addPostFrameCallback((_) => _consumeRoute());
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      _consumeRoute();
      _syncRegistration();
    }
  }

  Future<void> _syncRegistration() async {
    if (ref.read(authControllerProvider).asData?.value == null) return;
    try {
      await ref.read(pushRegistrationRepositoryProvider).syncIfGranted();
    } catch (_) {
      // Token refresh/sync is best-effort and never blocks app resume.
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _channel.setMethodCallHandler(null);
    super.dispose();
  }

  Future<void> _consumeRoute() async {
    if (_consuming) return;
    final actor = ref.read(authControllerProvider).asData?.value?.id;
    if (actor == null) return;
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    _consuming = true;
    try {
      String? route;
      try {
        final id = await _channel.invokeMethod<String>('consumeNotification');
        if (id == null || !RegExp(r'^[1-9][0-9]{0,18}$').hasMatch(id) || !_current(actor,epoch)) return;
        final auth = await ref.read(authRepositoryProvider).requiredAuthOptions();
        if (!_current(actor,epoch)) return;
        try {
          final response = await ref.read(dioProvider).post<Map<String,dynamic>>(
            '/notifications/$id/open', options: auth,
          ).timeout(const Duration(seconds: 8));
          final data = response.data?['data'];
          if (data is Map) route = notificationDestination(AppNotificationItem.fromJson(Map<String,dynamic>.from(data)));
        } catch (_) {
          // Opening a notice without a network connection still opens the inbox.
        }
        route ??= '/notifications';
      } on MissingPluginException {
        final legacy = (await _channel.invokeMethod<String>('consumeRoute'))?.trim();
        if (legacy != null && _allowed(legacy)) route = legacy;
      }
      if (route != null && _current(actor,epoch)) {
        FirebaseSignals.event(FirebaseSignal.opened);
        ref.read(appRouterProvider).go(route);
      }
    } on MissingPluginException {
      // Platforms without a native push bridge continue normally.
    } on PlatformException {
      // A malformed/disabled push provider must never block app startup.
    } finally {
      _consuming = false;
    }
  }

  bool _current(int actor, int epoch) => mounted && epoch == Stage6SecureSessionStore.instance.sessionEpoch &&
      ref.read(authControllerProvider).asData?.value?.id == actor;

  bool _allowed(String route) {
    if (route == '/notifications') return true;
    if (RegExp(r'^/support\?case=[1-9][0-9]*$').hasMatch(route)) return true;
    if (RegExp(r'^/(support/(workspace/tasks|internal)|admin/general-manager/decisions|broker/deals|finance/receivables)/[1-9][0-9]*$').hasMatch(route)) return true;
    return RegExp(r'^/properties/[1-9][0-9]*$').hasMatch(route) ||
        RegExp(r'^/messages/[1-9][0-9]*$').hasMatch(route);
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(authControllerProvider, (_, next) {
      if (next.asData?.value != null) _consumeRoute();
    });
    return widget.child;
  }
}
