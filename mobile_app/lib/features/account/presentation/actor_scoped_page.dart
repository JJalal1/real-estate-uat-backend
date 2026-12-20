import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../../../core/network/api_error_message.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/widgets/app_components.dart';
import '../data/auth_controller.dart';
import '../data/account_request_scope.dart';
import '../domain/auth_user.dart';

/// Private page state belongs to one resolved account and permission scope.
/// Replacing the subtree also rejects late receipts through its mounted guards.
class ActorScopedPage extends ConsumerWidget {
  const ActorScopedPage({required this.title, required this.builder, super.key});
  final String title;
  final WidgetBuilder builder;
  Widget _state(Widget child) => Scaffold(appBar: AppBar(title: Text(title)), body: child);
  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final auth = ref.watch(authControllerProvider);
    if (auth.isLoading) return _state(const AppLoadingState(label: 'جارٍ تحميل الحساب…'));
    if (auth.hasError) {
      return _state(AppErrorState(message: friendlyApiError(auth.error!),
        onRetry: () => ref.invalidate(authControllerProvider)));
    }
    final actor = auth.asData?.value;
    if (actor == null) return _state(const Center(child: AppText('سجّل الدخول للمتابعة.')));
    return KeyedSubtree(key: ValueKey((actor.id, actor.isActive, actor.roles.toString(), actor.permissions.toString())),
      child: Builder(builder: builder));
  }
}

/// Forms initialized from private data cannot be transferred to another actor.
/// Keep the binding even if logout and login happen before the next frame.
class ActorBoundPage extends ConsumerStatefulWidget {
  const ActorBoundPage({required this.title, required this.builder, this.actorId, this.sessionEpoch, this.requestScope, super.key});
  final String title;
  final WidgetBuilder builder;
  // Snapshot the initiating account when a route carries preloaded private data.
  final int? actorId;
  final int? sessionEpoch;
  final AccountRequestScope? requestScope;
  @override
  ConsumerState<ActorBoundPage> createState() => _ActorBoundPageState();
}

class _ActorBoundPageState extends ConsumerState<ActorBoundPage> {
  int? _actor;
  int? _epoch;
  bool _changed = false;

  @override
  void initState() {
    super.initState();
    _actor = widget.actorId;
    // An unbound route may mount during auth bootstrap. Bind its epoch with
    // the first resolved actor; preloaded routes keep their explicit origin.
    _epoch = widget.sessionEpoch ??
        (_actor == null ? null : Stage6SecureSessionStore.instance.sessionEpoch);
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(authControllerProvider, (_, next) {
      if (_actor != null && next.asData != null &&
          (next.asData?.value?.id != _actor ||
           Stage6SecureSessionStore.instance.sessionEpoch != _epoch)) {
        setState(() => _changed = true);
      }
    });
    final auth = ref.watch(authControllerProvider);
    final actor = auth.asData?.value;
    if (widget.requestScope?.isCurrent == false) _changed = true;
    if (!_changed && _actor == null && actor != null) {
      _actor = actor.id;
      _epoch ??= Stage6SecureSessionStore.instance.sessionEpoch;
    }
    if (_actor != null && auth.asData != null &&
        (actor?.id != _actor || Stage6SecureSessionStore.instance.sessionEpoch != _epoch)) { _changed = true; }
    // Keep the normal guest entry state after logout. A later login still
    // cannot reuse this page's old private form, even with the same user ID.
    if (_changed && actor != null) {
      return Scaffold(appBar: AppBar(title: Text(widget.title)),
        body: AppEmptyState(title: 'تغيّر الحساب',
          message: 'أعد فتح هذه الصفحة من حسابك الحالي لحماية بيانات الحساب السابق.',
          icon: Icons.account_circle_outlined, actionLabel: 'العودة',
          onAction: () => Navigator.of(context).maybePop()));
    }
    return ActorScopedPage(title: widget.title, builder: widget.builder);
  }
}

Widget _accountOverlay({required int actor, required int epoch, required WidgetBuilder builder,
  required WidgetBuilder changed}) => _ActorBoundOverlay(actor: actor, epoch: epoch, builder: builder, changed: changed);

class _ActorBoundOverlay extends ConsumerStatefulWidget {
  const _ActorBoundOverlay({required this.actor, required this.epoch, required this.builder, required this.changed});
  final int actor;
  final int epoch;
  final WidgetBuilder builder;
  final WidgetBuilder changed;
  @override
  ConsumerState<_ActorBoundOverlay> createState() => _ActorBoundOverlayState();
}

