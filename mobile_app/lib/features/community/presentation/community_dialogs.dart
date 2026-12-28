import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../../../core/network/api_error_message.dart';
import '../../../core/network/report_receipt.dart';
import '../../../core/platform/stage5_media_picker.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../data/community_repository.dart';

class CommunityRatingDialogResult {
  const CommunityRatingDialogResult({
    required this.rating,
    required this.comment,
  });

  final int rating;
  final String? comment;
}

class CommunityReportDialogResult {
  const CommunityReportDialogResult({
    required this.reason,
    required this.details,
    this.attachment,
  });

  final String reason;
  final String details;
  final String? attachment;
}

Future<String?> showCommunityTextDialog(
  BuildContext context, {
  required String title,
  required String hint,
  String initial = '',
  WidgetRef? ref,
  Future<void> Function(String value)? onSubmit,
}) {
  Widget dialog(BuildContext _) => _CommunityTextDialog(
        title: title,
        hint: hint,
        initial: initial,
        onSubmit: onSubmit,
      );
  return ref == null
      ? showDialog<String>(context: context, builder: dialog)
      : showActorDialog<String>(
          context: context,
          ref: ref,
          builder: dialog,
          barrierDismissible: onSubmit == null);
}

Future<CommunityRatingDialogResult?> showAdvertiserRatingDialog(
  BuildContext context, {
  required int initialRating,
  String initialComment = '',
  WidgetRef? ref,
  Future<void> Function(CommunityRatingDialogResult value)? onSubmit,
  bool useStars = false,
  String title = 'تقييم المعلن',
  String submitLabel = 'حفظ',
  String commentLabel = 'ملاحظة اختيارية',
}) {
  Widget dialog(BuildContext _) => _AdvertiserRatingDialog(
        initialRating: initialRating,
        initialComment: initialComment,
        onSubmit: onSubmit,
        useStars: useStars,
        title: title,
        submitLabel: submitLabel,
        commentLabel: commentLabel,
      );
  return ref == null
      ? showDialog<CommunityRatingDialogResult>(
          context: context, builder: dialog)
      : showActorDialog<CommunityRatingDialogResult>(
          context: context,
          ref: ref,
          builder: dialog,
          barrierDismissible: onSubmit == null);
}

Future<CommunityReportDialogResult?> showCommunityReportDialog(
  BuildContext context, {
  required WidgetRef ref,
  required String label,
  String? target,
  String? property,
  String? messageExcerpt,
  bool conversation = false,
}) async {
  String? submittedAttachment;
  final result = await showActorDialog<CommunityReportDialogResult>(
    context: context,
    ref: ref,
    builder: (_) => _CommunityReportDialog(
      label: label,
      target: target,
      property: property,
      messageExcerpt: messageExcerpt,
      conversation: conversation,
      onSubmitAttachment: (path) => submittedAttachment = path,
    ),
  );
  if (result == null) await clearReportEvidence(submittedAttachment);
  return result;
}

void showReportReceipt(BuildContext context, WidgetRef ref, ReportReceipt receipt) {
  final message = receipt.alreadyReceived ? 'وصل بلاغك سابقًا' : 'وصل بلاغك';
  final reference = receipt.reference;
  ScaffoldMessenger.of(context).showSnackBar(SnackBar(
    content: Text(reference == null ? message : '$message. رقم البلاغ $reference'),
    action: reference == null ? null : SnackBarAction(
      label: 'متابعة',
      onPressed: () {
        if (context.mounted) showReportTracking(context, ref, reference);
      },
    ),
  ));
}

