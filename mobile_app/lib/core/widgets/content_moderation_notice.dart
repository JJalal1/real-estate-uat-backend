import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../local/stage6_secure_session_store.dart';
import '../network/content_moderation_response.dart';
import '../../features/account/data/auth_controller.dart';
import '../../features/account/presentation/actor_scoped_page.dart';
import '../../features/moderation/data/content_moderation_submission_repository.dart';
import '../network/api_error_message.dart';

final contentModerationMessengerKeyProvider =
    Provider<GlobalKey<ScaffoldMessengerState>>(
        (ref) => GlobalKey<ScaffoldMessengerState>());

class ContentModerationNoticeHost extends ConsumerStatefulWidget {
  const ContentModerationNoticeHost({required this.child, super.key});
  final Widget child;
  @override
  ConsumerState<ContentModerationNoticeHost> createState() =>
      _ContentModerationNoticeHostState();
}

class _ContentModerationNoticeHostState
    extends ConsumerState<ContentModerationNoticeHost> {
  int _generation = 0;
  int _epoch = Stage6SecureSessionStore.instance.sessionEpoch;
  @override
  Widget build(BuildContext context) {
    final messenger = ref.watch(contentModerationMessengerKeyProvider);
    ref.listen(authControllerProvider, (_, next) {
      final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
      if (epoch != _epoch) {
        _epoch = epoch;
        _generation++;
        WidgetsBinding.instance.addPostFrameCallback((_) {
          if (mounted) messenger.currentState?.clearSnackBars();
        });
      }
    });
    ref.listen(contentModerationNoticeProvider, (_, notice) {
      if (notice == null) return;
      final generation = ++_generation;
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (!mounted ||
            generation != _generation ||
            notice.sessionEpoch !=
                Stage6SecureSessionStore.instance.sessionEpoch) {
          return;
        }
        messenger.currentState
            ?.showSnackBar(SnackBar(content: Text(notice.message)));
      });
    });
    ref.listen(contentModerationReviewNoticeProvider, (_, notice) {
      if (notice == null) return;
      final generation = ++_generation;
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (!mounted ||
            generation != _generation ||
            notice.sessionEpoch !=
                Stage6SecureSessionStore.instance.sessionEpoch) {
          return;
        }
        messenger.currentState?.showSnackBar(SnackBar(
            duration: const Duration(seconds: 20),
            content: _ReviewNoticeContent(notice)));
      });
    });
    return widget.child;
  }
}

class _ReviewNoticeContent extends ConsumerWidget {
  const _ReviewNoticeContent(this.notice);
  final ContentModerationReviewNotice notice;
  @override
  Widget build(BuildContext context, WidgetRef ref) => Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Text('أُرسل النص للمراجعة؛ بقيت مدخلاتك محفوظة في الصفحة.'),
            TextButton(
                style: TextButton.styleFrom(
                    foregroundColor:
                        Theme.of(context).colorScheme.inversePrimary),
                onPressed: () {
                  if (notice.sessionEpoch !=
                      Stage6SecureSessionStore.instance.sessionEpoch) {
                    return;
                  }
                  final repository =
                      ref.read(contentModerationSubmissionRepositoryProvider);
                  showActorDialog<void>(
                      context: context,
                      ref: ref,
                      builder: (_) => _SubmissionStatusDialog(
                          repository: repository, eventId: notice.eventId));
                },
                child: const Text('حالة المراجعة')),
          ]);
}

class _SubmissionStatusDialog extends StatefulWidget {
  const _SubmissionStatusDialog(
      {required this.repository, required this.eventId});
  final ContentModerationSubmissionRepository repository;
  final int eventId;
  @override
  State<_SubmissionStatusDialog> createState() =>
      _SubmissionStatusDialogState();
}

class _SubmissionStatusDialogState extends State<_SubmissionStatusDialog> {
  bool _loading = true;
  Object? _error;
  ContentModerationSubmissionStatus? _status;
  @override
  void initState() {
    super.initState();
    Future.microtask(_load);
  }

  Future<void> _load() async {
    if (!mounted || !widget.repository.isCurrent) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final value = await widget.repository.read(widget.eventId);
      if (mounted && widget.repository.isCurrent) {
        setState(() => _status = value);
      }
    } catch (error) {
      if (mounted && widget.repository.isCurrent) {
        setState(() {
          _error = error;
          _status = null;
        });
      }
    } finally {
      if (mounted && widget.repository.isCurrent) {
        setState(() => _loading = false);
      }
    }
  }

  @override
  Widget build(BuildContext context) => Directionality(
      textDirection: TextDirection.rtl,
      child: AlertDialog(
        scrollable: true,
        title: const Text('حالة مراجعة النص'),
        content: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (_loading) const LinearProgressIndicator(),
              if (_error != null) Text(friendlyApiError(_error!)),
              if (_status != null) ...[
                Text(_status!.message),
                if (_status!.canRetry)
                  const Text(
                      'عد إلى الصفحة وأعد إرسال النص نفسه. لا تُنشر البيانات تلقائيًا بعد الموافقة.'),
              ],
            ]),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(context),
              child: const Text('إغلاق')),
          TextButton(
              onPressed: _loading ? null : _load,
              child: const Text('تحديث الحالة'))
        ],
      ));
}
