import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';

import '../../../core/theme/app_theme.dart';
import 'smart_search_assistant.dart';

/// Home and My Account open a new assistant journey without copying Home edits.
class HomeAiSearchEntry extends StatelessWidget {
  const HomeAiSearchEntry(
      {this.location = 'صنعاء',
      this.type,
      this.purpose,
      this.wide = false,
      this.professional = false,
      this.onPressed,
      this.homeCopy = false,
      super.key});

  final String location;
  final String? type;
  final String? purpose;
  final bool wide;
  final bool professional;
  final VoidCallback? onPressed;
  final bool homeCopy;

  Future<void> _open(BuildContext context) async {
    if (onPressed case final action?) {
      action();
      return;
    }
    if (ModalRoute.of(context)?.isCurrent == false) return;
    if (!professional && !homeCopy) {
      await context.push<void>('/smart-search');
      return;
    }
    final choice = await showModalBottomSheet<_HomeAssistantAction>(
      context: context,
      builder: (sheetContext) => AppDirectionality(

        child: SafeArea(
          top: false,
          child: SingleChildScrollView(
            padding: const EdgeInsets.symmetric(vertical: 8),
            child: Column(mainAxisSize: MainAxisSize.min, children: [
              ListTile(
                key: const ValueKey('home-assistant-search'),
                leading: const Icon(Icons.search_rounded),
                title: const AppText('بحث ذكي'),
                onTap: () =>
                    Navigator.pop(sheetContext, _HomeAssistantAction.search),
              ),
              ListTile(
                key: const ValueKey('home-assistant-listing'),
                leading: const Icon(Icons.auto_awesome_outlined),
                title: const AppText('تجهيز إعلان'),
                onTap: () =>
                    Navigator.pop(sheetContext, _HomeAssistantAction.listing),
              ),
            ]),
          ),
        ),
      ),
    );
    if (choice == null || !context.mounted) return;
    await context.push<void>(choice == _HomeAssistantAction.search
        ? '/smart-search'
        : '/add-property?assistant=1');
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final color = theme.colorScheme.primary;
    if (wide) {
      return HomeFeatureBanner(
        actionKey: const ValueKey('home-smart-search'),
        title: professional || homeCopy ? 'المساعد الذكي' : 'بحث ذكي',
        description: professional || homeCopy
            ? 'ابحث عن عقار أو جهّز إعلانك'
            : 'صف العقار اللي تبحث عنه بالنص أو الصوت',
        onPressed: () => _open(context),
      );
    }
    return TextButton.icon(
      key: const ValueKey('home-smart-search'),
      onPressed: () => _open(context),
      style: TextButton.styleFrom(
        foregroundColor: color,
        backgroundColor: color.withValues(alpha: .07),
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
      ),
      icon: const SmartSearchRobotIcon(size: 24),
      label: const AppText('بحث ذكي'),
    );
  }
}

enum _HomeAssistantAction { search, listing }

/// The three home entries share the accepted assistant banner's geometry.
/// The illustration slot keeps the existing 368 × 197 aspect ratio.
class HomeFeatureBanner extends StatelessWidget {
  const HomeFeatureBanner({required this.title, required this.description,
    this.onPressed, this.actionKey, this.illustration,
    this.background = const Color(0xFFE0F4F3), super.key});

  final String title, description;
  final VoidCallback? onPressed;
  final Key? actionKey;
  final Widget? illustration;
  final Color background;

  static double heightFor(BuildContext context, double width,
      String title, String description) {
    final theme = Theme.of(context);
    final scaler = MediaQuery.textScalerOf(context);
    final enlarged = scaler.scale(12) > 18;
    final inner = (width - 24).clamp(1.0, double.infinity).toDouble();
    final art = (inner * (enlarged ? .28 : .44)).clamp(0.0, 176.0).toDouble();
    final textWidth = (inner - art - 26).clamp(1.0, double.infinity).toDouble();
    double measure(String value, TextStyle? style, double maxWidth) {
      final painter = TextPainter(text: TextSpan(text: context.uiText(value), style: style),
        textDirection: context.uiDirection, textScaler: scaler,
        locale: Localizations.maybeLocaleOf(context))..layout(maxWidth: maxWidth);
      final height = painter.height;
      painter.dispose();
      return height;
    }
    final titleHeight = measure(title, theme.textTheme.titleMedium
      ?.copyWith(fontWeight: FontWeight.w700), textWidth);
    final descriptionHeight = measure(description, theme.textTheme.bodySmall,
      enlarged ? inner : textWidth);
    final artHeight = art * 197 / 368;
    final textHeight = titleHeight + 2 + descriptionHeight;
    return 12 + (enlarged
      ? (titleHeight > artHeight ? titleHeight : artHeight) + 2 + descriptionHeight
      : (textHeight > artHeight ? textHeight : artHeight));
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final radius = BorderRadius.circular(AppRadii.control);
    const ink = Color(0xFF142E47);
    const accent = Color(0xFF007C86);
    return Directionality(
      textDirection: context.uiDirection,
      child: Material(
        color: background,
        borderRadius: radius,
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          key: actionKey,
          onTap: onPressed,
          borderRadius: radius,
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
            child: LayoutBuilder(builder: (context, constraints) {
              final enlarged = MediaQuery.textScalerOf(context).scale(12) > 18;
              final artWidth = (constraints.maxWidth * (enlarged ? .28 : .44))
                  .clamp(0.0, 176.0).toDouble();
              final heading = AppText(title, style: theme.textTheme.titleMedium
                  ?.copyWith(color: ink, fontWeight: FontWeight.w700));
              final detail = AppText(description, style: theme.textTheme.bodySmall?.copyWith(color: ink));
              final content = Row(children: [
                Expanded(child: enlarged ? heading : Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [heading, const SizedBox(height: 2), detail],
                )),
                const SizedBox(width: 4),
                SizedBox(
                  width: artWidth,
                  height: artWidth * 197 / 368,
                  child: ExcludeSemantics(child: illustration ??
                      Image.asset('assets/brand/home-smart-assistant.webp')),
                ),
                SizedBox(width: 22, child: onPressed == null ? null
                  : const Icon(Icons.chevron_left_rounded, color: accent, size: 22)),
              ]);
              return enlarged ? Column(crossAxisAlignment: CrossAxisAlignment.start,
                children: [content, const SizedBox(height: 2), detail]) : content;
            }),
          ),
        ),
      ),
    );
  }
}