Future<void> showReportTracking(BuildContext context, WidgetRef ref, String reference) async {
  final status = ref.read(communityRepositoryProvider).reportStatus(reference);
  await showActorDialog<void>(context: context, ref: ref, builder: (dialog) => AlertDialog(
    title: const AppText('متابعة البلاغ'),
    content: FutureBuilder<String?>(future: status, builder: (_, snapshot) {
      final label = switch (snapshot.data) {
        'received' => 'تم استلام البلاغ',
        'in_review' => 'البلاغ قيد المراجعة',
        'reviewed' => 'اكتملت مراجعة البلاغ',
        _ => snapshot.connectionState == ConnectionState.waiting
            ? 'جارٍ الاستعلام…' : 'تعذّر عرض حالة البلاغ',
      };
      return SelectableText('$reference\n$label');
    }),
    actions: [TextButton(onPressed: () => Navigator.pop(dialog), child: const AppText('إغلاق'))],
  ));
}

Future<void> enterReportReference(BuildContext context, WidgetRef ref) async {
  var input = '';
  final reference = await showActorDialog<String>(context: context, ref: ref, builder: (dialog) => AlertDialog(
    title: const AppText('متابعة البلاغ'),
    content: TextField(
      decoration: (const InputDecoration(labelText: 'رقم البلاغ')).localized(context),
      maxLength: 40, textDirection: TextDirection.ltr, onChanged: (value) => input = value.trim().toUpperCase(),
    ),
    actions: [
      TextButton(onPressed: () => Navigator.pop(dialog), child: const AppText('إلغاء')),
      FilledButton(onPressed: () => Navigator.pop(dialog, input), child: const AppText('عرض الحالة')),
    ],
  ));
  if (!context.mounted || reference == null) return;
  if (!RegExp(r'^SUP-[A-Z0-9-]{1,36}$').hasMatch(reference)) {
    ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: AppText('أدخل رقم البلاغ كما ظهر في الإيصال.')));
    return;
  }
  await showReportTracking(context, ref, reference);
}

Future<void> clearReportEvidence(String? path) async {
  if (path == null) return;
  try {
    await const Stage5MediaPicker().clearTemporaryFiles([path]);
  } catch (_) {/* Temporary file. */}
}

class _CommunityTextDialog extends StatefulWidget {
  const _CommunityTextDialog({
    required this.title,
    required this.hint,
    required this.initial,
    this.onSubmit,
  });

  final String title;
  final String hint;
  final String initial;
  final Future<void> Function(String value)? onSubmit;

  @override
  State<_CommunityTextDialog> createState() => _CommunityTextDialogState();
}

class _CommunityTextDialogState extends State<_CommunityTextDialog> {
  late final TextEditingController _controller;
  String? _errorText;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    _controller = TextEditingController(text: widget.initial);
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_busy) return;
    final value = _controller.text.trim();
    if (value.length < 2) {
      setState(() => _errorText = 'اكتب حرفين على الأقل.');
      return;
    }
    setState(() {
      _busy = true;
      _errorText = null;
    });
    try {
      await widget.onSubmit?.call(value);
      if (mounted) Navigator.of(context).pop(value);
    } catch (error) {
      if (mounted) setState(() => _errorText = friendlyApiError(error));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return PopScope(
        canPop: !_busy,
        child: AlertDialog(
          scrollable: true,
          title: Text(widget.title),
          content: TextField(
            controller: _controller,
            enabled: !_busy,
            minLines: 2,
            maxLines: 5,
            maxLength: 1500,
            decoration: (InputDecoration(
              hintText: widget.hint,
              errorText: _errorText,
              errorMaxLines: 6,
            )).localized(context),
            onChanged: (_) {
              if (_errorText != null) {
                setState(() => _errorText = null);
              }
            },
          ),
          actions: [
            TextButton(
              onPressed: _busy ? null : () => Navigator.of(context).pop(),
              child: const AppText('إلغاء'),
            ),
            EbrokerFilledButton(
              onPressed: _busy ? null : _submit,
              child: const AppText('حفظ'),
            ),
          ],
        ));
  }
}

class _AdvertiserRatingDialog extends StatefulWidget {
  const _AdvertiserRatingDialog({
    required this.initialRating,
    required this.initialComment,
    required this.useStars,
    required this.title,
    required this.submitLabel,
    required this.commentLabel,
    this.onSubmit,
  });

  final int initialRating;
  final String initialComment;
  final bool useStars;
  final String title, submitLabel, commentLabel;
  final Future<void> Function(CommunityRatingDialogResult value)? onSubmit;

