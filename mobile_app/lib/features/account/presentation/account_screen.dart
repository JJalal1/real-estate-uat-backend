import 'dart:async';
import '../../../core/widgets/acceptance_network_image.dart';
import 'package:flutter/material.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/theme/theme_controller.dart';
import '../../../core/localization/app_language.dart';
import '../../../core/localization/app_localizations.dart';
import '../../../core/firebase/firebase_acceptance_controls.dart';
import '../../../core/firebase/firebase_signals.dart';
import '../../../core/network/private_acceptance.dart';
import '../../../core/widgets/app_components.dart';
import '../../../core/widgets/public_policy_links.dart';
import '../../financial/presentation/financial_account_screen.dart';
import '../../messages/data/unread_inbox_repository.dart';
import '../../messages/presentation/notification_preferences_screen.dart';
import '../../properties/presentation/favorites_screen.dart';
import '../data/auth_controller.dart';
import '../domain/auth_user.dart';
import '../../../core/branding/aqer_brand.dart';
import '../../broker/data/broker_repository.dart';

class AccountScreen extends ConsumerWidget {
  const AccountScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final auth = ref.watch(authControllerProvider);

    return AppDirectionality(
      child: Scaffold(
        body: auth.when(
          loading: () => const AqerAccountLoading(),
          error: (_, __) => AppErrorState(
            message: 'تعذر تحميل بيانات الحساب.',
            onRetry: () => ref.read(authControllerProvider.notifier).refresh(),
          ),
          data: (user) {
            final googleAccess = privateGoogleEnabled && user == null
                ? ref.watch(privateAcceptanceProvider)
                : null;
            final administrativeRole = user != null &&
                (user.isPlatformOwner ||
                    user.roles.contains('super_admin') ||
                    user.roles.contains('support_agent'));
            final hasBrokerTab = user != null &&
                user.isBroker && user.hasMarketplaceProfessionalProfile;
            final supportWorkspace = administrativeRole;
            final supportUnread = user != null && !supportWorkspace
                ? ref.watch(supportUnreadCountProvider)
                : 0;
            final appearance = _AccountRow(
              'المظهر',
              Icons.contrast_outlined,
              () => showModalBottomSheet<void>(
                context: context,
                builder: (_) => const _ThemeModeSheet(),
              ),
              subtitle: _themeModeLabel(ref.watch(appThemeModeProvider)),
            );
            final language = _AccountRow('اللغة', Icons.language, () => showModalBottomSheet<void>(
              context: context, builder: (_) => const _LanguageSheet()),
              key: const ValueKey('app-language-preference'),
              subtitle: ref.watch(appLanguageProvider).label);
            return SafeArea(bottom: false, child: CustomScrollView(slivers: [
              SliverPersistentHeader(pinned: true, delegate: _AccountHeaderDelegate(user: user, scale: MediaQuery.textScalerOf(context).scale(14) / 14)),
              SliverPadding(padding: const EdgeInsetsDirectional.fromSTEB(AppLayout.compactPageGutter, 12, AppLayout.compactPageGutter, AppSpacing.s32),
                sliver: SliverList.list(children: [
                if (!supportWorkspace) ...[
                const AppSectionHeader(title: 'تصفّح العقارات'),
                const SizedBox(height: AppSpacing.s8),
                _AccountGroup(key: const ValueKey('account-preferences-group'), rows: [
                  _AccountRow('البحث الذكي', Icons.auto_awesome_outlined,
                    () => context.push('/smart-search'),
                    key: const ValueKey('account-smart-search'),
                    subtitle: 'ابحث بالنص أو الصوت وعدّل شروطك بسهولة'),
                  if (!administrativeRole)
                    _AccountRow('المفضلة', Icons.favorite_border, () {
                      if (user == null) {
                        context.push('/favorites');
                      } else {
                        Navigator.of(context).push<void>(MaterialPageRoute<void>(
                          builder: (_) => const FavoritesScreen(),
                        ));
                      }
                    }),
                  _AccountRow('شوهد مؤخرًا', Icons.history_outlined,
                    () => context.push('/recent'), subtitle: 'سجل محلي على هذا الجهاز فقط'),
                  if (user == null) ...[appearance, language],
                ]),
                const SizedBox(height: AppSpacing.s12),
                ],
                if (user == null) ...[
                  AppButton(
                    label: 'تسجيل الدخول أو إنشاء حساب',
                    icon: Icons.login,
                    onPressed: () => context.push('/auth'),
                    expand: true,
                  ),
                ] else ...[
                  if (user.temporaryAccountSuspensionId != null) ...[
                    const AppInlineMessage(
                      title: 'حسابك موقوف مؤقتًا',
                      message: 'اطّلع على سبب الإيقاف ومدته من الإشعارات.',
                      tone: AppStatusTone.warning,
                      icon: Icons.shield_outlined,
                    ),
                    TextButton(
                      onPressed: () => context.push(user.hasAutomaticSuspension
                          ? '/support/moderation/${user.temporaryAccountSuspensionId}'
                          : '/notifications'),
                      child: const AppText('عرض إشعار الإيقاف'),
                    ),
                    const SizedBox(height: AppSpacing.s12),
                  ] else if (user.needsContactVerification) ...[
                    const AppInlineMessage(
                      title: 'الحساب يحتاج التحقق',
                      message: 'أكمل التحقق من البريد أو واتساب لتفعيل الحساب.',
                      tone: AppStatusTone.warning,
                    ),
                    const SizedBox(height: AppSpacing.s12),
                  ],
                  if (user.needsProfileCompletion) ...[
                    AppSurface(
                      onTap: () => context.push('/complete-profile'),
                      child: const AppListRow(
                        title: 'أكمل الاسم الرباعي',
                        subtitle: 'أكمل بيانات الحساب الأساسية.',
                        leading: EbrokerIcon(Icons.edit_outlined),
                      ),
                    ),
                    const SizedBox(height: AppSpacing.s12),
                  ],
                  const AppSectionHeader(title: 'الحساب والتفضيلات'),
                  const SizedBox(height: AppSpacing.s8),
                  _AccountGroup(
                    key: const ValueKey('account-profile-group'),
                    rows: [
                      _AccountRow(
                        'الملف الشخصي',
                        Icons.manage_accounts_outlined,
                        () => context.push('/profile'),
                      ),
                      _AccountRow(
                        'الأمان والخصوصية',
                        Icons.security_outlined,
                        () => context.push('/account-safety'),
                      ),
                      if (!supportWorkspace) _AccountRow(
                        'تفضيلات الإشعارات',
                        Icons.tune_rounded,
                        () => Navigator.of(context).push<void>(
                          MaterialPageRoute<void>(builder: (_) => const NotificationPreferencesScreen()),
                        ),
                      ),
                      appearance,
                      language,
                      if (supportWorkspace)
                        _AccountRow('إشعارات العمل', Icons.notifications_outlined,
                          () => context.push('/notifications?work=1'))
                      else if (administrativeRole)
                        _AccountRow('الإشعارات', Icons.notifications_outlined,
                          () => context.push('/notifications')),
                    ],
                  ),
                  if (!supportWorkspace) ...[
                  const SizedBox(height: AppSpacing.s12),
                  const AppSectionHeader(title: 'الخدمات والدعم'),
                  const SizedBox(height: AppSpacing.s8),
                  _AccountGroup(
                    key: const ValueKey('account-payments-support-group'),
                    rows: [
                      _AccountRow(
                        'مدفوعاتي',
                        Icons.payments_outlined,
                        () => user.hasAutomaticSuspension
                            ? context.push('/finance/platform-dues')
                            : Navigator.of(context).push<void>(
                          MaterialPageRoute<void>(
                            builder: (_) => FinancialAccountScreen(
                              showAccountSummary: false,
                              showDuesEntry: !administrativeRole && user.isActive,
                            ),
                          ),
                        ),
                      ),
                      if (!administrativeRole)
                        _AccountRow(
                          'المساعدة والدعم',
                          Icons.help_outline,
                          () => context.push('/support'),
                          subtitle: supportUnread > 0
                              ? 'رسائل دعم غير مقروءة ($supportUnread)'
                              : null,
                        ),
                    ],
                  ),
                  ],
                  if (administrativeRole && !supportWorkspace) ...[
                    const SizedBox(height: AppSpacing.s20),
                    AppInlineMessage(
                      title: 'مساحة العمل منفصلة عن الحساب',
                      message: user.isPlatformOwner || user.roles.contains('super_admin')
                          ? 'وظائف الإدارة موجودة في «لوحة الإدارة».'
                          : 'تابع الطلبات من «لوحة الدعم» و«الوارد».',
                      tone: AppStatusTone.info,
                    ),
                  ] else if (!administrativeRole && !hasBrokerTab) ...[
                    if (!user.hasMarketplaceProfessionalProfile) ...[
                      const SizedBox(height: AppSpacing.s20),
                      const AppSectionHeader(title: 'عقاراتي'),
                      const SizedBox(height: AppSpacing.s8),
                      _AccountGroup(rows: [
                        _AccountRow('إعلاناتي', Icons.home_outlined, () => context.push('/my-listings')),
                        _AccountRow('مستحقات المنصة', Icons.account_balance_wallet_outlined, () => context.push('/broker/finance')),
                      ]),
                    ] else ...[
                      const SizedBox(height: AppSpacing.s24),
                      const AppSectionHeader(title: 'إدارة عقاراتي'),
                      const SizedBox(height: AppSpacing.s8),
                      _AccountGroup(
                        rows: [
                          _AccountRow('لوحة العمل', Icons.work_outline, () => context.push('/broker/workspace')),
                          _AccountRow('إدارة العملاء', Icons.people_outline, () => context.push('/broker/customers')),
                          _AccountRow('ملفي العام', Icons.person_outline, () => context.push('/advertisers/${user.id}')),
                          _AccountRow(
                            'عقاراتي',
                            Icons.inventory_2_outlined,
                            () => context.push('/my-listings'),
                          ),
                          _AccountRow(
                            'مستحقات المنصة',
                            Icons.account_balance_wallet_outlined,
                            () => context.push('/broker/finance'),
                          ),
                        ],
                      ),
                    ],
                    const SizedBox(height: AppSpacing.s24),
                    const AppSectionHeader(title: 'نشاطي'),
                    const SizedBox(height: AppSpacing.s8),
                    _AccountGroup(
                      rows: [
                        _AccountRow(
                          'نتائج الصفقات',
                          Icons.check_circle_outline,
                          () => context.push('/broker/activity'),
                        ),
                      ],
                    ),
                  ],
                  const SizedBox(height: AppSpacing.s20),
                  AppButton(
                    label: 'تسجيل الخروج',
                    icon: Icons.logout,
                    style: AppButtonStyle.text,
                    onPressed: () async {
                      await ref.read(authControllerProvider.notifier).logout();
                    },
                  ),
                ],
                if (FirebaseSignals.debugAppCheck || FirebaseSignals.acceptanceSmoke)
                  FirebaseAcceptanceControls(signedIn: user != null),
                if (googleAccess?.usesGoogle == true)
                  TextButton(
                    onPressed: googleAccess!.accountEnded,
                    child: const AppText('تبديل حساب Google للقبول'),
                  ),
                const SizedBox(height: AppSpacing.s12),
                _AccountGroup(rows: [
                  _AccountRow('السياسات والمعلومات القانونية', Icons.policy_outlined,
                    () => PublicPolicyLinks.open(context, '/legal')),
                ]),
                ])),
            ]));
          },
        ),
      ),
    );
  }
}

