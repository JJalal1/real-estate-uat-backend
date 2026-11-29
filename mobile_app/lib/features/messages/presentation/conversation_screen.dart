import 'dart:async';
import 'package:dio/dio.dart';
import '../../../core/offline/offline_connection.dart';
import '../data/message_outbox.dart';
import 'pending_message_card.dart';
import 'package:flutter/material.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/network/api_error_message.dart';
import '../../../core/theme/messaging_system_navigation.dart';
import '../../../core/widgets/app_components.dart';
import 'message_thread_card.dart';
import 'conversation_profile_navigation.dart';
import '../../broker/presentation/broker_activity.dart';
import '../data/message_repository.dart';
import '../data/message_typing_repository.dart';
import '../data/unread_inbox_repository.dart';
import '../../community/presentation/community_dialogs.dart';
import '../../account/data/account_safety_repository.dart';
import '../../account/data/auth_controller.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../domain/message_models.dart';
import 'conversation_typing_session.dart';

class ConversationScreen extends ConsumerWidget {
  const ConversationScreen({required this.threadId, this.propertyId, super.key});
  final int threadId;
  final int? propertyId;
  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final user = ref.watch(authControllerProvider).asData?.value;
    return ActorBoundPage(title: 'المحادثة', builder: (_) =>
      _ConversationBody(key: ValueKey((user?.id, threadId, propertyId)), threadId: threadId, propertyId: propertyId));
  }
}
class _ConversationBody extends ConsumerStatefulWidget {
  const _ConversationBody({required this.threadId, this.propertyId, super.key});
  final int threadId;
  final int? propertyId;
  @override
  ConsumerState<_ConversationBody> createState() => _ConversationScreenState();
}

class _ConversationScreenState extends ConsumerState<_ConversationBody> with WidgetsBindingObserver {
  final _controller = TextEditingController();
  final _composerFocus = FocusNode();
  MessageThreadDetails? _details;
  bool _loading = true;
  bool _loadingOlder = false;
  bool _refreshingMessages = false;
  bool _sending = false;
  bool _calling = false;
  bool _blocking = false;
  int _loadGeneration = 0;
  String? _error;
  late final AccountRequestScope _scope;
  late final ConversationTypingSession _typing;
  bool _foreground = false;
  bool _routeCurrent = false;
  bool _peerTyping = false;
  bool _closing = false;
  int _presencePollsWithoutCursor = 0;