  @override
  State<_AdvertiserRatingDialog> createState() =>
      _AdvertiserRatingDialogState();
}

class _AdvertiserRatingDialogState extends State<_AdvertiserRatingDialog> {
  late int _rating;
  late final TextEditingController _controller;
  bool _busy = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _rating = widget.initialRating < 1
        ? (widget.useStars ? 0 : 1)
        : widget.initialRating > 5
            ? 5
            : widget.initialRating;
    _controller = TextEditingController(text: widget.initialComment);
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_busy || _rating < 1) return;
    final comment = _controller.text.trim();
    final result = CommunityRatingDialogResult(
      rating: _rating,
      comment: comment.isEmpty ? null : comment,
    );
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await widget.onSubmit?.call(result);
      if (mounted) Navigator.of(context).pop(result);
    } catch (error) {
      if (mounted) setState(() => _error = friendlyApiError(error));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return PopScope(
        canPop: !_busy,
        child: AlertDialog(
          scrollable: true,
          title: Text(widget.title),
          content: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              if (widget.useStars)
                Wrap(children: [
                  for (var i = 1; i <= 5; i++)
                    IconButton(
                      tooltip: '$i نجوم',
                      onPressed:
                          _busy ? null : () => setState(() => _rating = i),
                      icon: Icon(i <= _rating ? Icons.star : Icons.star_border,
                          color: Colors.amber, size: 28),
                    )
                ])
              else
                DropdownButtonFormField<int>(
                  // Flutter 3.27 build compatibility; initialValue was added later.
                  // ignore: deprecated_member_use
                  value: _rating,
                  decoration: (const InputDecoration(labelText: 'التقييم')).localized(context),
                  items: List.generate(
                    5,
                    (index) => DropdownMenuItem(
                      value: index + 1,
                      child: Text('${index + 1} / 5'),
                    ),
                  ),
                  onChanged: _busy
                      ? null
                      : (next) {
                          if (next != null) {
                            setState(() => _rating = next);
                          }
                        },
                ),
              const SizedBox(height: 12),
              TextField(
                controller: _controller,
                enabled: !_busy,
                maxLength: 1000,
                maxLines: 3,
                decoration: (InputDecoration(
                  labelText: widget.commentLabel,
                  errorText: _error,
                  errorMaxLines: 6,
                )).localized(context),
                onChanged: (_) {
                  if (_error != null) setState(() => _error = null);
                },
              ),
            ],
          ),
          actions: [
            TextButton(
              onPressed: _busy ? null : () => Navigator.of(context).pop(),
              child: const AppText('إلغاء'),
            ),
            EbrokerFilledButton(
              onPressed: _busy || _rating == 0 ? null : _submit,
              child: Text(widget.submitLabel),
            ),
          ],
        ));
  }
}

class _CommunityReportDialog extends StatefulWidget {
  const _CommunityReportDialog({
    required this.label,
    required this.conversation,
    required this.onSubmitAttachment,
    this.target,
    this.property,
    this.messageExcerpt,
  });

  final String label;
  final bool conversation;
  final String? target;
  final String? property;
  final String? messageExcerpt;
  final ValueChanged<String?> onSubmitAttachment;

  @override
  State<_CommunityReportDialog> createState() => _CommunityReportDialogState();
}

class _CommunityReportDialogState extends State<_CommunityReportDialog> {
  static const _reasons = <String, String>{
    'spam': 'محتوى مزعج',
    'fraud': 'احتيال أو تضليل خطير',
    'abuse': 'إساءة',
    'misleading': 'معلومات مضللة',
    'duplicate': 'مكرر',
    'privacy': 'خصوصية',
    'impersonation': 'انتحال الصفة',
    'dangerous_content': 'تهديد أو محتوى خطر',
    'child_safety': 'سلامة القاصرين',
    'extortion': 'ابتزاز',
    'threat': 'تهديد مباشر',
    'intellectual_property': 'انتهاك حقوق المحتوى',
    'harassment': 'مضايقة',
    'other': 'سبب آخر',
  };