class _ProfileHeader extends ConsumerWidget {
  const _ProfileHeader({required this.user});

  final AuthUser? user;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final scheme = Theme.of(context).colorScheme;
    final account = user;
    final name = account?.name.trim() ?? '';
    final email = account?.email.trim() ?? '';
    final contact = email.isNotEmpty && !email.toLowerCase().endsWith('@phone.local.invalid')
        ? email
        : account?.phone?.trim() ?? '';
    final photo = account != null && account.canEditPublicProfile
        ? ref.watch(brokerProfileProvider(account.id)).asData?.value.photoUrl
        : null;
    final accountType = account?.marketplaceRoleLabel;
    return Container(
      padding: const EdgeInsetsDirectional.all(12),
      decoration: BoxDecoration(
        color: scheme.surface,
        border: Border.all(color: scheme.outlineVariant, width: 1.5),
        borderRadius: BorderRadius.circular(12),
      ),
      child: Row(
        children: [
          Container(width: 56, height: 56, alignment: Alignment.center,
            decoration: BoxDecoration(color: scheme.primaryContainer, borderRadius: BorderRadius.circular(8)),
            child: photo == null ? EbrokerImage('defaultProfileIcon', size: 40, color: scheme.primary) : ClipRRect(borderRadius: BorderRadius.circular(8), child: acceptanceNetworkImage(photo, width: 56, height: 56, fit: BoxFit.cover, errorBuilder: (_, __, ___) => EbrokerImage('defaultProfileIcon', size: 40, color: scheme.primary)))),
          const SizedBox(width: AppSpacing.s12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  name.isEmpty || name == 'مستخدم جديد' ? context.uiText('مرحباً بك') : name,
                  maxLines: 2, overflow: TextOverflow.ellipsis,
                  style: Theme.of(context).textTheme.titleLarge?.copyWith(fontSize: 16, fontWeight: FontWeight.w700),
                ),
                const SizedBox(height: AppSpacing.s4),
                Text(
                  account == null
                      ? context.uiText('تصفح العقارات بحرية وسجّل الدخول عند الحاجة.')
                      : contact,
                  maxLines: 2, overflow: TextOverflow.ellipsis,
                  style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                        fontSize: 12, color: scheme.onSurfaceVariant,
                      ),
                ),
                if (accountType != null) ...[
                  const SizedBox(height: AppSpacing.s4),
                  DecoratedBox(
                    key: const ValueKey('account-type-badge'),
                    decoration: BoxDecoration(
                      color: scheme.primaryContainer,
                      borderRadius: BorderRadius.circular(AppRadii.pill),
                    ),
                    child: Padding(
                      padding: const EdgeInsetsDirectional.symmetric(horizontal: 10, vertical: 4),
                      child: Text(
                        accountType,
                        maxLines: 2,
                        overflow: TextOverflow.ellipsis,
                        style: Theme.of(context).textTheme.labelSmall?.copyWith(color: scheme.onPrimaryContainer),
                      ),
                    ),
                  ),
                ],
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _AccountHeaderDelegate extends SliverPersistentHeaderDelegate {
  _AccountHeaderDelegate({required this.user, required this.scale});
  final AuthUser? user;
  final double scale;
  double get cardHeight {
    final extraScale = (scale - 1).clamp(0, 2).toDouble();
    return user?.marketplaceRoleLabel == null
        ? 140 + extraScale * 72
        : 164 + extraScale * 92;
  }
  @override
  double get minExtent => cardHeight;
  @override
  double get maxExtent => 176 + cardHeight - 64;
  @override
  Widget build(BuildContext context, double shrinkOffset, bool overlapsContent) {
    final top = (176 - 64 - shrinkOffset).clamp(0.0, 176.0).toDouble();
    final banner = (176 - shrinkOffset).clamp(0.0, 176.0).toDouble();
    return ColoredBox(color: Theme.of(context).scaffoldBackgroundColor, child: Stack(children: [
      if (banner > 0) Positioned(top: 0, left: 0, right: 0, height: banner, child: ColoredBox(color: Theme.of(context).colorScheme.primary,
        child: const Padding(padding: EdgeInsets.all(20), child: Align(alignment: AlignmentDirectional.topStart, child: AppText('حسابي', style: TextStyle(color: Colors.white, fontSize: 22, fontWeight: FontWeight.w700)))))),
      Positioned(top: top, left: 16, right: 16, height: cardHeight - 16, child: _ProfileHeader(user: user)),
    ]));
  }
  @override
  bool shouldRebuild(covariant _AccountHeaderDelegate old) => old.user != user || old.scale != scale;
}

class _AccountGroup extends StatelessWidget {
  const _AccountGroup({required this.rows, super.key});

  final List<_AccountRow> rows;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final titleColor = theme.brightness == Brightness.light ? Colors.black : scheme.onSurface;
    return DefaultTextStyle.merge(
      style: TextStyle(color: titleColor),
      child: AppSurface(
        padding: EdgeInsets.zero,
        child: Column(
          children: [
            for (var index = 0; index < rows.length; index++) ...[
              AppListRow(
                key: rows[index].key,
                title: context.uiText(rows[index].title),
                subtitle: rows[index].subtitle == null ? null : context.uiText(rows[index].subtitle!),
                leading: EbrokerIcon(rows[index].icon, color: scheme.primary),
                onTap: rows[index].onTap,
              ),
              if (index != rows.length - 1) const SizedBox(height: 4),
            ],
          ],
        ),
      ),
    );
  }
}

String _themeModeLabel(ThemeMode mode) => switch (mode) {
      ThemeMode.light => 'فاتح',
      ThemeMode.dark => 'داكن',
      _ => 'حسب إعداد الجهاز',
    };

class _ThemeModeSheet extends ConsumerWidget {
  const _ThemeModeSheet();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final selected = ref.watch(appThemeModeProvider);
    return SafeArea(
      child: Directionality(
        textDirection: context.uiDirection,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 20),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              AppText('مظهر التطبيق', style: Theme.of(context).textTheme.titleMedium),
              const SizedBox(height: 8),
              for (final entry in const [
                (ThemeMode.system, 'حسب إعداد الجهاز', Icons.brightness_auto_outlined),
                (ThemeMode.light, 'فاتح', Icons.light_mode_outlined),
                (ThemeMode.dark, 'داكن', Icons.dark_mode_outlined),
              ])
                RadioListTile<ThemeMode>(
                  value: entry.$1,
                  groupValue: selected,
                  title: AppText(entry.$2),
                  secondary: Icon(entry.$3),
                  onChanged: (value) async {
                    if (value == null) return;
                    await ref.read(appThemeModeProvider.notifier).setMode(value);
                    if (context.mounted) Navigator.pop(context);
                  },
                ),
            ],
          ),
        ),
      ),
    );
  }
}


class _AccountRow {
  const _AccountRow(this.title, this.icon, this.onTap, {this.subtitle, this.key});

  final String title;
  final IconData icon;
  final VoidCallback onTap;
  final String? subtitle;
  final Key? key;
}


class _LanguageSheet extends ConsumerWidget {
  const _LanguageSheet();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final selected = ref.watch(appLanguageProvider);
    return SafeArea(
      child: Padding(
        padding: const EdgeInsetsDirectional.fromSTEB(16, 10, 16, 20),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            AppText('لغة التطبيق', style: Theme.of(context).textTheme.titleMedium),
            for (final language in AppLanguage.values)
              ListTile(
                key: ValueKey('app-language-${language.code}'),
                title: Text(language.label),
                selected: language == selected,
                trailing: language == selected ? const Icon(Icons.check_circle) : null,
                onTap: () {
                  unawaited(ref.read(appLanguageProvider.notifier).select(language));
                  Navigator.pop(context);
                },
              ),
          ],
        ),
      ),
    );
  }
}