  void _chooseQuickReply(String text) {
    if (_sending) return;
    final current = _controller.text.trim();
    final candidate = current.isEmpty ? text : '$current\n$text';
    if (candidate.length > 2000) {
      ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('اختصر الرسالة الحالية قبل إضافة الرد السريع.'))); return;
    }
    _controller.value = TextEditingValue(text: candidate, selection: TextSelection.collapsed(offset: candidate.length));
  }

  @override
  void initState() {
    super.initState();
    _scope = ref.read(accountRequestScopeProvider);
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final threadId = widget.threadId;
    final typingRepository = ref.read(messageTypingRepositoryProvider);
    _typing = ConversationTypingSession(
      readPeer: () async {
        late final ({bool typing, int? lastMessageId}) activity;
        try {
          activity = await typingRepository.read(threadId);
        } on DioException catch (error) {
          if ({401, 403, 404}.contains(error.response?.statusCode) &&
              _canRefreshVisible) {
            await _load(quiet: true);
          }
          rethrow;
        }
        final latest = activity.lastMessageId;
        if (_canRefreshVisible) {
          if (latest != null) {
            _presencePollsWithoutCursor = 0;
            if ((_details?.messages.lastOrNull?.id ?? 0) < latest) {
              await _load(quiet: true);
            }
          } else if (++_presencePollsWithoutCursor >= 4) {
            // Older servers report typing without a message cursor.
            _presencePollsWithoutCursor = 0;
            await _load(quiet: true);
          }
        }
        return activity.typing;
      },
      setTyping: (typing) => typingRepository.setTyping(threadId, typing),
      isCurrent: () => _scope.isCurrent && epoch == Stage6SecureSessionStore.instance.sessionEpoch,
      onPeerChanged: (typing) {
        if (mounted && !_closing) setState(() => _peerTyping = typing);
      },
    );
    _foreground = WidgetsBinding.instance.lifecycleState == AppLifecycleState.resumed;
    WidgetsBinding.instance.addObserver(this);
    _composerFocus.addListener(() {
      if (!_composerFocus.hasFocus) _typing.stop();
    });
    ref.listenManual(messageDataRevisionProvider, (_, __) {
      if (mounted && _scope.isCurrent) Future.microtask(_load);
    });
    ref.listenManual(offlineResumeRevisionProvider, (_, __) {
      if (mounted && _scope.isCurrent) Future.microtask(_load);
    });
    ref.listenManual(offlineConnectionProvider, (previous, connection) {
      _syncTypingAvailability();
      if (previous != connection && connection == OfflineConnection.online) _refreshVisible();
    });
    Future.microtask(_load);
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final wasCurrent = _routeCurrent;
    _routeCurrent = ModalRoute.isCurrentOf(context) ?? true;
    _syncTypingAvailability();
    if (!wasCurrent && _routeCurrent) _refreshVisible();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    _foreground = state == AppLifecycleState.resumed;
    _syncTypingAvailability();
    if (_foreground) _refreshVisible();
  }

  bool get _canRefreshVisible => mounted && !_closing && _routeCurrent &&
      _foreground && _scope.isCurrent && !_refreshingMessages && !_loading &&
      _details != null &&
      ref.read(offlineConnectionProvider) == OfflineConnection.online;

  void _refreshVisible() {
    if (!_canRefreshVisible) return;
    Future.microtask(() {
      if (_canRefreshVisible) _load(quiet: true);
    });
  }

  void _syncTypingAvailability() {
    _typing.setActive(_foreground && _routeCurrent && _scope.isCurrent &&
        _details?.thread.canSend == true && _error == null &&
        ref.read(offlineConnectionProvider) == OfflineConnection.online);
  }

  @override
  void dispose() {
    _closing = true;
    _typing.dispose();
    WidgetsBinding.instance.removeObserver(this);
    _composerFocus.dispose();
    _controller.dispose();
    super.dispose();
  }

  Future<void> _load({bool quiet = false}) async {
    if (!mounted || !_scope.isCurrent) return;
    final generation = ++_loadGeneration;
    _refreshingMessages = true;
    if (!quiet) setState(() { _loading = true; _error = null; });
    try {
      final details =
          await ref.read(messageRepositoryProvider).details(widget.threadId, propertyId: widget.propertyId);
      if (!mounted || !_scope.isCurrent || generation != _loadGeneration)
        { return; }
      setState(() {
        final previous = _details;
        final first = details.messages.firstOrNull?.id;
        if (previous != null && details.hasMore && first != null &&
            previous.messages.any((item) => item.id == first)) {
          _details = MessageThreadDetails(thread: details.thread,
            messages: [...previous.messages.where((item) => item.id < first), ...details.messages],
            hasMore: previous.hasMore, nextBeforeId: previous.nextBeforeId);
        } else {
          _details = details;
        }
        _loading = false;
        _error = null;
      });
      _syncTypingAvailability();
      // Loading the newest page advances the server's read marker.
      ref.read(unreadInboxRevisionProvider.notifier).state++;
      // A received conversation must not wait for local outbox IO. The list
      // already hides pending rows whose client IDs are present in this receipt;
      // cleanup can finish independently without hiding authoritative messages.
      final actor = ref.read(authControllerProvider).asData?.value?.id;
      if (actor != null) {
        final received = details.messages.map((message) => message.clientMessageId).whereType<String>().toSet();
        for (final id in {details.thread.id, widget.threadId}) {
          unawaited(ref.read(messageOutboxProvider(actor).notifier).reconcile(id, received).catchError((Object _) {}));
        }
      }
    } catch (error) {
      if (!mounted || !_scope.isCurrent || generation != _loadGeneration) return;
      if (quiet && isTransientApiFailure(error)) return;
      setState(() {
        if (!isTransientApiFailure(error)) _details = null;
        _loading = false;
        _error = friendlyApiError(error);
      });
      _syncTypingAvailability();
    } finally {
      if (generation == _loadGeneration) _refreshingMessages = false;
    }
  }

  Future<void> _loadOlder() async {
    if (!mounted || !_scope.isCurrent) return;
    final current = _details;
    final beforeId = current?.nextBeforeId;
    if (current == null || !current.hasMore || beforeId == null || _loadingOlder) {
      return;
    }
    setState(() => _loadingOlder = true);
    try {
      final older = await ref
          .read(messageRepositoryProvider)
          .details(widget.threadId, beforeId: beforeId, propertyId: widget.propertyId);
      final latest = _details;
      if (!mounted || !_scope.isCurrent || latest == null || latest.nextBeforeId != beforeId) return;
      final byId = <int, PrivateMessageItem>{
        for (final item in older.messages) item.id: item,
        for (final item in latest.messages) item.id: item,
      };
      final merged = byId.values.toList()
        ..sort((a, b) => a.id.compareTo(b.id));
      setState(() {
        _details = MessageThreadDetails(
          thread: latest.thread,
          messages: merged,
          hasMore: older.hasMore,
          nextBeforeId: older.nextBeforeId,
        );
      });
    } catch (error) {
      if (mounted && _scope.isCurrent) {
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(friendlyApiError(error))));
      }
    } finally {
      if (mounted && _scope.isCurrent) setState(() => _loadingOlder = false);
    }
  }

  Future<void> _send() async {
    if (!mounted || !_scope.isCurrent) return;
    final text = _controller.text.trim();
    if (text.isEmpty || _sending || _loading || _blocking || _error != null || _details?.thread.canSend != true) return;
    final actor = ref.read(authControllerProvider).asData?.value?.id;
    if (actor == null ) return;
    _typing.stop();
    setState(() => _sending = true);
    try {
      await ref.read(messageOutboxProvider(actor).notifier)
          .enqueue('thread', _details!.thread.id, text, label: _details?.thread.otherUserName, propertyId: widget.propertyId);
      if (!mounted || !_scope.isCurrent) return;
      _controller.clear();
    } catch (error) {
      if (mounted && _scope.isCurrent) { ScaffoldMessenger.of(context).showSnackBar(SnackBar(
            content: Text(
                'تعذر حفظ الرسالة على الجهاز. النص باقٍ؛ أعد المحاولة.'))); }
        } finally {
      if (mounted && _scope.isCurrent) setState(() => _sending = false);
    }
  }


  Future<void> _callAdvertiser() async {
    if (!mounted || !_scope.isCurrent) return;
    if (_calling) return;
    setState(() => _calling = true);
    try {
      final call =
          await ref.read(messageRepositoryProvider).startExternalCall(widget.threadId, propertyId: widget.propertyId ?? _details?.thread.propertyId);
      if (!mounted || !_scope.isCurrent) return;
      ref.read(messageDataRevisionProvider.notifier).state++;
      final uri = Uri(scheme: 'tel', path: call.phone);
      final launched =
          await launchUrl(uri, mode: LaunchMode.externalApplication);
      if (!launched && mounted && _scope.isCurrent) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('تعذر فتح تطبيق الهاتف على هذا الجهاز.')),
        );
      }
      if (mounted && _scope.isCurrent) await _load();
    } catch (error) {
      if (mounted && _scope.isCurrent) {
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(friendlyApiError(error))));
      }
    } finally {
      if (mounted && _scope.isCurrent) setState(() => _calling = false);
    }
  }

  Future<void> _changeBlock() async {
    if (!mounted || !_scope.isCurrent) return;
    final thread = _details?.thread;
    if (thread == null || thread.otherUserId <= 0 || _blocking) return;
    final repo = ref.read(accountSafetyRepositoryProvider);
    final block = !thread.blockedByMe;
    final confirmed = await showActorDialog<bool>(context: context, ref: ref, builder: (dialog) => AlertDialog(
      scrollable: true, title: Text(block ? 'حظر هذا الحساب؟' : 'إلغاء الحظر؟'),
      content: Text(block ? 'ستتوقف الرسائل الجديدة بينكما. تبقى المحادثة السابقة وإمكانية البلاغ محفوظة.' : 'يمكن استئناف الرسائل الجديدة إذا كانت متاحة لدى الطرف الآخر.'),
      actions: [TextButton(onPressed: () => Navigator.pop(dialog, false), child: const Text('إلغاء')),
        FilledButton(onPressed: () => Navigator.pop(dialog, true), child: Text(block ? 'حظر' : 'إلغاء الحظر'))]));
    if (confirmed != true || !mounted || !_scope.isCurrent) return;
    setState(() => _blocking = true);
    try {
      await repo.setBlocked(thread.otherUserId, block);
      if (!mounted || !_scope.isCurrent) return;
      ref.read(messageDataRevisionProvider.notifier).state++;
      await _load();
    } catch (error) {
      if (mounted && _scope.isCurrent) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(friendlyApiError(error))));
    } finally { if (mounted && _scope.isCurrent) setState(() => _blocking = false); }
  }

  Future<void> _report(MessageThreadSummary thread) async {
    if (!mounted || !_scope.isCurrent) return;
    final input = await showCommunityReportDialog(context, ref: ref, label: 'المحادثة',
      target: thread.otherUserName, property: thread.reportedId == thread.operationalId ? thread.propertyTitle : null, conversation: true);
    if (input == null) return;
    try {
      if (!mounted || !_scope.isCurrent) return;
      final report = await ref.read(messageRepositoryProvider).report(thread.reportedId,
        reason: input.reason, details: input.details, attachment: input.attachment);
      if (mounted && _scope.isCurrent) {
        await showReportReceipt(context, ref: ref,
        caseId: report.supportCaseId ?? 0, reference: report.reference);
      }
    } catch (error) {
      if (mounted && _scope.isCurrent) {
        ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(friendlyApiError(error))));
      }
    } finally {
      await clearReportEvidence(input.attachment);
    }
  }

  @override
  Widget build(BuildContext context) {
    final thread = _details?.thread;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final title = Row(mainAxisSize: MainAxisSize.min, children: [
      if (thread != null) ...[
        MessageParticipantAvatar(userId: thread.otherUserId, imageUrl: thread.otherUserAvatarUrl, radius: 17),
        const SizedBox(width: 6),
      ],
      Flexible(child: Text(thread?.otherUserName ?? 'محادثة', maxLines: 1,
        overflow: TextOverflow.ellipsis, style: theme.textTheme.titleSmall)),
    ]);
    final page = Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        backgroundColor: scheme.surfaceContainerLow,
        appBar: AppBar(
            titleSpacing: 0,
            title: thread != null && thread.otherUserId > 0
                ? MessageProfileLink(
                    key: const ValueKey('conversation-profile-header'),
                    name: thread.otherUserName,
                    onTap: () => openConversationParticipantProfile(context, ref, widget.threadId),
                    child: SizedBox(height: 48, child: title),
                  )
                : title,
            actions: [
              if (thread?.canCallAdvertiser == true)
                IconButton(
                    onPressed: _calling ? null : _callAdvertiser,
                    tooltip: 'اتصال بالمعلن',
                    icon: _calling
                        ? const SizedBox(
                            width: 18,
                            height: 18,
                            child: CircularProgressIndicator(strokeWidth: 2))
                        : const EbrokerIcon(Icons.phone_outlined)),
              if (thread != null) ...[
                PopupMenuButton<String>(tooltip: 'أمان المحادثة', enabled: !_blocking,
                  icon: const Icon(Icons.shield_outlined),
                  itemBuilder: (_) => [
                    const PopupMenuItem(value: 'report', child: Text('بلاغ')),
                    if (thread.otherUserId > 0) PopupMenuItem(value: 'block',
                      child: Text(thread.blockedByMe ? 'إلغاء الحظر' : 'حظر الحساب')),
                    const PopupMenuItem(value: 'refresh', child: Text('تحديث')),
                  ],
                  onSelected: (action) {
                    if (!_scope.isCurrent) return;
                    switch (action) {
                      case 'report': _report(thread);
                      case 'block': _changeBlock();
                      case 'refresh': _load();
                    }
                  }),
                BrokerConversationTools(thread: thread, compact: true),
              ],
            ]),
        body: Column(children: [
          if (_details != null && (_loading || _error != null)) AppRefreshStatus(loading: _loading, error: _error, onRetry: _load),
          if (!_loading && thread?.canSend == false) Padding(padding: const EdgeInsets.all(12), child: Text(thread!.blockedByMe
            ? 'هذا الحساب محظور لديك. تبقى المحادثة السابقة محفوظة.' : 'الرسائل الجديدة غير متاحة حاليًا. يبقى تاريخ المحادثة والبلاغ متاحين.')),
          if (_blocking) const LinearProgressIndicator(),
          Expanded(
            child: _loading && _details == null
                ? const AppLoadingState(label: 'جارٍ تحميل المحادثة…')
                : _error != null && _details == null
                    ? AppErrorState(message: _error!, onRetry: _load)
                    : _messageList(),
          ),
          if (_peerTyping && thread?.canSend == true)
            const Align(alignment: Alignment.centerRight, child: _TypingIndicator()),
          SafeArea(
              top: false,
              child: Padding(
                  padding: const EdgeInsets.all(10),
                  child: Row(children: [
                    PopupMenuButton<String>(tooltip: 'ردود سريعة', enabled: !_sending && !_loading && _error == null && thread?.canSend == true,
                      icon: const EbrokerIcon(Icons.quickreply_outlined, size: 22),
                      onSelected: _chooseQuickReply,
                      itemBuilder: (_) => [
                        if (thread?.canManageCustomer == true && thread?.isPropertyUnavailable != true) const PopupMenuItem(value: 'العقار متاح حاليًا. هل يناسبك تحديد موعد للمعاينة؟', child: Text('العقار متاح')),
                        const PopupMenuItem(value: 'متى يناسبك موعد المعاينة؟', child: Text('تنسيق زيارة العقار')),
                        const PopupMenuItem(value: 'شكرًا لتواصلك. سأراجع التفاصيل وأرد عليك.', child: Text('سأرد عليك')),
                        const PopupMenuItem(value: 'شكرًا لك. هل ما زلت مهتمًا بهذا العقار؟', child: Text('متابعة الاهتمام')),
                      ]),
                    Expanded(
                        child: TextField(
                            controller: _controller,
                            focusNode: _composerFocus,
                            enabled: thread?.canSend == true && !_sending && !_blocking,
                            minLines: 1,
                            maxLines: 4,
                            maxLength: 2000,
                            decoration:
                                const InputDecoration(hintText: 'اكتب رسالة...'),
                            onChanged: (text) => _typing.edited(text.trim().isNotEmpty),
                            onSubmitted: (_) => _send())),
                    const SizedBox(width: 8),
                    IconButton.filled(
                        key: const ValueKey('broker-conversation-send'),
                        tooltip: 'إرسال الرسالة',
                        style: IconButton.styleFrom(fixedSize: const Size(46, 46),
                          backgroundColor: scheme.primary,
                          foregroundColor: scheme.onPrimary,
                          shape: const CircleBorder()),
                        onPressed: _sending || _blocking || _error != null || thread?.canSend != true ? null : _send,
                        icon: _sending
                            ? const SizedBox(
                                width: 20,
                                height: 20,
                                child:
                                    CircularProgressIndicator(strokeWidth: 2))
                            : const Icon(Icons.send_rounded, textDirection: TextDirection.rtl)),
                  ]))),
        ]),
      ),
    );
    return MessagingSystemNavigation(child: page);
  }

  Widget _messageList() {
    final details = _details;
    final scheme = Theme.of(context).colorScheme;
    final darkMode = scheme.brightness == Brightness.dark;
    final messages = details?.messages ?? const <PrivateMessageItem>[];
    final actor = ref.watch(authControllerProvider).asData?.value?.id;
    final threadIds = {widget.threadId, if (details != null) details.thread.id};
    final deliveredIds = messages.map((message) => message.clientMessageId).whereType<String>().toSet();
    final pending = actor == null
        ? <PendingMessage>[]
        : ref
            .watch(messageOutboxProvider(actor))
            .where((m) =>
                threadIds.contains(m.threadId ?? (m.target == 'thread' ? m.targetId : null)) &&
                !deliveredIds.contains(m.id))
            .toList()
            .reversed
            .toList();
    if (messages.isEmpty&& pending.isEmpty) return const Center(child: Text('ابدأ المحادثة برسالة محترمة وواضحة.'));
    final hasOlder = details?.hasMore == true;
    return ListView.builder(
      reverse: true,
      padding: const EdgeInsets.all(14),
      itemCount: pending.length + messages.length + (hasOlder ? 1 : 0),
      itemBuilder: (context, index) {
        if (index < pending.length)
          { return PendingMessageCard(actor: actor!, message: pending[index]); }
        index -= pending.length;
        if (hasOlder && index == messages.length) {
          return Center(
            child: TextButton.icon(
              onPressed: _loadingOlder ? null : _loadOlder,
              icon: _loadingOlder
                  ? const SizedBox(
                      width: 16,
                      height: 16,
                      child: CircularProgressIndicator(strokeWidth: 2))
                  : const EbrokerIcon(Icons.history),
              label: const Text('تحميل رسائل أقدم'),
            ),
          );
        }
        final item = messages[messages.length - 1 - index];
        final createdAt = item.createdAt?.toLocal();
        final time = createdAt == null
            ? null
            : '${createdAt.hour.toString().padLeft(2, '0')}:${createdAt.minute.toString().padLeft(2, '0')}';
        if (item.isCallStarted) {
          return Align(
            alignment: AlignmentDirectional.center,
            child: Container(
              constraints: const BoxConstraints(maxWidth: 330),
              margin: const EdgeInsets.only(bottom: 10),
              padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
              decoration: BoxDecoration(
                color: Theme.of(context).colorScheme.surfaceContainerLow,
                borderRadius: BorderRadius.circular(8),
              ),
              child: Column(mainAxisSize: MainAxisSize.min, children: [
                if (item.listingPreview case final listing?) ...[
                  _ConversationListingPreview(listing: listing),
                  const SizedBox(height: 8),
                ],
                Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  const EbrokerIcon(Icons.phone_in_talk_outlined, size: 20),
                  const SizedBox(width: 8),
                  Flexible(
                    child: Text(
                      item.isMine
                          ? 'بدأت اتصالاً بالمعلن'
                          : 'بدأ الطرف الآخر اتصالاً هاتفياً',
                      style: const TextStyle(fontWeight: FontWeight.w700),
                    ),
                  ),
                  if (time != null) ...[
                    const SizedBox(width: 8),
                    Text(time, style: Theme.of(context).textTheme.labelSmall?.copyWith(color: Theme.of(context).colorScheme.onSurfaceVariant)),
                  ],
                ],
                ),
              ]),
            ),
          );
        }
        final fill = item.isMine
            ? darkMode ? scheme.primaryContainer : scheme.primary
            : scheme.surface;
        final textColor = item.isMine
            ? darkMode ? scheme.onPrimaryContainer : scheme.onPrimary
            : scheme.onSurface;
        return Align(
          alignment: item.isMine
              ? AlignmentDirectional.centerEnd
              : AlignmentDirectional.centerStart,
          child: Container(
            constraints: BoxConstraints(maxWidth: MediaQuery.sizeOf(context).width * 0.74),
            margin: const EdgeInsets.only(bottom: 8),
            padding: const EdgeInsets.all(12),
            decoration: BoxDecoration(
                color: fill,
                border: Border.all(color: scheme.outlineVariant, width: .5),
                borderRadius: BorderRadius.circular(8)),
            child:
                Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
              if (item.listingPreview case final listing?) ...[
                _ConversationListingPreview(listing: listing),
                if (item.body.isNotEmpty) const SizedBox(height: 8),
              ],
              if (item.body.isNotEmpty) Text(item.body, style: TextStyle(fontSize: 14, height: 1.3, color: textColor)),
              if (time != null) ...[
                const SizedBox(height: 4),
                Text(time, style: Theme.of(context).textTheme.labelSmall?.copyWith(color: item.isMine ? textColor : scheme.onSurfaceVariant)),
              ],
            ]),
          ),
        );
      },
    );
  }
}

