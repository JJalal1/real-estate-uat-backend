import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'acceptance_network_image.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../theme/app_theme.dart';
import '../theme/ebroker_design.dart';
import 'ebroker_widgets.dart';
import 'ebroker_add_listing_button.dart';
import 'ebroker_property_card.dart';
import '../formatters/money.dart';
import '../network/adaptive_image_policy.dart';
import '../network/api_client.dart';
import '../../features/properties/presentation/adaptive_property_photo.dart';
import 'viewport_media.dart';
export '../formatters/money.dart';

export 'app_select_field.dart';

enum AppButtonStyle { filled, tonal, outlined, text }

enum AppStatusTone { success, warning, info, neutral, error }

class AppButton extends StatelessWidget {
  const AppButton({required this.label, required this.onPressed, this.icon,
    this.style = AppButtonStyle.filled, this.expand = false, this.loading = false, super.key});
  final String label;
  final VoidCallback? onPressed;
  final IconData? icon;
  final AppButtonStyle style;
  final bool expand;
  final bool loading;
  @override
  Widget build(BuildContext context) {
    if (style == AppButtonStyle.text) return TextButton(onPressed: loading ? null : onPressed, child: Text(label));
    return EbrokerButton(onPressed: onPressed, expand: expand, loading: loading,
      outlined: style == AppButtonStyle.outlined, tonal: style == AppButtonStyle.tonal,
      icon: icon == null ? null : EbrokerIcon(icon), child: Text(context.uiText(label), textAlign: TextAlign.center));
  }
}

class AppIconButton extends StatelessWidget {
  const AppIconButton({
    required this.icon,
    required this.tooltip,
    required this.onPressed,
    this.selected = false,
    this.iconColor,
    super.key,
  });

  final IconData icon;
  final String tooltip;
  final VoidCallback? onPressed;
  final bool selected;
  final Color? iconColor;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Tooltip(
      message: context.uiText(tooltip),
      child: Semantics(
        button: true,
        label: context.uiText(tooltip),
        selected: selected,
        child: SizedBox.square(
          dimension: AppSizes.touchTarget,
          child: IconButton(
            onPressed: onPressed,
            icon: EbrokerIcon(icon, color: iconColor),
            style: IconButton.styleFrom(
              backgroundColor: selected ? scheme.primaryContainer : null,
              foregroundColor: selected ? scheme.onPrimaryContainer : null,
            ),
          ),
        ),
      ),
    );
  }
}

class AppTextField extends StatelessWidget {
  const AppTextField({
    this.controller,
    this.label,
    this.hint,
    this.helperText,
    this.prefixIcon,
    this.suffixIcon,
    this.onSuffixPressed,
    this.onChanged,
    this.onSubmitted,
    this.keyboardType,
    this.textInputAction,
    this.inputFormatters,
    this.enabled = true,
    this.maxLines = 1,
    super.key,
  });

  final TextEditingController? controller;
  final String? label;
  final String? hint;
  final String? helperText;
  final IconData? prefixIcon;
  final IconData? suffixIcon;
  final VoidCallback? onSuffixPressed;
  final ValueChanged<String>? onChanged;
  final ValueChanged<String>? onSubmitted;
  final TextInputType? keyboardType;
  final TextInputAction? textInputAction;
  final List<TextInputFormatter>? inputFormatters;
  final bool enabled;
  final int maxLines;

  @override
  Widget build(BuildContext context) {
    return ConstrainedBox(
      constraints: const BoxConstraints(minHeight: AppSizes.fieldMinHeight),
      child: TextField(
        controller: controller,
        onChanged: onChanged,
        onSubmitted: onSubmitted,
        keyboardType: keyboardType,
        textInputAction: textInputAction,
        inputFormatters: inputFormatters,
        enabled: enabled,
        maxLines: maxLines,
        decoration: (InputDecoration(
          labelText: label == null ? null : context.uiText(label!),
          hintText: hint == null ? null : context.uiText(hint!),
          helperText: helperText == null ? null : context.uiText(helperText!),
          helperMaxLines: 4,
          prefixIcon: prefixIcon == null ? null : EbrokerIcon(prefixIcon),
          suffixIcon: suffixIcon == null
              ? null
              : IconButton(
                  tooltip: onSuffixPressed == null ? null : 'إجراء',
                  onPressed: onSuffixPressed,
                  icon: EbrokerIcon(suffixIcon),
                ),
        )).localized(context),
      ),
    );
  }
}

