import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter/foundation.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/app_components.dart';
import '../data/notification_preference_repository.dart';
import '../data/push_registration_repository.dart';
import '../../account/presentation/actor_scoped_page.dart';

class NotificationPreferencesScreen extends StatelessWidget {
  const NotificationPreferencesScreen({super.key});
  @override
  Widget build(BuildContext context) => ActorScopedPage(
    title: 'تفضيلات الإشعارات', builder: (_) => const _NotificationPreferencesPage());
}

class _NotificationPreferencesPage extends ConsumerStatefulWidget {
  const _NotificationPreferencesPage();
  @override
  ConsumerState<_NotificationPreferencesPage> createState() =>
      _NotificationPreferencesScreenState();
}

class _NotificationPreferencesScreenState
    extends ConsumerState<_NotificationPreferencesPage> {
  NotificationPreferences? _draft;
  bool _saving = false;

  @override
  Widget build(BuildContext context) {
    final state = ref.watch(notificationPreferencesProvider);
    final loaded = state.asData?.value;
    _draft ??= loaded;

    return AppDirectionality(

      child: Scaffold(
        appBar: const AppAppBar(title: 'تفضيلات الإشعارات'),
        body: state.when(
          loading: () => const _PreferenceSkeleton(),
          error: (error, _) => AppErrorState(
            message: friendlyApiError(error),
            onRetry: () => ref.invalidate(notificationPreferencesProvider),
          ),
          data: (serverValue) {
            final value = _draft ?? serverValue;
            return ListView(
              padding: const EdgeInsetsDirectional.fromSTEB(
                AppLayout.compactPageGutter,
                AppSpacing.s16,
                AppLayout.compactPageGutter,
                AppSpacing.s40,
              ),
              children: [
                _PreferenceCard(
                  icon: Icons.chat_bubble_outline,
                  title: 'الرسائل',
                  subtitle: 'رسالة جديدة في محادثة عقارية.',
                  value: value.messages,
                  onChanged: _saving ? null : (enabled) => _change(
                    value.copyWith(messages: enabled),
                  ),
                ),
                const SizedBox(height: AppSpacing.s10),
                _PreferenceCard(
                  icon: Icons.home_work_outlined,
                  title: 'نشاط إعلاناتي',
                  subtitle: 'تحديثات ومراجعات مرتبطة بإعلاناتك العقارية.',
                  value: value.listingActivity,
                  onChanged: _saving ? null : (enabled) => _change(
                    value.copyWith(listingActivity: enabled),
                  ),
                ),
                const SizedBox(height: AppSpacing.s10),
                _PreferenceCard(
                  icon: Icons.favorite_border,
                  title: 'المفضلة',
                  subtitle: 'تغيّر سعر عقار في المفضلة.',
                  value: value.discoveryAlerts,
                  onChanged: _saving ? null : (enabled) => _change(
                    value.copyWith(discoveryAlerts: enabled),
                  ),
                ),
                const SizedBox(height: AppSpacing.s10),
                _PreferenceCard(
                  icon: Icons.design_services_outlined,
                  title: 'الخدمات',
                  subtitle: 'تحديثات الخدمات الاختيارية داخل التطبيق.',
                  value: value.services,
                  onChanged: _saving ? null : (enabled) => _change(
                    value.copyWith(services: enabled),
                  ),
                ),
                const SizedBox(height: AppSpacing.s20),
                AppButton(
                  label: _saving ? 'جارٍ الحفظ...' : 'حفظ التفضيلات',
                  icon: Icons.check_rounded,
                  loading: _saving,
                  onPressed: _saving ? null : _save,
                  expand: true,
                ),
                const SizedBox(height: AppSpacing.s20),
                const _DevicePushPreferences(),
              ],
            );
          },
        ),
      ),
    );
  }

  void _change(NotificationPreferences value) {
    setState(() => _draft = value);
  }

  Future<void> _save() async {
    final draft = _draft;
    if (draft == null || _saving) return;
    setState(() => _saving = true);
    try {
      final saved = await ref
          .read(notificationPreferenceRepositoryProvider)
          .update(draft.toApi());
      if (!mounted) return;
      setState(() => _draft = saved);
      ref.invalidate(notificationPreferencesProvider);
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: AppText('تم حفظ تفضيلات الإشعارات.')),
      );
    } catch (error) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(friendlyApiError(error))),
      );
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }
}

class _DevicePushPreferences extends ConsumerStatefulWidget {
  const _DevicePushPreferences();

