import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/platform/client_request_key.dart';
import '../../../core/theme/messaging_system_navigation.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/auth_controller.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../messages/presentation/conversation_widgets.dart';
import '../../messages/presentation/message_thread_card.dart';
import '../data/support_repository.dart';
import '../data/support_workspace_repository.dart';
import '../domain/support_models.dart';
import 'support_evidence.dart';

class SupportCustomerChatScreen extends ConsumerStatefulWidget {
  const SupportCustomerChatScreen({
    super.key, required this.caseId, this.requesterName, this.initialSnapshot,
  });

  final int caseId;
  final String? requesterName;
  final SupportCaseSnapshot? initialSnapshot;

  @override
  ConsumerState<SupportCustomerChatScreen> createState() => _SupportCustomerChatState();
}

class _SupportCustomerChatState extends ConsumerState<SupportCustomerChatScreen>
    with WidgetsBindingObserver {
  final _composer = TextEditingController();
  final _replyKeys = <String, String>{};
  late final AccountRequestScope _scope;
  SupportCaseDetails? _details;
  String? _etag;
  String? _error;
  String? _sendError;
  Timer? _poll;
  bool _refreshing = false;
  bool _mutating = false;
  bool _sending = false;
  bool _foreground = true;
  int _revision = 0;

  bool get _current => mounted && _scope.isCurrent;

  @override
  void initState() {
    super.initState();
    _scope = ref.read(accountRequestScopeProvider);
    _details = widget.initialSnapshot?.details;
    _etag = widget.initialSnapshot?.etag;
    final lifecycle = WidgetsBinding.instance.lifecycleState;
    _foreground = lifecycle == null || lifecycle == AppLifecycleState.resumed;
    WidgetsBinding.instance.addObserver(this);
    if (widget.initialSnapshot == null) Future<void>.microtask(_refresh);
    _poll = Timer.periodic(const Duration(seconds: 8), (_) => _refreshIfVisible());
  }

  @override
  void dispose() {
    _poll?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    _composer.dispose();
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    _foreground = state == AppLifecycleState.resumed;
    if (_foreground) _refreshIfVisible();
  }

  void _refreshIfVisible() {
    if (_current && _foreground && _details != null &&
        ModalRoute.of(context)?.isCurrent == true) {
      unawaited(_refresh());
    }
  }

  Future<void> _refresh() async {
    if (!_current || _mutating || _refreshing) return;
    final revision = _revision;
    _refreshing = true;
    try {
      final result = await ref.read(supportRepositoryProvider).adminSnapshot(widget.caseId, etag: _etag);
      if (!_current || revision != _revision) return;
      final changed = result != null && result.details.messages.lastOrNull?.id != _details?.messages.lastOrNull?.id;
      if (result != null || _error != null) {
        setState(() {
          if (result != null) {
            _details = result.details;
            _etag = result.etag;
          }
          _error = null;
        });
      }
      if (changed) ref.read(supportWorkspaceRevisionProvider.notifier).state++;
    } catch (error) {
      if (_current && revision == _revision) _reportError(error, refresh: true);
    } finally {
      _refreshing = false;
    }
  }

  Future<void> _send() async {
    final body = _composer.text.trim();
    if (body.length < 2 || _details?.summary.isClosed != false) return;
    await _mutate((repo) async {
      final updated = await repo.adminReply(widget.caseId, body,
        clientKey: _replyKeys.putIfAbsent(body, newClientRequestKey));
      if (_current) {
        _replyKeys.remove(body);
        _composer.clear();
      }
      return updated;
    }, sending: true);
  }

  Future<void> _mutate(
    Future<SupportCaseDetails> Function(SupportRepository) action, {
    bool sending = false,
  }) async {
    if (!_current || _mutating) return;
    _revision++;
    setState(() {
      _mutating = true;
      _sending = sending;
      if (sending) _sendError = null;
    });
    try {
      final updated = await action(ref.read(supportRepositoryProvider));
      if (!_current) return;
      setState(() {
        _details = updated;
        _etag = null;
        _error = null;
      });
      ref.read(supportWorkspaceRevisionProvider.notifier).state++;
    } catch (error) {
      if (!_current) return;
      final status = error is DioException ? error.response?.statusCode : null;
      if (sending && !const {401, 403, 404, 410}.contains(status)) {
        setState(() => _sendError = friendlyApiError(error));
      } else {
        _reportError(error);
      }
    } finally {
      if (_current) {
        setState(() {
          _sending = false;
          _mutating = false;
        });
      }
    }
  }

  void _reportError(Object error, {bool refresh = false}) {
    final message = friendlyApiError(error);
    final status = error is DioException ? error.response?.statusCode : null;
    if (const {401, 403, 404, 410}.contains(status) ||
        (refresh && !isTransientApiFailure(error))) {
      setState(() {
        _details = null;
        _etag = null;
        _error = message;
      });
    } else if (refresh) {
      setState(() => _error = message);
    } else {
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(message)));
    }
  }

  Future<void> _addNote() async {
    var draft = '';
    final note = await showActorDialog<String>(
      ref: ref, context: context,
      builder: (dialog) => AlertDialog(
        title: const AppText('ملاحظة داخلية'),
        content: TextField(minLines: 2, maxLines: 5, onChanged: (value) => draft = value),
        actions: [
          TextButton(onPressed: () => Navigator.pop(dialog), child: const AppText('إلغاء')),
          FilledButton(onPressed: () {
            if (draft.trim().length >= 2) Navigator.pop(dialog, draft.trim());
          }, child: const AppText('حفظ')),
        ],
      ),
    );
    if (note != null && _current) {
      await _mutate((repo) => repo.internalNote(widget.caseId, note));
    }
  }

  Future<void> _setStatus(String status) async {
    if (status == 'resolved') {
      final confirmed = await showActorDialog<bool>(
        context: context, ref: ref,
        builder: (dialog) => AlertDialog(
          title: const AppText('إغلاق المحادثة؟'),
          actions: [
            TextButton(onPressed: () => Navigator.pop(dialog, false), child: const AppText('إلغاء')),
            FilledButton(onPressed: () => Navigator.pop(dialog, true), child: const AppText('إغلاق')),
          ],
        ),
      );
      if (confirmed != true || !_current) return;
    }
    await _mutate((repo) => repo.setStatus(widget.caseId, status));
  }

  Future<void> _restorePublication() async {
    var reason = '';
    final confirmed = await showActorDialog<bool>(context: context, ref: ref, builder: (dialog) => AlertDialog(
      scrollable: true,
      title: const AppText('رفع إيقاف النشر'),
      content: TextField(maxLength: 2000, maxLines: 3,
        decoration: (const InputDecoration(labelText: 'السبب الذي سيصل لصاحب الحساب')).localized(context),
        onChanged: (value) => reason = value.trim()),
      actions: [
        TextButton(onPressed: () => Navigator.pop(dialog), child: const AppText('إلغاء')),
        FilledButton(onPressed: () {
          if (reason.length >= 3) Navigator.pop(dialog, true);
        }, child: const AppText('رفع الإيقاف')),
      ],
    ));
    if (confirmed != true || !_current) return;
    try {
      await ref.read(supportRepositoryProvider).restorePublication(widget.caseId, reason);
      if (mounted && _current) {
        ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: AppText('تم رفع إيقاف النشر.')));
      }
    } catch (error) {
      if (_current) _reportError(error);
    }
  }

  Future<void> _suggestReply() async {
    if (_mutating || !_current) return;
    setState(() => _mutating = true);
    try {
      final data = await ref.read(supportRepositoryProvider).suggestReply(widget.caseId);
      final reply = data['reply']?.toString().trim();
      if (!mounted || !_scope.isCurrent || reply == null || reply.isEmpty) return;
      if (_composer.text.trim().isNotEmpty) {
        final replace = await showActorDialog<bool>(
          context: context, ref: ref,
          builder: (dialog) => AlertDialog(
            title: const AppText('استبدال نص الرد؟'),
            content: Text(reply),
            actions: [
              TextButton(onPressed: () => Navigator.pop(dialog, false), child: const AppText('إلغاء')),
              FilledButton(onPressed: () => Navigator.pop(dialog, true), child: const AppText('استخدام الرد')),
            ],
          ),
        );
        if (replace != true || !_current) return;
      }
      _composer.text = reply;
    } catch (error) {
      if (_current) _reportError(error);
    } finally {
      if (_current) setState(() => _mutating = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    ref.watch(accountRequestScopeProvider);
    if (!_current) return const SizedBox.shrink();
    final actor = ref.watch(authControllerProvider).asData?.value?.id;
    final details = _details;
    final canReply = details?.summary.isClosed == false;
    final colors = Theme.of(context).colorScheme;
    final name = details?.requesterName ?? widget.requesterName ??
        details?.summary.subject ?? 'محادثة الدعم';
    final listingId = details?.summary.targetType == 'listing'
        ? details?.summary.targetId : null;
    final linkedCollection = details?.summary.targetType == 'receivable_followup';
    return MessagingSystemNavigation(child: AppDirectionality(

      child: Scaffold(
        backgroundColor: colors.surfaceContainerLow,
        appBar: AppBar(
          titleSpacing: 0,
          title: linkedCollection ? Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(name, style: Theme.of(context).textTheme.titleSmall,
              maxLines: 1, overflow: TextOverflow.ellipsis),
            AppText('محادثة الدعم', style: Theme.of(context).textTheme.bodySmall),
          ]) : Row(children: [
            MessageParticipantAvatar(userId: details?.requesterId ?? widget.caseId, radius: 17),
            const SizedBox(width: 8),
            Flexible(child: Text(name, maxLines: 1, overflow: TextOverflow.ellipsis,
              style: Theme.of(context).textTheme.titleSmall)),
          ]),
          actions: [
            if (details != null) PopupMenuButton<String>(
              tooltip: 'خيارات المحادثة',
              enabled: !_mutating,
              onSelected: (action) {
                switch (action) {
                  case 'refresh': unawaited(_refresh());
                  case 'note': unawaited(_addNote());
                  case 'suggest': unawaited(_suggestReply());
                  case 'restore_publication': unawaited(_restorePublication());
                  default: unawaited(_setStatus(action));
                }
              },
              itemBuilder: (_) => [
                const PopupMenuItem(value: 'refresh', child: AppText('تحديث المحادثة')),
                if (details.summary.targetType == 'publication_hold' &&
                    ref.read(authControllerProvider).asData?.value?.hasPermission('users.manage_status') == true)
                  const PopupMenuItem(value: 'restore_publication', child: AppText('رفع إيقاف النشر')),
                if (canReply) ...[
                  const PopupMenuItem(value: 'suggest', child: AppText('اقتراح رد')),
                  const PopupMenuItem(value: 'note', child: AppText('ملاحظة داخلية')),
                  const PopupMenuItem(value: 'waiting_requester', child: AppText('بانتظار المستخدم')),
                  const PopupMenuItem(value: 'resolved', child: AppText('إغلاق المحادثة')),
                ],
              ],
            ),
          ],
        ),
        body: details == null
            ? _error == null
                ? const AppLoadingState(label: 'جارٍ تحميل المحادثة…')
                : AppErrorState(title: 'تعذّر تحديث المحادثة', message: _error!, onRetry: _refresh)
            : Column(children: [
                if (_error case final error?)
                  AppRefreshStatus(loading: _refreshing, error: error, onRetry: _refresh),
                if (listingId != null)
                  ListTile(dense: true, leading: const Icon(Icons.home_outlined),
                    title: Text(details.targetPreview?['title']?.toString() ?? '${context.uiText('إعلان رقم')} $listingId')),
                if (linkedCollection)
                  if (details.targetPreview case final preview?)
                    _LinkedReceivableBanner(preview: preview),
                Expanded(child: ListView.builder(
                  reverse: true,
                  padding: const EdgeInsets.all(14),
                  itemCount: details.messages.length,
                  itemBuilder: (_, index) {
                    final message = details.messages[details.messages.length - 1 - index];
                    if (message.isInternal) {
                      return Card(
                        key: ValueKey(message.id),
                        color: colors.secondaryContainer,
                        child: ListTile(dense: true, title: const AppText('ملاحظة داخلية'),
                          subtitle: Text(message.body)),
                      );
                    }
                    return ConversationMessageBubble(
                      key: ValueKey(message.id),
                      body: message.body,
                      mine: message.actorUserId == actor && actor != null,
                      createdAt: message.createdAt,
                      afterBody: message.attachments.isEmpty ? null : Column(
                        children: [for (final file in message.attachments)
                          SupportAttachmentButton(caseId: widget.caseId, file: file, staff: true)],
                      ),
                    );
                  },
                )),
                if (_sendError case final error?)
                  Padding(
                    padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 4),
                    child: Text(error, style: TextStyle(color: colors.error)),
                  ),
                if (canReply)
                  ConversationComposer(
                    controller: _composer,
                    enabled: !_mutating || _sending,
                    sending: _sending,
                    maxLength: 5000,
                    sendKey: const ValueKey('staff-customer-chat-send'),
                    onSend: _send,
                  )
                else
                  const SafeArea(top: false, child: ListTile(title: AppText('المحادثة مغلقة'))),
              ]),
      ),
    ));
  }
}