  late String _reason;
  String? _attachment;
  bool _submitted = false;
  late final TextEditingController _detailsController;
  String? _detailsError;

  @override
  void initState() {
    super.initState();
    _detailsController = TextEditingController();
    _reason = widget.conversation ? 'abuse' : 'misleading';
  }

  @override
  void dispose() {
    _detailsController.dispose();
    if (!_submitted) clearReportEvidence(_attachment).ignore();
    super.dispose();
  }

  void _submit() {
    final details = _detailsController.text.trim();
    if (details.length < 5) {
      setState(
        () => _detailsError = 'اكتب تفاصيل واضحة لا تقل عن 5 أحرف.',
      );
      return;
    }
    _submitted = true;
    widget.onSubmitAttachment(_attachment);
    Navigator.of(context).pop(
      CommunityReportDialogResult(
          reason: _reason, details: details, attachment: _attachment),
    );
  }

  Future<void> _pick() async {
    try {
      final selected = await const Stage5MediaPicker().pickSupportEvidence();
      if (selected == null) return;
      if (!mounted) {
        await clearReportEvidence(selected);
        return;
      }
      clearReportEvidence(_attachment).ignore();
      setState(() => _attachment = selected);
    } catch (_) {
      if (mounted) setState(() => _detailsError = 'تعذّر إرفاق الملف.');
    }
  }

  @override
  Widget build(BuildContext context) {
    final reasons = {..._reasons};
    final color = Theme.of(context).colorScheme;
    if (widget.conversation) {
      reasons.remove('duplicate');
      reasons.remove('misleading');
    }
    return AlertDialog(
      scrollable: true,
      title: Text('بلاغ عن ${widget.label}'),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          if (widget.target case final name?)
            ListTile(
                contentPadding: EdgeInsets.zero,
                title: Text(name),
                subtitle:
                    widget.property == null ? null : Text(widget.property!)),
          if (widget.messageExcerpt case final excerpt?)
            Container(
              width: double.infinity,
              margin: const EdgeInsets.only(bottom: 12),
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: color.primaryContainer,
                borderRadius: BorderRadius.circular(8),
              ),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  AppText(
                    'الرسالة المحددة',
                    style: TextStyle(
                      color: color.onPrimaryContainer,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                  Text(
                    excerpt,
                    maxLines: 4,
                    overflow: TextOverflow.ellipsis,
                    style: TextStyle(color: color.onPrimaryContainer),
                  ),
                ],
              ),
            ),
          DropdownButtonFormField<String>(
            // Flutter 3.27 build compatibility; initialValue was added later.
            // ignore: deprecated_member_use
            value: _reason,
            isExpanded: true,
            decoration: (const InputDecoration(labelText: 'السبب')).localized(context),
            items: reasons.entries
                .map(
                  (entry) => DropdownMenuItem(
                    value: entry.key,
                    child: Text(entry.value,
                        maxLines: 1, overflow: TextOverflow.ellipsis),
                  ),
                )
                .toList(growable: false),
            onChanged: (value) {
              if (value != null) {
                setState(() => _reason = value);
              }
            },
          ),
          const SizedBox(height: 12),
          TextField(
            controller: _detailsController,
            maxLines: 4,
            maxLength: 5000,
            decoration: (InputDecoration(
              labelText: 'وش حصل؟',
              errorText: _detailsError,
            )).localized(context),
            onChanged: (_) {
              if (_detailsError != null) {
                setState(() => _detailsError = null);
              }
            },
          ),
          TextButton.icon(
              icon: const Icon(Icons.attach_file),
              label:
                  Text(_attachment == null ? 'إرفاق دليل' : 'استبدال المرفق'),
              onPressed: _pick),
        ],
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.of(context).pop(),
          child: const AppText('إلغاء'),
        ),
        EbrokerFilledButton(
          onPressed: _submit,
          child: const AppText('إرسال البلاغ'),
        ),
      ],
    );
  }
}