class _ConversationListingPreview extends StatelessWidget {
  const _ConversationListingPreview({required this.listing});
  final MessageListingPreview listing;

  @override
  Widget build(BuildContext context) {
    final color = Theme.of(context).colorScheme;
    final image = listing.thumbnailUrl;
    final placeholder = ColoredBox(color: color.surfaceContainerHighest,
      child: Icon(Icons.home_outlined, color: color.onSurfaceVariant));
    return Material(color: color.surfaceContainerLow, borderRadius: BorderRadius.circular(8),
      clipBehavior: Clip.antiAlias,
      child: InkWell(key: ValueKey('conversation-property-${listing.id}'),
        onTap: () => context.push('/properties/${listing.id}'),
        child: Padding(padding: const EdgeInsets.all(7), child: Row(mainAxisSize: MainAxisSize.min,
          children: [
            ClipRRect(borderRadius: BorderRadius.circular(5), child: SizedBox.square(dimension: 54,
              child: image == null ? placeholder : Image.network(image, fit: BoxFit.cover,
                errorBuilder: (_, __, ___) => placeholder))),
            const SizedBox(width: 8),
            Flexible(child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(listing.title, maxLines: 2, overflow: TextOverflow.ellipsis,
                style: Theme.of(context).textTheme.labelLarge?.copyWith(color: color.onSurface)),
              if (listing.excerpt case final excerpt?) Text(excerpt, maxLines: 2,
                overflow: TextOverflow.ellipsis, style: Theme.of(context).textTheme.bodySmall),
              const SizedBox(height: 4),
              Text('عرض الإعلان', style: Theme.of(context).textTheme.labelMedium?.copyWith(
                color: color.primary, decoration: TextDecoration.underline,
              )),
            ])),
          ]))));
  }
}