class AppFilterChip extends StatelessWidget {
  const AppFilterChip({
    required this.label,
    required this.selected,
    required this.onSelected,
    this.icon,
    super.key,
  });

  final String label;
  final bool selected;
  final ValueChanged<bool> onSelected;
  final IconData? icon;

  @override
  Widget build(BuildContext context) {
    return ConstrainedBox(
      constraints: const BoxConstraints(minHeight: AppSizes.touchTarget),
      child: EbrokerFilterChip(
        selected: selected,
        onSelected: onSelected,
        avatar: icon == null ? null : EbrokerIcon(icon, size: 18),
        label: Text(context.uiText(label)),
      ),
    );
  }
}

class AppSurface extends StatelessWidget {
  const AppSurface({
    required this.child,
    this.padding = const EdgeInsetsDirectional.all(AppLayout.surfacePadding),
    this.onTap,
    this.selected = false,
    super.key,
  });

  final Widget child;
  final EdgeInsetsGeometry padding;
  final VoidCallback? onTap;
  final bool selected;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final decoration = BoxDecoration(
      color: selected ? scheme.primaryContainer : scheme.surface,
      borderRadius: BorderRadius.circular(AppRadii.card),
      boxShadow: [BoxShadow(color: scheme.secondary.withValues(alpha: .035), blurRadius: 18, offset: const Offset(0, 6))],
      border: Border.all(
        color: selected ? scheme.primary : scheme.outlineVariant,
        width: selected ? AppBorderWidths.emphasized : AppBorderWidths.standard,
      ),
    );
    final content = Padding(padding: padding, child: child);
    if (onTap == null) return DecoratedBox(decoration: decoration, child: content);
    return Material(
      color: Colors.transparent,
      child: Ink(
        decoration: decoration,
        child: InkWell(
          borderRadius: BorderRadius.circular(AppRadii.card),
          onTap: onTap,
          child: content,
        ),
      ),
    );
  }
}

class AppSectionHeader extends StatelessWidget {
  const AppSectionHeader({
    required this.title,
    this.subtitle,
    this.actionLabel,
    this.onAction,
    super.key,
  });

  final String title;
  final String? subtitle;
  final String? actionLabel;
  final VoidCallback? onAction;

  @override
  Widget build(BuildContext context) {
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(context.uiText(title), style: Theme.of(context).textTheme.titleLarge),
              if (subtitle != null) ...[
                const SizedBox(height: AppSpacing.s4),
                Text(
                  context.uiText(subtitle!),
                  style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                        color: Theme.of(context).colorScheme.onSurfaceVariant,
                      ),
                ),
              ],
            ],
          ),
        ),
        if (actionLabel != null && onAction != null)
          TextButton(onPressed: onAction, child: Text(context.uiText(actionLabel!))),
      ],
    );
  }
}

class AppListRow extends StatelessWidget {
  const AppListRow({required this.title, this.subtitle, this.leading,
    this.trailing, this.onTap, super.key});
  final String title;
  final String? subtitle;
  final Widget? leading;
  final Widget? trailing;
  final VoidCallback? onTap;
  @override
  Widget build(BuildContext context) => EbrokerProfileTile(title: title,
    subtitle: subtitle, leading: leading, trailing: trailing, onTap: onTap);
}

class AppStatusBadge extends StatelessWidget {
  const AppStatusBadge({
    required this.label,
    this.tone = AppStatusTone.neutral,
    this.icon,
    super.key,
  });

  final String label;
  final AppStatusTone tone;
  final IconData? icon;

  @override
  Widget build(BuildContext context) {
    final colors = _semantic(context, tone);
    return Container(
      constraints: const BoxConstraints(minHeight: AppSizes.badgeMinHeight),
      padding: const EdgeInsetsDirectional.symmetric(
        horizontal: AppSpacing.s12,
        vertical: AppSpacing.s4,
      ),
      decoration: BoxDecoration(
        color: colors.$1,
        borderRadius: BorderRadius.circular(AppRadii.pill),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          if (icon != null) ...[
            EbrokerIcon(icon, size: 16, color: colors.$2),
            const SizedBox(width: AppSpacing.s4),
          ],
          Flexible(
            child: Text(
              context.uiText(label),
              style: Theme.of(context)
                  .textTheme
                  .labelSmall
                  ?.copyWith(color: colors.$2),
            ),
          ),
        ],
      ),
    );
  }
}

