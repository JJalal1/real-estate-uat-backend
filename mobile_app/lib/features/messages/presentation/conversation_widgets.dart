import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';

class ConversationMessageBubble extends StatelessWidget {
  const ConversationMessageBubble({
    super.key,
    required this.body,
    required this.mine,
    this.createdAt,
    this.beforeBody,
    this.afterBody,
    this.onLongPressStart,
  });

  final String body;
  final bool mine;
  final DateTime? createdAt;
  final Widget? beforeBody;
  final Widget? afterBody;
  final GestureLongPressStartCallback? onLongPressStart;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final dark = colors.brightness == Brightness.dark;
    final fill = mine ? (dark ? colors.primaryContainer : colors.primary) : colors.surface;
    final foreground = mine ? (dark ? colors.onPrimaryContainer : colors.onPrimary) : colors.onSurface;
    final local = createdAt?.toLocal();
    final time = local == null ? null
        : '${local.hour.toString().padLeft(2, '0')}:${local.minute.toString().padLeft(2, '0')}';

    final bubble = Container(
      constraints: BoxConstraints(maxWidth: MediaQuery.sizeOf(context).width * .74),
      margin: const EdgeInsets.only(bottom: 8),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: fill,
        border: Border.all(color: colors.outlineVariant, width: .5),
        borderRadius: BorderRadius.circular(8),
      ),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          if (beforeBody != null)
            DefaultTextStyle.merge(style: TextStyle(color: foreground), child: beforeBody!),
          if (body.isNotEmpty) ...[
            if (beforeBody != null) const SizedBox(height: 8),
            Text(body, style: TextStyle(fontSize: 14, height: 1.3, color: foreground)),
          ],
          if (afterBody != null)
            TextButtonTheme(
              data: TextButtonThemeData(style: TextButton.styleFrom(foregroundColor: foreground)),
              child: afterBody!,
            ),
          if (time != null) ...[
            const SizedBox(height: 4),
            Text(time, textDirection: TextDirection.ltr, style: theme.textTheme.labelSmall
                ?.copyWith(color: mine ? foreground : colors.onSurfaceVariant)),
          ],
        ],
      ),
    );
    return Align(
      alignment: mine ? AlignmentDirectional.centerEnd : AlignmentDirectional.centerStart,
      child: onLongPressStart == null
          ? bubble
          : GestureDetector(onLongPressStart: onLongPressStart, child: bubble),
    );
  }
}

class ConversationTypingDots extends StatefulWidget {
  const ConversationTypingDots({super.key, this.diameter = 6, this.color});

  final double diameter;
  final Color? color;

  @override
  State<ConversationTypingDots> createState() => _ConversationTypingDotsState();
}

class _ConversationTypingDotsState extends State<ConversationTypingDots>
    with SingleTickerProviderStateMixin {
  late final AnimationController _motion = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 900),
  );

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (MediaQuery.disableAnimationsOf(context)) {
      _motion.stop();
    } else if (!_motion.isAnimating) {
      _motion.repeat();
    }
  }

  @override
  void dispose() {
    _motion.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final color = widget.color ?? Theme.of(context).colorScheme.onSurface;
    return AnimatedBuilder(
      animation: _motion,
      builder: (context, _) => Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          for (var i = 0; i < 3; i++)
            Container(
              width: widget.diameter,
              height: widget.diameter,
              margin: const EdgeInsets.symmetric(horizontal: 2),
              decoration: BoxDecoration(
                shape: BoxShape.circle,
                color: color.withValues(
                  alpha: _motion.isAnimating && (_motion.value * 3).floor() != i
                      ? .35
                      : .75,
                ),
              ),
            ),
        ],
      ),
    );
  }
}

class ConversationComposer extends StatelessWidget {
  const ConversationComposer({
    super.key,
    required this.controller,
    required this.enabled,
    required this.sending,
    required this.onSend,
    this.sendKey,
    this.focusNode,
    this.onChanged,
    this.leading,
    this.maxLength,
    this.readOnly = false,
    this.hintText = 'اكتب رسالة...',
  });

  final TextEditingController controller;
  final bool enabled;
  final bool sending;
  final VoidCallback? onSend;
  final Key? sendKey;
  final FocusNode? focusNode;
  final ValueChanged<String>? onChanged;
  final Widget? leading;
  final int? maxLength;
  final bool readOnly;
  final String hintText;

  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    return SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsets.all(10),
        child: Row(children: [
          if (leading != null) leading!,
          Expanded(child: TextField(
            controller: controller,
            focusNode: focusNode,
            enabled: enabled && !sending,
            readOnly: readOnly,
            minLines: 1,
            maxLines: 4,
            maxLength: maxLength,
            decoration: (InputDecoration(hintText: hintText)).localized(context),
            onChanged: onChanged,
            onSubmitted: (_) { if (!sending && enabled) onSend?.call(); },
          )),
          const SizedBox(width: 8),
          IconButton.filled(
            key: sendKey,
            tooltip: 'إرسال الرسالة',
            style: IconButton.styleFrom(
              fixedSize: const Size(46, 46),
              backgroundColor: colors.primary,
              foregroundColor: colors.onPrimary,
              shape: const CircleBorder(),
            ),
            onPressed: enabled && !sending ? onSend : null,
            icon: sending
                ? const SizedBox.square(dimension: 20, child: CircularProgressIndicator(strokeWidth: 2))
                : const Icon(Icons.send_rounded, textDirection: TextDirection.rtl),
          ),
        ]),
      ),
    );
  }
}
