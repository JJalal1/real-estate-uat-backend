import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../local/stage6_secure_session_store.dart';
import '../network/content_moderation_response.dart';
import '../network/ugc_policy.dart';
import '../network/api_client.dart';
import '../../features/account/data/account_request_scope.dart';
import '../../features/account/data/auth_controller.dart';
import '../../features/account/presentation/actor_scoped_page.dart';
import '../../features/moderation/data/content_moderation_submission_repository.dart';
import '../network/api_error_message.dart';
import '../network/ai_privacy.dart';
import 'ai_privacy_actions.dart';
import 'public_policy_links.dart';

final contentModerationMessengerKeyProvider =
    Provider<GlobalKey<ScaffoldMessengerState>>(
        (ref) => GlobalKey<ScaffoldMessengerState>());

class ContentModerationNoticeHost extends ConsumerStatefulWidget {
  const ContentModerationNoticeHost({required this.child, this.openRestriction, super.key});
  final Widget child;
  final ValueChanged<int>? openRestriction;
  @override
  ConsumerState<ContentModerationNoticeHost> createState() =>
      _ContentModerationNoticeHostState();
}

class _ContentModerationNoticeHostState
    extends ConsumerState<ContentModerationNoticeHost> {
  int _generation = 0;
  int _epoch = Stage6SecureSessionStore.instance.sessionEpoch;
  int? _aiConsentNoticeEpoch;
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
    ref.listen(accountRestrictionNoticeProvider, (_, notice) {
      if (notice == null) return;
      final generation = ++_generation;
      bool current() => mounted &&
          notice.sessionEpoch == Stage6SecureSessionStore.instance.sessionEpoch &&
          ref.read(accountRequestScopeProvider).isCurrent;
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (generation != _generation || !current()) return;
        messenger.currentState?.hideCurrentSnackBar();
        messenger.currentState?.showSnackBar(SnackBar(
          duration: const Duration(seconds: 10),
          content: Text(notice.message),
          action: widget.openRestriction == null ? null : SnackBarAction(
            label: 'عرض القرار',
            onPressed: () {
              if (current()) widget.openRestriction?.call(notice.noticeId);
            },
          ),
        ));
      });
    });
    ref.listen(ugcPolicyPromptProvider, (_, prompt) {
      if (prompt == null) return;
      final generation = ++_generation;
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (!mounted ||
            generation != _generation ||
            prompt.epoch != Stage6SecureSessionStore.instance.sessionEpoch) {
          return;
        }
        messenger.currentState?.hideCurrentSnackBar();
        messenger.currentState?.showSnackBar(
          SnackBar(
            duration: const Duration(seconds: 20),
            content: _UgcPolicyNotice(prompt),
          ),
        );
      });
    });
    ref.listen(aiConsentNeededProvider, (_, prompt) {
      if (prompt == null || _aiConsentNoticeEpoch == prompt.epoch) return;
      final epoch = prompt.epoch;
      _aiConsentNoticeEpoch = epoch;
      WidgetsBinding.instance.addPostFrameCallback((_) {
        void clear() {
          if (_aiConsentNoticeEpoch == epoch) _aiConsentNoticeEpoch = null;
        }

        final state = messenger.currentState;
        if (!mounted ||
            state == null ||
            epoch != Stage6SecureSessionStore.instance.sessionEpoch ||
            !ref.read(accountRequestScopeProvider).isCurrent) {
          clear();
          return;
        }
        final notice = state.showSnackBar(SnackBar(
          content: Consumer(builder: (context, ref, _) {
            final current = ref.watch(aiConsentNeededProvider);
            return current?.epoch == epoch
                ? AiPrivacyButton(prompt: current)
                : const SizedBox.shrink();
          }),
          duration: const Duration(seconds: 15),
        ));
        notice.closed.whenComplete(clear);
      });
    });
    ref.listen(aiAnswerReceiptProvider, (_, receipt) {
      if (receipt == null) return;
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (!mounted || receipt.epoch != Stage6SecureSessionStore.instance.sessionEpoch) return;
        messenger.currentState?.showSnackBar(SnackBar(
          content: AiReportButton(receipt.reference, epoch: receipt.epoch),
          duration: const Duration(seconds: 12),
        ));
      });
    });
    return widget.child;
  }
}

class _UgcPolicyNotice extends ConsumerWidget {
  const _UgcPolicyNotice(this.prompt);

  final UgcPolicyPrompt prompt;