class AppInlineMessage extends StatelessWidget {
  const AppInlineMessage({
    required this.message,
    this.title,
    this.tone = AppStatusTone.info,
    this.icon,
    super.key,
  });

  final String message;
  final String? title;
  final AppStatusTone tone;
  final IconData? icon;

  @override
  Widget build(BuildContext context) {
    final colors = _semantic(context, tone);
    return Container(
      width: double.infinity,
      padding: const EdgeInsetsDirectional.all(AppLayout.surfacePadding),
      decoration: BoxDecoration(
        color: colors.$1,
        borderRadius: BorderRadius.circular(AppRadii.control),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          EbrokerIcon(icon ?? _toneIcon(tone), color: colors.$2),
          const SizedBox(width: AppSpacing.s12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                if (title != null) ...[
                  Text(
                    title!,
                    style: Theme.of(context)
                        .textTheme
                        .titleSmall
                        ?.copyWith(color: colors.$2),
                  ),
                  const SizedBox(height: AppSpacing.s4),
                ],
                Text(
                  message,
                  style: Theme.of(context)
                      .textTheme
                      .bodyMedium
                      ?.copyWith(color: colors.$2),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class AppLoadingState extends StatelessWidget {
  const AppLoadingState({this.label = 'جارٍ التحميل...', super.key});

  final String label;

  @override
  Widget build(BuildContext context) {
    final content = Padding(
        padding: const EdgeInsetsDirectional.all(AppSpacing.s24),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const CircularProgressIndicator(),
            const SizedBox(height: AppSpacing.s12),
            Text(context.uiText(label), textAlign: TextAlign.center),
          ],
        ),
      );
    return LayoutBuilder(builder: (context, constraints) => Center(
      child: constraints.hasBoundedHeight ? SingleChildScrollView(child: content) : content));
  }
}

class AppSkeleton extends StatelessWidget {
  const AppSkeleton({this.height = 16, this.width, this.radius = AppRadii.small, super.key});

  final double height;
  final double? width;
  final double radius;

  @override
  Widget build(BuildContext context) {
    final semantic = Theme.of(context).extension<AppSemanticColors>() ?? AppSemanticColors.light;
    return Semantics(
      label: 'جارٍ تحميل المحتوى',
      child: Container(
        width: width,
        height: height,
        decoration: BoxDecoration(
          color: semantic.skeletonBase,
          borderRadius: BorderRadius.circular(radius),
        ),
      ),
    );
  }
}

/// Refresh status stays alongside retained content; retry never hides the list.
class AppRefreshStatus extends StatelessWidget {
  const AppRefreshStatus({this.loading = false, this.error, this.onRetry, super.key});
  final bool loading;
  final String? error;
  final VoidCallback? onRetry;
  @override
  Widget build(BuildContext context) => Semantics(liveRegion: true, child: Column(
    mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      if (loading) const LinearProgressIndicator(semanticsLabel: 'جارٍ تحديث المحتوى'),
      if (error != null) Padding(padding: const EdgeInsets.all(12), child: Column(
        mainAxisSize: MainAxisSize.min, children: [
          Text(error!, textAlign: TextAlign.center),
          TextButton.icon(onPressed: loading ? null : onRetry,
            icon: const Icon(Icons.refresh), label: const AppText('إعادة المحاولة')),
        ])),
    ]));
}

class AppEmptyState extends StatelessWidget {
  const AppEmptyState({
    required this.title,
    required this.message,
    this.icon = Icons.inbox_outlined,
    this.actionLabel,
    this.onAction,
    super.key,
  });

  final String title;
  final String message;
  final IconData icon;
  final String? actionLabel;
  final VoidCallback? onAction;

  @override
  Widget build(BuildContext context) => _CenteredState(
        icon: icon,
        title: title,
        message: message,
        actionLabel: actionLabel,
        onAction: onAction,
      );
}

class AppErrorState extends StatelessWidget {
  const AppErrorState({
    this.title = 'تعذر تحميل المحتوى',
    required this.message,
    this.retryLabel = 'إعادة المحاولة',
    required this.onRetry,
    super.key,
  });

  final String title;
  final String message;
  final String retryLabel;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) => _CenteredState(
        icon: Icons.cloud_off_outlined,
        title: title,
        message: message,
        actionLabel: retryLabel,
        onAction: onRetry,
      );
}

class AppUnavailableState extends StatelessWidget {
  const AppUnavailableState({
    this.title = 'الإعلان غير منشور',
    this.message = 'ربما أُغلق الإعلان أو أُزيل.',
    this.actionLabel,
    this.onAction,
    super.key,
  });

  final String title;
  final String message;
  final String? actionLabel;
  final VoidCallback? onAction;

  @override
  Widget build(BuildContext context) => _CenteredState(
        icon: Icons.visibility_off_outlined,
        title: title,
        message: message,
        actionLabel: actionLabel,
        onAction: onAction,
      );
}

class _CenteredState extends StatelessWidget {
  const _CenteredState({
    required this.icon,
    required this.title,
    required this.message,
    this.actionLabel,
    this.onAction,
  });

  final IconData icon;
  final String title;
  final String message;
  final String? actionLabel;
  final VoidCallback? onAction;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final content = ConstrainedBox(
        constraints: const BoxConstraints(maxWidth: 420),
        child: Padding(
          padding: const EdgeInsetsDirectional.all(AppSpacing.s24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              EbrokerImage(icon == Icons.error_outline || icon == Icons.cloud_off_outlined
                ? 'MultiColorSvg/something_went_wrong' : 'MultiColorSvg/no_data_found_illustrator', size: 240.rs(context)),
              const SizedBox(height: AppSpacing.s12),
              EbrokerText.ui(title, size: 22, color: scheme.primary, align: TextAlign.center),
              const SizedBox(height: AppSpacing.s8),
              EbrokerText.ui(message, size: 16, color: scheme.onSurface, align: TextAlign.center),
              if (actionLabel != null && onAction != null) ...[
                const SizedBox(height: AppSpacing.s20),
                AppButton(
                  label: actionLabel!,
                  onPressed: onAction,
                  expand: true,
                ),
              ],
            ],
          ),
        ),
    );
    return LayoutBuilder(builder: (context, constraints) => Center(
      child: constraints.hasBoundedHeight ? SingleChildScrollView(child: content) : content));
  }
}

