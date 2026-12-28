import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';

import '../../../core/theme/app_semantic_colors.dart';

Color administrationBackground(BuildContext context) =>
    Theme.of(context).brightness == Brightness.light
        ? const Color(0xFFEEF1FD)
        : Theme.of(context).colorScheme.surfaceContainerLow;

Color administrationAccentSurface(BuildContext context) =>
    Theme.of(context).brightness == Brightness.light
        ? const Color(0xFFDEF4F1)
        : Theme.of(context).colorScheme.primaryContainer;

Color _cardSurface(BuildContext context) =>
    Theme.of(context).brightness == Brightness.light
        ? const Color(0xFFFAFBFE)
        : Theme.of(context).colorScheme.surface;

Color _cardBorder(BuildContext context) =>
    Theme.of(context).brightness == Brightness.light
        ? const Color(0xFFD1DBF5)
        : Theme.of(context).colorScheme.outlineVariant;

Widget? administrationBackButton(BuildContext context) =>
    Navigator.canPop(context) ? const BackButton() : null;

class AdministrationCard extends StatelessWidget {
  const AdministrationCard({required this.child, this.color, super.key});

  final Widget child;
  final Color? color;

  @override
  Widget build(BuildContext context) {
    return Card(
      margin: EdgeInsets.zero,
      elevation: 0,
      color: color ?? _cardSurface(context),
      clipBehavior: Clip.antiAlias,
      shape: RoundedRectangleBorder(
        side: BorderSide(color: _cardBorder(context)),
        borderRadius: BorderRadius.circular(15),
      ),
      child: child,
    );
  }
}

class AdministrationIcon extends StatelessWidget {
  const AdministrationIcon(this.icon, {this.size = 42, super.key});

  final IconData icon;
  final double size;

  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    return Container(
      width: size,
      height: size,
      decoration: BoxDecoration(
        color: administrationAccentSurface(context),
        shape: BoxShape.circle,
      ),
      child: Icon(icon, color: colors.primary, size: size * .58),
    );
  }
}

class AdministrationBadge extends StatelessWidget {
  const AdministrationBadge(this.label, {this.tone, super.key});

  final String label;
  final String? tone;

  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    final semantic = Theme.of(context).extension<AppSemanticColors>() ??
        AppSemanticColors.light;
    final (fill, ink) = switch (tone) {
      'success' => Theme.of(context).brightness == Brightness.light
          ? (const Color(0xFFD0F1E2), const Color(0xFF006644))
          : (semantic.successContainer, semantic.onSuccessContainer),
      'accent' => (
          administrationAccentSurface(context),
          colors.onPrimaryContainer
        ),
      'warning' => (semantic.warningContainer, semantic.onWarningContainer),
      'error' => (colors.errorContainer, colors.onErrorContainer),
      _ => (semantic.neutralContainer, semantic.onNeutralContainer),
    };
    return DecoratedBox(
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(12),
        color: fill,
      ),
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
        child: Text(label,
            style: TextStyle(
                color: ink, fontSize: 12, fontWeight: FontWeight.w700)),
      ),
    );
  }
}

class AdministrationFilter<T> extends StatelessWidget {
  const AdministrationFilter({
    required this.value,
    required this.options,
    required this.onChanged,
    this.icon,
    this.showArrow = true,
    super.key,
  });

  final T value;
  final Map<T, String> options;
  final ValueChanged<T> onChanged;
  final IconData? icon;
  final bool showArrow;

  @override
  Widget build(BuildContext context) => AdministrationCard(
        child: PopupMenuButton<T>(
          initialValue: value,
          tooltip: options[value] ?? '',
          onSelected: onChanged,
          itemBuilder: (_) => [
            for (final item in options.entries)
              PopupMenuItem(value: item.key, child: Text(item.value)),
          ],
          child: ConstrainedBox(
            constraints: const BoxConstraints(minHeight: 46),
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 11, vertical: 8),
              child: Row(
                mainAxisAlignment: showArrow
                    ? MainAxisAlignment.start
                    : MainAxisAlignment.center,
                children: [
                  if (icon != null) ...[
                    Icon(icon,
                        color: Theme.of(context).colorScheme.primary, size: 20),
                    const SizedBox(width: 8),
                  ],
                  Flexible(
                    fit: showArrow ? FlexFit.tight : FlexFit.loose,
                    child: Text(options[value] ?? '',
                        maxLines: 2, overflow: TextOverflow.ellipsis),
                  ),
                  if (showArrow) ...[
                    const SizedBox(width: 4),
                    const Icon(Icons.expand_more, size: 18),
                  ],
                ],
              ),
            ),
          ),
        ),
      );
}