class _LinkedReceivableBanner extends StatelessWidget {
  const _LinkedReceivableBanner({required this.preview});

  final Map<String, dynamic> preview;

  @override
  Widget build(BuildContext context) {
    final taskId = preview['task_id'];
    final amount = preview['remaining_amount'];
    final currency = preview['currency'];
    final colors = Theme.of(context).colorScheme;
    return Container(
      margin: const EdgeInsets.fromLTRB(14, 11, 14, 2),
      padding: const EdgeInsets.all(11),
      decoration: BoxDecoration(
        color: colors.primaryContainer,
        border: Border.all(color: colors.outlineVariant),
        borderRadius: BorderRadius.circular(10),
      ),
      child: Row(children: [
        Expanded(child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          const AppStatusBadge(label: 'متابعة مستحق', tone: AppStatusTone.info),
          const SizedBox(height: 5),
          Text(preview['title']?.toString() ?? context.uiText('مستحق المنصة'),
            style: const TextStyle(fontWeight: FontWeight.w700)),
          if (amount != null && currency is String)
            Text(moneyLabel(amount, currency), style: TextStyle(color: colors.onSurfaceVariant)),
        ])),
        if (taskId is int && taskId > 0)
          TextButton(
            onPressed: () => context.push('/support/workspace/tasks/$taskId'),
            child: const AppText('فتح المهمة'),
          ),
      ]),
    );
  }
}