class AppAppBar extends StatelessWidget implements PreferredSizeWidget {
  const AppAppBar({
    required this.title,
    this.actions = const <Widget>[],
    this.leading,
    this.centerTitle = false,
    super.key,
  });

  final String title;
  final List<Widget> actions;
  final Widget? leading;
  final bool centerTitle;

  @override
  Size get preferredSize => const Size.fromHeight(AppSizes.appBarMinHeight);

  @override
  Widget build(BuildContext context) {
    return AppBar(
      toolbarHeight: AppSizes.appBarMinHeight,
      title: Text(context.uiText(title), style: AppTypography.screenTitle, maxLines: 1, overflow: TextOverflow.ellipsis),
      titleSpacing: leading == null ? 16 : 0,
      actions: actions,
      leading: leading,
      centerTitle: centerTitle,
    );
  }
}

class AppNavDestination {
  const AppNavDestination({required this.label, required this.icon, this.decorateIcon,
    this.unreadCount = 0, this.unreadNoun = 'رسالة غير مقروءة'});

  final String label;
  final IconData icon;
  final Widget Function(Widget icon)? decorateIcon;
  final int unreadCount;
  final String unreadNoun;
}

class AppNavigationBar extends StatelessWidget {
  const AppNavigationBar({required this.destinations, required this.selectedIndex,
    required this.onSelected, this.onCreate, this.createExpanded = false, super.key});
  final List<AppNavDestination> destinations;
  final int selectedIndex;
  final ValueChanged<int> onSelected;
  final VoidCallback? onCreate;
  final bool createExpanded;