class _ActorBoundOverlayState extends ConsumerState<_ActorBoundOverlay> {
  bool _expired = false;
  @override
  Widget build(BuildContext context) {
    ref.listen(authControllerProvider, (_, next) {
      if (next.asData != null && (next.asData?.value?.id != widget.actor ||
          Stage6SecureSessionStore.instance.sessionEpoch != widget.epoch)) { _expired = true; }
    });
    final current = ref.watch(authControllerProvider).asData?.value?.id;
    if (current != widget.actor ||
        Stage6SecureSessionStore.instance.sessionEpoch != widget.epoch) { _expired = true; }
    return _expired ? widget.changed(context) : widget.builder(context);
  }
}

// Bind at invocation, before the route's first build, and also reject a result
// if the account changes between closing a popup and resuming its caller.
Future<T?> _showAccountOverlay<T>(BuildContext context, WidgetRef ref,
    Future<T?> Function(int actor, int epoch) present) async {
  final actor = ref.read(authControllerProvider).asData?.value?.id;
  if (actor == null) return null;
  final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
  var alive = true;
  final subscription = ref.listenManual(authControllerProvider, (_, next) {
    if (next.asData?.value?.id != actor ||
        Stage6SecureSessionStore.instance.sessionEpoch != epoch) { alive = false; }
  });
  try {
    final result = await present(actor, epoch);
    return context.mounted && alive && Stage6SecureSessionStore.instance.sessionEpoch == epoch &&
        ref.read(authControllerProvider).asData?.value?.id == actor ? result : null;
  } finally {
    subscription.close();
  }
}

Future<T?> showActorDialog<T>({required BuildContext context, required WidgetRef ref,
  required WidgetBuilder builder, bool barrierDismissible = true}) =>
    _showAccountOverlay<T>(context, ref, (actor, epoch) => showDialog<T>(context: context,
      barrierDismissible: barrierDismissible, builder: (_) => _accountOverlay(actor: actor, epoch: epoch,
        builder: builder, changed: (dialog) => AlertDialog(title: const AppText('تغيّر الحساب'),
          content: const AppText('أغلق النافذة وأعد فتح العملية من حسابك الحالي.'),
          actions: [TextButton(onPressed: () => Navigator.pop(dialog), child: const AppText('إغلاق'))]))));

Future<T?> showActorModalBottomSheet<T>({required BuildContext context, required WidgetRef ref,
  required WidgetBuilder builder, bool isScrollControlled = false, bool useSafeArea = false,
  bool isDismissible = true, bool enableDrag = true}) =>
    _showAccountOverlay<T>(context, ref, (actor, epoch) => showModalBottomSheet<T>(context: context,
      isScrollControlled: isScrollControlled, useSafeArea: useSafeArea,
      isDismissible: isDismissible, enableDrag: enableDrag,
      builder: (_) => _accountOverlay(actor: actor, epoch: epoch, builder: builder,
        changed: (sheet) => SafeArea(child: Padding(padding: const EdgeInsets.all(24),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            const AppText('تغيّر الحساب'), const SizedBox(height: 12),
            TextButton(onPressed: () => Navigator.pop(sheet), child: const AppText('إغلاق')),
          ]))))));

/// Root Navigator popups outlive their launching page. Withdraw them after an
/// account/authorization change, including logout and same-ID login in one frame.
final accountPopupObserverProvider = Provider<NavigatorObserver>((ref) {
  final observer = _AccountPopupObserver();
  Object? signature(AuthUser? actor) => actor == null ? null
    : (actor.id,actor.isActive,actor.roles.toString(),actor.permissions.toString());
  var previous = signature(ref.read(authControllerProvider).asData?.value);
  ref.listen(authControllerProvider, (_, next) {
    if (next.asData == null) return;
    final current = signature(next.asData?.value);
    if (current != previous) observer.accountChanged();
    previous = current;
  });
  ref.onDispose(observer.deactivate);
  return observer;
});
class _AccountPopupObserver extends NavigatorObserver {
  bool _alive = true;
  bool _scheduled = false;
  void deactivate() { _alive = false; }
  void accountChanged() {
    if (!_alive || _scheduled) return;
    _scheduled = true;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      _scheduled = false;
      final owner = navigator;
      if (_alive && owner != null && owner.mounted) owner.popUntil((route) => route is! PopupRoute);
    });
    WidgetsBinding.instance.ensureVisualUpdate();
  }
}