class _TypingIndicator extends StatefulWidget {
  const _TypingIndicator();

  @override
  State<_TypingIndicator> createState() => _TypingIndicatorState();
}

class _TypingIndicatorState extends State<_TypingIndicator> with SingleTickerProviderStateMixin {
  late final AnimationController _motion = AnimationController(
      vsync: this, duration: const Duration(milliseconds: 900));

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
    final scheme = Theme.of(context).colorScheme;
    return Semantics(
      key: const ValueKey('conversation-peer-typing'),
      label: 'الطرف الآخر يكتب',
      liveRegion: true,
      child: Container(
        margin: const EdgeInsets.only(right: 14),
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 7),
        decoration: BoxDecoration(color: scheme.surfaceContainerHighest, borderRadius: BorderRadius.circular(18)),
        child: AnimatedBuilder(animation: _motion, builder: (context, _) => Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            for (var i = 0; i < 3; i++)
              Container(width: 6, height: 6, margin: const EdgeInsets.symmetric(horizontal: 2),
                decoration: BoxDecoration(shape: BoxShape.circle,
                  color: scheme.onSurface.withValues(alpha: _motion.isAnimating &&
                    (_motion.value * 3).floor() != i ? .35 : .75))),
          ],
        )),
      ),
    );
  }
}