class AdministrationSearch extends StatelessWidget {
  const AdministrationSearch({
    super.key,
    required this.controller,
    required this.hint,
    required this.onSearch,
  });

  final TextEditingController controller;
  final String hint;
  final VoidCallback onSearch;

  @override
  Widget build(BuildContext context) => TextField(
        controller: controller,
        textInputAction: TextInputAction.search,
        onSubmitted: (_) => onSearch(),
        decoration: (InputDecoration(
          hintText: hint,
          filled: true,
          fillColor: _cardSurface(context),
          enabledBorder: OutlineInputBorder(
            borderSide: BorderSide(color: _cardBorder(context)),
            borderRadius: BorderRadius.circular(13),
          ),
          prefixIcon: IconButton(
            onPressed: onSearch,
            tooltip: 'بحث',
            icon: const Icon(Icons.search),
          ),
          suffixIcon: ValueListenableBuilder(
            valueListenable: controller,
            builder: (context, value, _) => value.text.isEmpty
                ? const SizedBox.shrink()
                : IconButton(
                    tooltip: 'مسح البحث',
                    icon: const Icon(Icons.close),
                    onPressed: () {
                      controller.clear();
                      onSearch();
                    },
                  ),
          ),
        )).localized(context),
      );
}

DateTime? administrationAdenTime(DateTime? time) =>
    time?.toUtc().add(const Duration(hours: 3));

String administrationDate(BuildContext context, DateTime time,
    {bool full = false}) {
  final localization = MaterialLocalizations.of(context);
  if (!full) {
    return time.year == administrationAdenTime(DateTime.now())!.year
        ? localization.formatShortMonthDay(time)
        : localization.formatShortDate(time);
  }
  final date = localization.formatShortDate(time);
  return '$date · ${localization.formatTimeOfDay(TimeOfDay.fromDateTime(time))}';
}

String administrationRelativeDate(BuildContext context, DateTime date) {
  final now = administrationAdenTime(DateTime.now())!;
  final today = DateTime.utc(now.year, now.month, now.day);
  final reference = DateTime.utc(date.year, date.month, date.day);
  return switch (today.difference(reference).inDays) {
    0 => 'اليوم',
    1 => 'أمس',
    _ => administrationDate(context, date),
  };
}

const administrationPeriods = {
  'day': 'اليوم',
  '7d': 'آخر ٧ أيام',
  '30d': 'آخر ٣٠ يومًا',
};

const administrationAccountStatuses = {
  'active': 'نشط',
  'pending_verification': 'قيد التحقق',
  'suspended': 'موقوف',
  'banned': 'محظور',
};

String administrationStatusLabel(String status) =>
    administrationAccountStatuses[status] ?? 'حالة غير معروفة';

String? administrationAuditStatus(String status) =>
    administrationAccountStatuses[status] ??
    switch (status) {
      'approved' => 'معتمد',
      'rejected' => 'مرفوض',
      'pending' => 'قيد المراجعة',
      'needs_more_info' => 'بانتظار استكمال البيانات',
      _ => null,
    };

String? administrationRoleLabel(String key) => switch (key) {
      'super_admin' => 'المدير العام',
      'platform_admin' => 'مدير إداري',
      'support_agent' => 'موظف دعم',
      'broker' => 'دلال',
      'registered_user' => 'مستخدم',
      'permissions_manager' => 'مدير الصلاحيات',
      'regions_manager' => 'مسؤول المحافظات',
      'content_moderator' => 'مشرف المحتوى',
      _ => null,
    };

const administrationRestrictionLabels = {
  'publication': 'إيقاف النشر',
  'debt_payment_only': 'إيقاف الحساب حتى السداد',
  'account_temporary': 'إيقاف الحساب مؤقتًا',
  'permanent': 'حظر الحساب',
};

class AdministrationPagination extends StatelessWidget {
  const AdministrationPagination({
    required this.page,
    required this.hasNext,
    required this.onChanged,
    super.key,
  });

  final int page;
  final bool hasNext;
  final ValueChanged<int> onChanged;

  @override
  Widget build(BuildContext context) {
    if (page <= 1 && !hasNext) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsets.only(top: 14),
      child: Wrap(
        alignment: WrapAlignment.center,
        crossAxisAlignment: WrapCrossAlignment.center,
        spacing: 8,
        children: [
          TextButton(
              onPressed: page > 1 ? () => onChanged(page - 1) : null,
              child: const AppText('السابق')),
          Text(MaterialLocalizations.of(context).formatDecimal(page)),
          TextButton(
              onPressed: hasNext ? () => onChanged(page + 1) : null,
              child: const AppText('التالي')),
        ],
      ),
    );
  }
}