  Widget _icon(BuildContext context, AppNavDestination item, bool active, Color color, double size) {
    final icon = item.icon;
    // The owner-selected1090 symbols for these three destinations.
    if (const ['عملي', 'العملاء', 'حسابي'].contains(item.label)) {
      return Container(padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 5),
        decoration: BoxDecoration(color: active ? Theme.of(context).colorScheme.primaryContainer : Colors.transparent,
          borderRadius: BorderRadius.circular(16)), child: Icon(icon, size: 23, color: color));
    }
    String? asset;
    if ([Icons.home_work_outlined, Icons.home_outlined, Icons.home, Icons.travel_explore_outlined].contains(icon)) {
      asset = active ? 'home_active' : 'home';
    } else if ([Icons.person_outline, Icons.account_circle_outlined, Icons.person].contains(icon)) {
      asset = active ? 'profile_active' : 'profile_outlined';
    } else if ([Icons.chat_bubble_outline, Icons.chat_outlined, Icons.people_outline].contains(icon)) {
      asset = active ? 'chat_active' : 'chat';
    } else if ([Icons.inventory_2_outlined, Icons.work_outline, Icons.apartment_outlined].contains(icon)) {
      asset = active ? 'properties_active' : 'properties';
    }
    return asset == null
        ? EbrokerIcon(icon, size: size, color: color)
        : EbrokerImage(asset, size: size, color: color);
  }

  @override
  Widget build(BuildContext context) {
    final largeText = MediaQuery.textScalerOf(context).scale(12) > 18;
    final duration = MediaQuery.disableAnimationsOf(context)
        ? Duration.zero : const Duration(milliseconds: 200);
    final items = <Widget>[];
    for (var index = 0; index < destinations.length; index++) {
      if (onCreate != null && index == 2) {
        items.add(Transform.translate(
          offset: Offset(0, -30.rh(context)),
          child: EbrokerAddListingButton(isOpen: createExpanded, onPressed: onCreate!),
        ));
      }
      final item = destinations[index], active = index == selectedIndex;
      final color = active ? Theme.of(context).colorScheme.primary : Theme.of(context).colorScheme.onSurfaceVariant;
      final icon = _icon(context, item, active, color, 24.rw(context));
      final semanticsLabel = item.unreadCount > 0
          ? '${context.uiText(item.label)}, ${AqariLocalizations.of(context).isEnglish ? item.unreadCount : arabicDigits(item.unreadCount.toString())} ${context.uiText(item.unreadNoun)}'
          : context.uiText(item.label);
      items.add(Expanded(
        child: Semantics(button: true, selected: active, label: semanticsLabel, excludeSemantics: true,
          child: Tooltip(message: context.uiText(item.label), child: GestureDetector(
            behavior: HitTestBehavior.opaque,
            onTap: () => onSelected(index),
            child: Padding(padding: EdgeInsets.all(4.rh(context)),
              child: Column(mainAxisAlignment: MainAxisAlignment.center, children: [
                AnimatedScale(scale: active && !const ['عملي', 'العملاء', 'حسابي'].contains(item.label) ? 1.3 : 1, duration: duration,
                  child: item.decorateIcon?.call(icon) ?? icon),
                if (!largeText) ...[
                  SizedBox(height: 4.rh(context)),
                  EbrokerText.ui(item.label, size: 12, color: color, maxLines: 1, align: TextAlign.center),
                ],
              ]),
            ),
          )),
        ),
      ));
    }
    // main_activity.dart: original 76-high white bar, scaled SVG destinations
    // and the 56-high add button lifted 30 above the bar. No extra FAB label.
    return Container(
      decoration: BoxDecoration(color: Theme.of(context).colorScheme.surface, boxShadow: [
        BoxShadow(color: Theme.of(context).colorScheme.shadow.withValues(alpha: .15),
          offset: const Offset(0, -1), blurRadius: 5),
      ]),
      child: SafeArea(top: false, child: Column(mainAxisSize: MainAxisSize.min, children: [
        SizedBox(height: 76.rh(context), child: Row(children: items)),
        if (largeText) Padding(padding: const EdgeInsets.fromLTRB(12, 0, 12, 8),
          child: ExcludeSemantics(child: Text(destinations[selectedIndex].label,
            style: TextStyle(color: Theme.of(context).colorScheme.primary), textAlign: TextAlign.center))),
      ])),
    );
  }
}

