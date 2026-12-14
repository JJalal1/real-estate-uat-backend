import '../../../core/widgets/acceptance_network_image.dart';
import 'package:flutter/material.dart';

class MessageThreadCard extends StatelessWidget {
  const MessageThreadCard({
    required this.threadId,
    required this.otherUserName,
    this.otherUserId,
    this.avatarUrl,
    required this.lastMessagePreview,
    required this.lastMessageIsMine,
    required this.lastMessageAt,
    required this.unreadCount,
    required this.onTap,
    this.onProfileTap,
    this.leading,
    this.unreadLabel,
    super.key,
  });

  final int threadId;
  final String otherUserName;
  final int? otherUserId;
  final String? avatarUrl;
  final String? lastMessagePreview;
  final bool lastMessageIsMine;
  final DateTime? lastMessageAt;
  final int unreadCount;
  final VoidCallback onTap;
  final VoidCallback? onProfileTap;
  final Widget? leading;
  final String? unreadLabel;

  static final _spaces = RegExp(r'\s+');

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final message = lastMessagePreview?.replaceAll(_spaces, ' ').trim() ?? '';
    final preview =
        lastMessageIsMine && message.isNotEmpty ? 'أنت: $message' : message;
    final lastMessage = lastMessageAt;
    final secondary =
        theme.textTheme.bodySmall?.copyWith(color: scheme.onSurfaceVariant);
    final avatar = leading ??
        MessageParticipantAvatar(
          userId: otherUserId ?? threadId,
          imageUrl: avatarUrl,
          radius: 25,
        );
    final dateLabel = lastMessage == null
        ? null
        : Text(messageDateLabel(lastMessage, now: DateTime.now()),
            style: secondary?.copyWith(fontSize: 11),
            textDirection: TextDirection.ltr);
    final label = unreadLabel;
    return Material(
      color: theme.brightness == Brightness.dark
          ? scheme.surfaceContainerLow
          : scheme.surface,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(18),
        side: BorderSide(color: scheme.outlineVariant),
      ),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: onTap,
        child: Container(
          constraints: const BoxConstraints(minHeight: 76),
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
          child: Row(children: [
            if (onProfileTap case final openProfile?)
              MessageProfileLink(
                key: ValueKey('message-profile-$threadId'),
                name: otherUserName,
                onTap: openProfile,
                circular: true,
                child: avatar,
              )
            else
              avatar,
            const SizedBox(width: 12),
            Expanded(
                child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(otherUserName,
                    style: theme.textTheme.titleSmall
                        ?.copyWith(fontSize: 15, fontWeight: FontWeight.w700),
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis),
                if (preview.isNotEmpty) ...[
                  const SizedBox(height: 4),
                  Text(preview,
                      style: secondary,
                       maxLines: label == null ? 1 : 2,
                       softWrap: label != null,
                      overflow: TextOverflow.ellipsis),
                ],
              ],
            )),
            if (label != null && (dateLabel != null || unreadCount > 0)) ...[
              const SizedBox(width: 8),
              ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 104),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  crossAxisAlignment: CrossAxisAlignment.end,
                  children: [
                    if (dateLabel != null) dateLabel,
                    if (unreadCount > 0) ...[
                      if (dateLabel != null) const SizedBox(height: 4),
                      Container(
                        padding: const EdgeInsets.symmetric(
                            horizontal: 8, vertical: 4),
                        decoration: BoxDecoration(
                          color: scheme.primaryContainer,
                          borderRadius: BorderRadius.circular(16),
                        ),
                        child: Text(
                          label,
                          semanticsLabel: '$unreadCount رسالة غير مقروءة',
                          style: theme.textTheme.labelSmall
                              ?.copyWith(color: scheme.onPrimaryContainer),
                        ),
                      ),
                    ],
                  ],
                ),
              ),
            ] else ...[
              if (unreadCount > 0) ...[
                const SizedBox(width: 6),
                Badge(
                  key: ValueKey('broker-message-unread-$threadId'),
                  label: Text('$unreadCount',
                      semanticsLabel: '$unreadCount رسالة غير مقروءة'),
                  backgroundColor: const Color(0xffb91c1c),
                  textColor: Colors.white,
                ),
              ],
              if (dateLabel != null) ...[
                const SizedBox(width: 8),
                dateLabel,
              ],
            ],
          ]),
        ),
      ),
    );
  }
}