  @override
  Widget build(BuildContext context, WidgetRef ref) => Column(
    mainAxisSize: MainAxisSize.min,
    crossAxisAlignment: CrossAxisAlignment.start,
    children: [
      const Text(ugcPolicyRequiredMessage),
      TextButton(
        style: TextButton.styleFrom(
          foregroundColor: Theme.of(context).colorScheme.inversePrimary,
        ),
        onPressed: () async {
          if (prompt.epoch != Stage6SecureSessionStore.instance.sessionEpoch ||
              !ref.read(accountRequestScopeProvider).isCurrent) {
            return;
          }
          final accepted = await showUgcPolicyDialog(context, ref, prompt);
          if (accepted == true && context.mounted) {
            ScaffoldMessenger.of(context).showSnackBar(
              const SnackBar(
                content: AppText(
                  'تم تسجيل الموافقة. أعد المحاولة لإرسال المحتوى.',
                ),
              ),
            );
          }
        },
        child: const AppText('مراجعة الشروط'),
      ),
    ],
  );
}

Future<bool?> showUgcPolicyDialog(
  BuildContext context, WidgetRef ref, UgcPolicyPrompt prompt,
) => showActorDialog<bool>(
  context: context,
  ref: ref,
  builder: (_) => _UgcPolicyDialog(prompt),
);

class _UgcPolicyDialog extends ConsumerStatefulWidget {
  const _UgcPolicyDialog(this.prompt);

  final UgcPolicyPrompt prompt;

  @override
  ConsumerState<_UgcPolicyDialog> createState() => _UgcPolicyDialogState();
}

class _UgcPolicyDialogState extends ConsumerState<_UgcPolicyDialog> {
  bool _busy = false;
  String? _error;

  Future<void> _accept() async {
    final prompt = widget.prompt;
    final scope = ref.read(accountRequestScopeProvider);
    if (_busy ||
        !scope.isCurrent ||
        prompt.epoch != Stage6SecureSessionStore.instance.sessionEpoch) {
      return;
    }
    final dio = ref.read(dioProvider);
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final options = await scope.options();
      if (!mounted ||
          prompt.epoch != Stage6SecureSessionStore.instance.sessionEpoch) {
        return;
      }
      final response = await dio.post<Map<String, dynamic>>(
        '/account/ugc-policy/accept',
        data: {'policy_id': prompt.id, 'accepted': true},
        options: options,
      );
      if (response.data?['data'] case {
        'accepted': true,
        'policy': {'id': final String id},
      } when id == prompt.id) {
        if (mounted &&
            scope.isCurrent &&
            prompt.epoch == Stage6SecureSessionStore.instance.sessionEpoch) {
          Navigator.pop(context, true);
        }
      } else {
        throw StateError('UGC_ACCEPTANCE_UNCONFIRMED');
      }
    } catch (error) {
      if (mounted && scope.isCurrent) {
        setState(() => _error = friendlyApiError(error));
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
    title: const AppText('شروط الاستخدام وقواعد النشر'),
    scrollable: true,
    content: Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text('الإصدار ${widget.prompt.version}'),
        TextButton(
          onPressed: () => PublicPolicyLinks.open(context, widget.prompt.terms.toString()),
          child: const AppText('شروط الاستخدام'),
        ),
        TextButton(
          onPressed: () => PublicPolicyLinks.open(context, widget.prompt.rules.toString()),
          child: const AppText('قواعد النشر والمحادثات'),
        ),
        const AppText(
          'بالموافقة تؤكد أنك قرأت شروط الاستخدام وقواعد النشر والمحادثات وتوافق عليها.',
        ),
        if (_error != null) Text(_error!),
      ],
    ),
    actions: [
      TextButton(
        onPressed: _busy ? null : () => Navigator.pop(context),
        child: const AppText('ليس الآن'),
      ),
      FilledButton(
        onPressed: _busy ? null : _accept,
        child: const AppText('أوافق وأتابع'),
      ),
    ],
  );
}

class _ReviewNoticeContent extends ConsumerWidget {
  const _ReviewNoticeContent(this.notice);
  final ContentModerationReviewNotice notice;
  @override
  Widget build(BuildContext context, WidgetRef ref) => Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const AppText('أُرسل النص للمراجعة؛ بقيت مدخلاتك محفوظة في الصفحة.'),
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
                child: const AppText('حالة المراجعة')),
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
        title: const AppText('حالة مراجعة النص'),
        content: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (_loading) const LinearProgressIndicator(),
              if (_error != null) Text(friendlyApiError(_error!)),
              if (_status != null) ...[
                Text(_status!.message),
                if (_status!.canRetry)
                  const AppText(
                      'عد إلى الصفحة وأعد إرسال النص نفسه. لا تُنشر البيانات تلقائيًا بعد الموافقة.'),
              ],
            ]),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(context),
              child: const AppText('إغلاق')),
          TextButton(
              onPressed: _loading ? null : _load,
              child: const AppText('تحديث الحالة'))
        ],
      ));
}