abstract final class AppBottomSheet {
  static Future<T?> show<T>(
    BuildContext context, {
    required WidgetBuilder builder,
    bool isScrollControlled = true,
  }) {
    return showModalBottomSheet<T>(
      context: context,
      isScrollControlled: isScrollControlled,
      useSafeArea: true,
      backgroundColor: Theme.of(context).colorScheme.surface,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(AppRadii.modal)),
      ),
      builder: builder,
    );
  }
}

abstract final class AppDialog {
  static Future<T?> show<T>(
    BuildContext context, {
    required String title,
    required Widget content,
    required List<Widget> actions,
  }) {
    return showDialog<T>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(context.uiText(title)),
        content: content,
        actions: actions,
      ),
    );
  }
}

class AppPropertyFact {
  const AppPropertyFact({required this.icon, required this.label});

  final IconData icon;
  final String label;
}

class AppPropertyMedia extends ConsumerWidget {
  const AppPropertyMedia({
    this.imageUrl,
    this.height = 190,
    this.badge,
    this.overlay,
    this.cacheWidth,
    this.propertyType,
    this.authenticated = false,
    super.key,
  });

  final String? imageUrl;
  final double height;
  final Widget? badge;
  final Widget? overlay;
  final int? cacheWidth;
  final String? propertyType;
  final bool authenticated;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final url = imageUrl;
    final apiBase = url != null && url.isNotEmpty
        ? Uri.parse(ref.watch(dioProvider).options.baseUrl)
        : null;
    return SizedBox(
      height: height,
      width: double.infinity,
      child: Stack(
        fit: StackFit.expand,
        children: [
          if (url == null || url.isEmpty)
            EbrokerPropertyPlaceholder(type: propertyType)
          else if (AdaptiveImagePolicy.supportsVariants(url, apiBase: apiBase))
            AdaptivePropertyPhoto(url: url, authenticated: authenticated)
          else
            ViewportMedia(builder: (_) => acceptanceNetworkImage(
              url,
              cacheWidth: cacheWidth,
              fit: BoxFit.cover,
              errorBuilder: (_, __, ___) => EbrokerPropertyPlaceholder(type: propertyType, failed: true),
              loadingBuilder: (context, child, progress) {
                if (progress == null) return child;
                return const AppSkeleton(height: 190, radius: 0);
              },
            )),
          if (badge != null)
            PositionedDirectional(top: AppSpacing.s12, start: AppSpacing.s12, child: badge!),
          if (overlay != null)
            PositionedDirectional(top: AppSpacing.s8, end: AppSpacing.s8, child: overlay!),
        ],
      ),
    );
  }
}

class AppPropertyPrice extends StatelessWidget {
  const AppPropertyPrice({required this.price, required this.currency, this.previousPrice, this.suffix, this.compact = false, super.key});
  final String price, currency;
  final double? previousPrice;
  final String? suffix;
  final bool compact;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final supporting = AppTypography.propertySecondary.copyWith(
      color: scheme.onSurface,
    );
    final current = Text.rich(
      TextSpan(children: [
        TextSpan(text: formatMoneyAmount(price, englishDigits: AqariLocalizations.of(context).isEnglish), style: AppTypography.propertyPrice.copyWith(color: scheme.primary)),
        TextSpan(text: ' ${context.uiText(currencyLabel(currency))}', style: supporting),
        if (suffix != null) TextSpan(text: ' ${context.uiText(suffix!)}', style: supporting),
      ]),
      maxLines: compact ? 1 : null,
      overflow: compact ? TextOverflow.ellipsis : TextOverflow.clip,
    );
    final previous = previousPrice;
    final amount = double.tryParse(formatMoneyAmount(price, englishDigits: true).replaceAll(',', ''));
    if (previous == null || amount == null || previous <= amount) {
      return current;
    }
    return Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Wrap(
          spacing: 4,
          crossAxisAlignment: WrapCrossAlignment.center,
          children: [
            CustomPaint(
              key: const ValueKey('listing-previous-price'),
              foregroundPainter: _PreviousPriceStrike(scheme.primary),
              child: Text(
                formatMoneyAmount(previous,
                    englishDigits: AqariLocalizations.of(context).isEnglish),
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: supporting.copyWith(color: scheme.onSurfaceVariant),
              ),
            ),
            Text(
              context.uiText(currencyLabel(currency)),
              style: supporting.copyWith(color: scheme.onSurfaceVariant),
            ),
          ],
        ),
        current,
      ],
    );
  }
}