  @override
  ConsumerState<_DevicePushPreferences> createState() =>
      _DevicePushPreferencesState();
}

class _DevicePushPreferencesState extends ConsumerState<_DevicePushPreferences> {
  bool _busy = false;
  String? _message;

  Future<void> _change(bool enabled) async {
    if (_busy) return;
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    setState(() { _busy = true; _message = null; });
    String message;
    try {
      final repository = ref.read(pushRegistrationRepositoryProvider);
      if (enabled) {
        final registered = await repository.requestAndRegister();
        message = registered
            ? 'تم تفعيل إشعارات هذا الجهاز.'
            : 'لم يتم تفعيل إشعارات الجهاز. يمكنك المحاولة مجددًا بعد السماح بالإشعارات.';
      } else {
        await repository.disable();
        message = 'تم إيقاف إشعارات هذا الجهاز.';
      }
    } catch (_) {
      message = 'تعذر تحديث إشعارات الجهاز. حاول مجددًا.';
    }
    if (!mounted) return;
    setState(() {
      _busy = false;
      if (epoch == Stage6SecureSessionStore.instance.sessionEpoch) {
        _message = message;
      }
    });
  }

  @override
  Widget build(BuildContext context) {
    // This delivery authorizes Android only; other platform UIs stay unchanged.
    if (kIsWeb || defaultTargetPlatform != TargetPlatform.android) {
      return const SizedBox.shrink();
    }
    return ref.watch(pushCapabilityProvider).when(
    loading: () => const SizedBox.shrink(),
    error: (_, __) => const SizedBox.shrink(),
    data: (configured) => !configured ? const SizedBox.shrink() : AppSurface(
      padding: const EdgeInsets.all(AppSpacing.s12),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        AppText('إشعارات هذا الجهاز', style: Theme.of(context).textTheme.titleMedium),
        const SizedBox(height: AppSpacing.s10),
        const AppText('تفعيل الإشعارات اختياري ويرتبط بحسابك على هذا الجهاز فقط.'),
        const SizedBox(height: AppSpacing.s10),
        AppButton(
          label: 'تفعيل إشعارات هذا الجهاز',
          icon: Icons.notifications_active_outlined,
          onPressed: _busy ? null : () => _change(true),
          expand: true,
        ),
        const SizedBox(height: AppSpacing.s10),
        AppButton(
          label: 'إيقاف إشعارات هذا الجهاز',
          icon: Icons.notifications_off_outlined,
          onPressed: _busy ? null : () => _change(false),
          expand: true,
        ),
        if (_busy) const LinearProgressIndicator(),
        if (_message != null) ...[
          const SizedBox(height: AppSpacing.s10),
          Text(_message!, key: const ValueKey('device-push-result')),
        ],
      ]),
    ),
  );
  }
}

class _PreferenceCard extends StatelessWidget {
  const _PreferenceCard({
    required this.icon,
    required this.title,
    required this.subtitle,
    required this.value,
    required this.onChanged,
  });

  final IconData icon;
  final String title;
  final String subtitle;
  final bool value;
  final ValueChanged<bool>? onChanged;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return AppSurface(
      padding: const EdgeInsetsDirectional.symmetric(
        horizontal: AppSpacing.s12,
        vertical: AppSpacing.s8,
      ),
      child: SwitchListTile.adaptive(
        contentPadding: EdgeInsets.zero,
        value: value,
        onChanged: onChanged,
        secondary: Container(
          width: 42,
          height: 42,
          decoration: BoxDecoration(
            color: value ? scheme.primaryContainer : scheme.surfaceContainer,
            borderRadius: BorderRadius.circular(AppRadii.control),
          ),
          child: EbrokerIcon(
            icon,
            color: value ? scheme.primary : scheme.onSurfaceVariant,
          ),
        ),
        title: Text(
          title,
          style: Theme.of(context).textTheme.titleMedium?.copyWith(
                fontWeight: FontWeight.w700,
              ),
        ),
        subtitle: Text(subtitle),
      ),
    );
  }
}

class _PreferenceSkeleton extends StatelessWidget {
  const _PreferenceSkeleton();

  @override
  Widget build(BuildContext context) {
    return ListView.separated(
      padding: const EdgeInsetsDirectional.all(AppLayout.compactPageGutter),
      itemCount: 4,
      separatorBuilder: (_, __) => const SizedBox(height: AppSpacing.s10),
      itemBuilder: (_, __) => const AppSkeleton(
        height: 88,
        radius: AppRadii.card,
      ),
    );
  }
}