class MessageProfileLink extends StatelessWidget {
  const MessageProfileLink({
    required this.name,
    required this.onTap,
    required this.child,
    this.circular = false,
    super.key,
  });

  final String name;
  final VoidCallback onTap;
  final Widget child;
  final bool circular;

  @override
  Widget build(BuildContext context) => Semantics(
        container: true,
        button: true,
        label: 'فتح الملف العام لـ $name',
        onTap: onTap,
        excludeSemantics: true,
        child: InkWell(
          onTap: onTap,
          customBorder: circular ? const CircleBorder() : null,
          borderRadius: circular ? null : BorderRadius.circular(8),
          child: child,
        ),
      );
}

String messageDateLabel(DateTime sentAt, {required DateTime now}) {
  final local = sentAt.toLocal();
  final age = now.difference(sentAt);
  String two(int value) => value.toString().padLeft(2, '0');
  if (age < const Duration(days: 1)) {
    return '${two(local.hour)}:${two(local.minute)}';
  }
  if (age < const Duration(days: 2)) return 'قبل يوم';
  if (age < const Duration(days: 3)) return 'قبل أمس';
  if (age < const Duration(days: 7)) {
    return const [
      'الاثنين',
      'الثلاثاء',
      'الأربعاء',
      'الخميس',
      'الجمعة',
      'السبت',
      'الأحد'
    ][local.weekday - 1];
  }
  return '${local.year}/${two(local.month)}/${two(local.day)}';
}

class MessageParticipantAvatar extends StatelessWidget {
  const MessageParticipantAvatar(
      {required this.userId, this.imageUrl, this.radius = 21, super.key});
  final int userId;
  final String? imageUrl;
  final double radius;

  @override
  Widget build(BuildContext context) {
    final dark = Theme.of(context).brightness == Brightness.dark;
    final hue = (userId * 137.508) % 360;
    final background =
        HSLColor.fromAHSL(1, hue, .43, dark ? .23 : .90).toColor();
    final foreground =
        HSLColor.fromAHSL(1, hue, .50, dark ? .81 : .29).toColor();
    final fallback = ColoredBox(
        color: background,
        child: Center(
            child: Icon(Icons.person_rounded,
                size: radius * 1.2, color: foreground)));
    final uri = Uri.tryParse(imageUrl?.trim() ?? '');
    final hasPhoto = uri != null &&
        uri.hasAuthority &&
        const {'https', 'http'}.contains(uri.scheme);
    return ExcludeSemantics(
        child: ClipOval(
            child: SizedBox.square(
                dimension: radius * 2,
                child: hasPhoto
                    ? acceptanceNetworkImage(uri.toString(),
                        fit: BoxFit.cover,
                        frameBuilder: (_, child, frame, synchronous) =>
                            synchronous || frame != null ? child : fallback,
                        errorBuilder: (_, __, ___) => fallback)
                    : fallback)));
  }
}

class MessageInboxFilters extends StatelessWidget {
  const MessageInboxFilters({
    required this.options,
    required this.selected,
    required this.onSelected,
    super.key,
  });

  final Map<String?, String> options;
  final String? selected;
  final ValueChanged<String?> onSelected;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return SingleChildScrollView(
      scrollDirection: Axis.horizontal,
      child: Row(children: [
        for (final entry in options.entries)
          Padding(
            padding: const EdgeInsetsDirectional.only(end: 6),
            child: ChoiceChip(
              key: ValueKey('broker-message-filter-${entry.key ?? 'all'}'),
              label: Text(entry.value),
              selected: selected == entry.key,
              onSelected: (_) => onSelected(entry.key),
              showCheckmark: false,
              labelStyle: theme.textTheme.labelSmall?.copyWith(
                color: selected == entry.key
                    ? scheme.onPrimaryContainer
                    : scheme.onSurface,
              ),
              labelPadding: const EdgeInsets.symmetric(horizontal: 6),
              materialTapTargetSize: MaterialTapTargetSize.padded,
              visualDensity: VisualDensity.compact,
              shape: const StadiumBorder(),
              side: BorderSide(
                color: selected == entry.key
                    ? scheme.primary.withValues(alpha: .55)
                    : scheme.outlineVariant,
              ),
              selectedColor: scheme.primaryContainer,
            ),
          ),
      ]),
    );
  }
}