class _PreviousPriceStrike extends CustomPainter {
  const _PreviousPriceStrike(this.color);

  final Color color;

  @override
  void paint(Canvas canvas, Size size) {
    final center = size.height * .52;
    final rise = (size.width * .035).clamp(0.0, size.height * .20).toDouble();
    canvas.drawLine(
      Offset(0, center + rise),
      Offset(size.width, center - rise),
      Paint()
        ..color = color
        ..strokeWidth = 1.15
        ..strokeCap = StrokeCap.round,
    );
  }

  @override
  bool shouldRepaint(_PreviousPriceStrike oldDelegate) =>
      oldDelegate.color != color;
}

class AppPropertyFacts extends StatelessWidget {
  const AppPropertyFacts({required this.facts, super.key});
  final List<AppPropertyFact> facts;
  @override
  Widget build(BuildContext context) => Wrap(spacing: 7, runSpacing: 7, children: [for (final fact in facts)
    Container(padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 6),
      decoration: BoxDecoration(color: Theme.of(context).colorScheme.surfaceContainerLow, borderRadius: BorderRadius.circular(10)),
      child: Row(mainAxisSize: MainAxisSize.min, children: [Icon(fact.icon, size: 16, color: Theme.of(context).colorScheme.onSurfaceVariant),
        const SizedBox(width: 5), Flexible(child: Text(context.uiText(fact.label), style: Theme.of(context).textTheme.bodySmall?.copyWith(fontSize: 11)))])),
  ]);
}

class AppPropertyCard extends StatelessWidget {
  const AppPropertyCard({
    required this.title,
    required this.price,
    required this.currency,
    required this.onTap,
    this.imageUrl,
    this.imageUrls = const [],
    this.isSpotlight = false,
    this.location,
    this.facts = const <AppPropertyFact>[],
    this.purposeLabel,
    this.categoryLabel = 'عقار',
    this.unavailable = false,
    this.trailing,
    this.action,
    this.priceSuffix,
    this.supportingText = const [],
    this.horizontal = false,
    super.key,
  });

  final String title;
  final String price;
  final String currency;
  final VoidCallback onTap;
  final String? imageUrl;
  final List<String> imageUrls;
  final bool isSpotlight;
  final String? location;
  final List<AppPropertyFact> facts;
  final String? purposeLabel;
  final String categoryLabel;
  final bool unavailable;
  final Widget? trailing;
  final Widget? action;
  final String? priceSuffix;
  final List<String> supportingText;
  final bool horizontal;

  @override
  Widget build(BuildContext context) => EbrokerPropertyHorizontalCard(title: title, price: price, currency: currency,
    onTap: onTap, imageUrl: imageUrl, imageUrls: imageUrls, isSpotlight: isSpotlight, location: location,
    purposeLabel: purposeLabel, categoryLabel: categoryLabel, facts: facts, trailing: trailing, action: action,
    unavailable: unavailable, imageFirst: !horizontal, priceSuffix: priceSuffix, supportingText: supportingText);
}

(Color, Color) _semantic(BuildContext context, AppStatusTone tone) {
  final theme = Theme.of(context);
  final semantic = theme.extension<AppSemanticColors>() ?? AppSemanticColors.light;
  return switch (tone) {
    AppStatusTone.success => (semantic.successContainer, semantic.onSuccessContainer),
    AppStatusTone.warning => (semantic.warningContainer, semantic.onWarningContainer),
    AppStatusTone.info => (semantic.infoContainer, semantic.onInfoContainer),
    AppStatusTone.neutral => (semantic.neutralContainer, semantic.onNeutralContainer),
    AppStatusTone.error => (theme.colorScheme.errorContainer, theme.colorScheme.onErrorContainer),
  };
}

IconData _toneIcon(AppStatusTone tone) => switch (tone) {
      AppStatusTone.success => Icons.check_circle_outline,
      AppStatusTone.warning => Icons.warning_amber_outlined,
      AppStatusTone.info => Icons.info_outline,
      AppStatusTone.neutral => Icons.info_outline,
      AppStatusTone.error => Icons.error_outline,
    };
