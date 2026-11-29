import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/platform/client_request_key.dart';
import '../../../core/offline/offline_store.dart';
import '../../../core/widgets/app_components.dart';
import '../../../core/theme/messaging_system_navigation.dart';
import '../../messages/presentation/conversation_widgets.dart';
import '../../messages/presentation/message_thread_card.dart';
import 'support_customer_chat_screen.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/auth_controller.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../data/support_workspace_repository.dart';
import '../domain/support_workspace_models.dart';

final _staffContacts = FutureProvider.autoDispose<List<SupportStaffContact>>((ref) =>
    ref.watch(supportWorkspaceRepositoryProvider).staffContacts());

class SupportMessagesScreen extends ConsumerStatefulWidget {
  const SupportMessagesScreen(
      {super.key,
      this.manager = false,
      this.executive = false,
      this.actingAsAgent = false});

  final bool manager;
  final bool executive;
  final bool actingAsAgent;

  @override
  ConsumerState<SupportMessagesScreen> createState() =>
      _SupportMessagesScreenState();
}

class _SupportMessagesScreenState extends ConsumerState<SupportMessagesScreen> {
  late final AccountRequestScope _scope;
  List<SupportStaffThread> _internal = const [];
  List<SupportTaskItem> _cases = const [];
  int _page = 0;
  int _internalRevision = 0;
  int _caseRevision = 0;
  bool _more = false;
  bool _loadingInternal = true;
  bool _loadingCases = true;
  bool _opening = false;
  String? _error;
  String? _internalError;
  Timer? _poll;

  @override
  void initState() {
    super.initState();
    _scope = ref.read(accountRequestScopeProvider);
    if (!widget.executive) {
      ref.listenManual(supportWorkspaceRevisionProvider, (_, __) {
        unawaited(_loadCases(1));
      });
    }
    Future<void>.microtask(_refresh);
    _poll = Timer.periodic(const Duration(seconds: 12), (_) {
      final lifecycle = WidgetsBinding.instance.lifecycleState;
      if (!mounted || !_scope.isCurrent || _opening ||
          !TickerMode.of(context) ||
          ModalRoute.of(context)?.isCurrent != true ||
          lifecycle != null && lifecycle != AppLifecycleState.resumed) {
        return;
      }
      if (!_loadingInternal) unawaited(_loadInternal(silent: true));
      if (!widget.executive && !_loadingCases && _page <= 1) {
        unawaited(_loadCases(1, silent: true));
      }
    });
  }

  @override
  void dispose() {
    _poll?.cancel();
    super.dispose();
  }

  Future<void> _refresh() async {
    await Future.wait<void>([
      _loadInternal(),
      if (!widget.executive) _loadCases(1),
    ]);
  }

  Future<void> _loadInternal({bool silent = false}) async {
    if (!mounted || !_scope.isCurrent) return;
    final revision = ++_internalRevision;
    _loadingInternal = true;
    if (!silent) setState(() => _internalError = null);
    try {
      final rows = await ref.read(supportWorkspaceRepositoryProvider).staffThreads();
      if (!mounted || !_scope.isCurrent || revision != _internalRevision) return;
      setState(() {
        _internal = rows;
        _internalError = null;
        _loadingInternal = false;
      });
    } catch (error) {
      if (!mounted || !_scope.isCurrent || revision != _internalRevision) return;
      setState(() {
        if (!isTransientApiFailure(error)) _internal = const [];
        _internalError = friendlyApiError(error);
        _loadingInternal = false;
      });
    }
  }

  Future<void> _loadCases(int page, {bool silent = false}) async {
    if (!mounted || !_scope.isCurrent) return;
    final revision = ++_caseRevision;
    _loadingCases = true;
    if (!silent) setState(() => _error = null);
    try {
      final repo = ref.read(supportWorkspaceRepositoryProvider);
      final results = await repo.messages(
          page: page, actingAsAgent: widget.actingAsAgent);
      if (!mounted || !_scope.isCurrent || revision != _caseRevision) return;
      setState(() {
        _cases = <int, SupportTaskItem>{
          if (page > 1)
            for (final task in _cases) task.id: task,
          for (final task in results.items)
            task.id: task,
        }.values.toList();
        _page = page;
        _more = results.hasMore;
        _error = null;
        _loadingCases = false;
      });
    } catch (error) {
      if (!mounted || !_scope.isCurrent || revision != _caseRevision) return;
      setState(() {
        if (!isTransientApiFailure(error)) {
          _cases = const [];
          _page = 0;
          _more = false;
        }
        _loadingCases = false;
        _error = friendlyApiError(error);
      });
    }
  }

  Future<void> _open(Future<void> Function() open) async {
    if (_opening || !_scope.isCurrent) return;
    setState(() => _opening = true);
    try {
      await open();
      if (mounted && _scope.isCurrent) await _refresh();
    } catch (error) {
      if (mounted && _scope.isCurrent) {
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(friendlyApiError(error))));
      }
    } finally {
      if (mounted && _scope.isCurrent) setState(() => _opening = false);
    }
  }

  void _openContact(SupportStaffContact contact) {
    unawaited(_open(() async {
      final thread = await ref.read(supportWorkspaceRepositoryProvider).openStaffThread(
        memberId: contact.userId,
        teamId: contact.teamId,
        channel: contact.channel,
      );
      if (mounted && _scope.isCurrent) await context.push<void>('/support/internal/${thread.id}');
    }));
  }

  void _openCustomer(SupportTaskItem task) {
    final caseId = task.conversationCaseId;
    final actorId = ref.read(authControllerProvider).asData?.value?.id;
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    if (caseId == null || actorId == null) return;
    unawaited(_open(() => Navigator.of(context).push<void>(MaterialPageRoute(
      builder: (_) => ActorBoundPage(
        title: 'محادثة الدعم', actorId: actorId, sessionEpoch: epoch, requestScope: _scope,
        builder: (_) => SupportCustomerChatScreen(caseId: caseId, requesterName: task.requesterName),
      ),
    ))));
  }

  @override
  Widget build(BuildContext context) {
    ref.watch(accountRequestScopeProvider);
    if (!_scope.isCurrent) return const SizedBox.shrink();
    final contacts = ref.watch(_staffContacts);
    final customerBadge = _cases.fold(0, (count, task) => count + task.unreadReplies);
    final staffBadge = _internal.fold(0, (count, thread) => count + thread.unread);

    Widget tab(String title, int unread) => Tab(child: Badge.count(
      count: unread,
      isLabelVisible: unread > 0,
      child: Padding(padding: const EdgeInsets.symmetric(horizontal: 8), child: Text(title)),
    ));

    return Directionality(
      textDirection: TextDirection.rtl,
      child: DefaultTabController(
        length: widget.executive ? 1 : 2,
        child: Scaffold(
          appBar: const AppAppBar(title: 'الرسائل'),
          body: Column(children: [
            TabBar(tabs: [
              if (!widget.executive) tab('محادثات المستخدمين', customerBadge),
              tab('الفريق', staffBadge),
            ]),
            Expanded(child: TabBarView(children: [
              if (!widget.executive) _customerList(),
              _teamList(contacts),
            ])),
          ]),
        ),
      ),
    );
  }

  Widget _customerList() => RefreshIndicator(
    onRefresh: () => _loadCases(1),
    child: ListView(
      key: const PageStorageKey('support-customer-chats'),
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.all(12),
      children: [
        if (_loadingCases && _cases.isEmpty)
          const LinearProgressIndicator(semanticsLabel: 'جارٍ تحميل محادثات المستخدمين'),
        if (_error case final error?)
          AppRefreshStatus(loading: _loadingCases, error: error, onRetry: () => _loadCases(1)),
        if (!_loadingCases && _error == null && _cases.isEmpty)
          const Padding(padding: EdgeInsets.all(16), child: Text('لا توجد محادثات.')),
        for (final task in _cases)
          if (task.conversationCaseId != null)
            Padding(
              padding: const EdgeInsets.only(bottom: 8),
              child: MessageThreadCard(
                threadId: task.id,
                otherUserId: task.requesterUserId,
                otherUserName: task.requesterName ?? task.subject,
                lastMessagePreview: task.lastMessagePreview,
                lastMessageIsMine: task.lastMessageMine,
                lastMessageAt: task.lastMessageAt ?? task.lastActivityAt,
                unreadCount: task.unreadReplies,
                onTap: () => _openCustomer(task),
              ),
            ),
        if (_more) TextButton(
          onPressed: _loadingCases ? null : () => _loadCases(_page + 1),
          child: const Text('المزيد'),
        ),
      ],
    ),
  );

  Widget _teamList(AsyncValue<List<SupportStaffContact>> contacts) {
    final rows = contacts.asData?.value ?? const [];
    final started = {for (final thread in _internal)
      if (thread.canReply && thread.channel != 'collection' && thread.otherUserId != null)
        thread.otherUserId,
    };
    return RefreshIndicator(
      onRefresh: () async {
        ref.invalidate(_staffContacts);
        await _loadInternal();
      },
      child: ListView(
        key: const PageStorageKey('support-team-chats'),
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.all(12),
        children: [
          if ((_loadingInternal || contacts.isLoading) && _internal.isEmpty && rows.isEmpty)
            const LinearProgressIndicator(semanticsLabel: 'جارٍ تحميل مراسلات الفريق'),
          if (_internalError case final error?)
            AppRefreshStatus(loading: _loadingInternal, error: error, onRetry: _loadInternal),
          if (contacts.asError case final failure?)
            AppRefreshStatus(loading: false, error: friendlyApiError(failure.error),
              onRetry: () => ref.invalidate(_staffContacts)),
          if (!_loadingInternal && _internalError == null && contacts.hasValue &&
              rows.isEmpty && _internal.isEmpty)
            const Padding(padding: EdgeInsets.all(16), child: Text('لا توجد جهات متاحة للمراسلة.')),
          for (final thread in _internal)
            Padding(
              padding: const EdgeInsets.only(bottom: 8),
              child: MessageThreadCard(
                threadId: thread.id,
                otherUserId: thread.otherUserId,
                avatarUrl: thread.avatarUrl,
                otherUserName: thread.name,
                lastMessagePreview: thread.preview ?? (thread.canReply ? 'ابدأ محادثة' : 'مراسلة مؤرشفة'),
                lastMessageIsMine: thread.lastMessageMine,
                lastMessageAt: thread.lastMessageAt,
                unreadCount: thread.unread,
                onTap: () => _open(() => context.push<void>('/support/internal/${thread.id}')),
              ),
            ),
          for (final contact in rows)
            if (!started.contains(contact.userId))
              Padding(
                padding: const EdgeInsets.only(bottom: 8),
                child: MessageThreadCard(
                  threadId: contact.userId,
                  otherUserId: contact.userId,
                  avatarUrl: contact.avatarUrl,
                  otherUserName: contact.name,
                  lastMessagePreview: 'ابدأ محادثة',
                  lastMessageIsMine: false,
                  lastMessageAt: null,
                  unreadCount: 0,
                  onTap: () => _openContact(contact),
                ),
              ),
        ],
      ),
    );
  }
}

class SupportStaffChatScreen extends ConsumerStatefulWidget {
  const SupportStaffChatScreen(
      {super.key, required this.threadId, this.linkedTaskId});
  final int threadId;
  final int? linkedTaskId;

  @override
  ConsumerState<SupportStaffChatScreen> createState() =>
      _SupportStaffChatScreenState();
}

class _SupportStaffChatScreenState
    extends ConsumerState<SupportStaffChatScreen> {
  final _composer = TextEditingController();
  late final AccountRequestScope _scope;
  String _clientKey = newClientRequestKey();
  String? _pendingBody;
  SupportStaffThread? _thread;
  List<SupportStaffMessage> _older = const [];
  int? _linkedTask;
  late final OfflineStore _store;
  late final String _draftId;

  Future<void> _restoreDraft() async {
    final draft = await _store.read('outbox', _draftId, private: true);
    if (!mounted || !_scope.isCurrent || _composer.text.isNotEmpty || draft == null) return;
    if (draft['body'] is! String || draft['key'] is! String) return;
    setState(() {
      _composer.text = draft['body'] as String;
      _pendingBody = _composer.text;
      _clientKey = draft['key'] as String;
      _linkedTask = draft['task_id'] as int?;
    });
  }
  bool _loading = false, _sending = false, _more = true;
  Timer? _poll;
  String? _error;

  @override
  void initState() {
    super.initState();
    _scope = ref.read(accountRequestScopeProvider);
    _linkedTask = widget.linkedTaskId;
    _store = ref.read(offlineStoreProvider);
    _draftId = 'staff:${ref.read(authControllerProvider).asData?.value?.id}:${widget.threadId}';
    unawaited(_restoreDraft());
    Future<void>.microtask(_refresh);
    _poll = Timer.periodic(const Duration(seconds: 8), (_) {
      if (mounted && ModalRoute.of(context)?.isCurrent == true) {
        unawaited(_refresh(silent: true));
      }
    });
  }

  @override
  void dispose() {
    _poll?.cancel();
    _composer.dispose();
    super.dispose();
  }

  Future<void> _refresh({bool silent = false, bool older = false}) async {
    if (_sending || _loading || !_scope.isCurrent) return;
    _loading = true;
    try {
      final before = older
          ? (_older.isEmpty
              ? _thread?.messages.firstOrNull?.id
              : _older.first.id)
          : null;
      final thread = await ref
          .read(supportWorkspaceRepositoryProvider)
          .staffThread(widget.threadId, before: before);
      if (!mounted || !_scope.isCurrent) return;
      setState(() {
        if (older) {
          _older = [...thread.messages, ..._older];
          _more = thread.messages.length >= 50;
        } else {
          _thread = thread;
        }
        _error = null;
      });
    } catch (error) {
      if (!mounted || !_scope.isCurrent) return;
      if (!isTransientApiFailure(error)) {
        setState(() {
          _thread = null;
          _older = const [];
          _error = friendlyApiError(error);
        });
      } else if (!silent) {
        setState(() => _error = friendlyApiError(error));
      }
    } finally {
      _loading = false;
    }
  }

  Future<void> _send() async {
    if (_sending ||
        _loading ||
        !_scope.isCurrent ||
        _thread?.canReply != true ||
        _composer.text.trim().isEmpty) {
      return;
    }
    setState(() => _sending = true);
    final body = _composer.text.trim();
    if (_pendingBody != body) {
      _pendingBody = body;
      _clientKey = newClientRequestKey();
    }
    try {
      try {
        await _store.write('outbox', _draftId, {'body':body,'key':_clientKey,'task_id':_linkedTask},
            private: true, current: () => _scope.isCurrent);
      } catch (_) {}
      if (!mounted || !_scope.isCurrent) return;
      final data = await ref
          .read(supportWorkspaceRepositoryProvider)
          .sendStaffMessage(widget.threadId, body, _clientKey,
              taskId: _linkedTask);
      if (!mounted || !_scope.isCurrent) return;
      setState(() {
        _thread = data;
        _linkedTask = null;
        _pendingBody = null;
      });
      _composer.clear();
      unawaited(_store.forget('outbox', _draftId));
    } catch (error) {
      if (mounted && _scope.isCurrent) {
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(friendlyApiError(error))));
      }
    } finally {
      if (mounted && _scope.isCurrent) setState(() => _sending = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    ref.watch(accountRequestScopeProvider);
    if (!_scope.isCurrent) return const SizedBox.shrink();
    final user = ref.watch(authControllerProvider).asData?.value;
    final executive = user?.isPlatformOwner == true || user?.hasRole('super_admin') == true;
    final manager = executive || user?.hasRole('support_manager') == true;
    final thread = _thread;
    final colors = Theme.of(context).colorScheme;
    final messages = {
      for (final message in _older) message.id: message,
      for (final message in thread?.messages ?? const <SupportStaffMessage>[]) message.id: message,
    }.values.toList(growable: false).reversed;
    return MessagingSystemNavigation(child: Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        backgroundColor: colors.surfaceContainerLow,
        appBar: AppBar(
          titleSpacing: 0,
          title: Row(children: [
            if (thread != null) ...[
              MessageParticipantAvatar(userId: thread.otherUserId ?? thread.id,
                imageUrl: thread.avatarUrl, radius: 17),
              const SizedBox(width: 8),
            ],
            Flexible(child: Text(thread?.name ?? 'محادثة الفريق', maxLines: 1,
              overflow: TextOverflow.ellipsis, style: Theme.of(context).textTheme.titleSmall)),
          ]),
        ),
        body: thread == null
          ? _error != null
              ? AppErrorState(message: _error!, onRetry: _refresh)
              : const AppLoadingState(label: 'جارٍ تحميل المحادثة…')
          : Column(children: [
              if (_error case final error?)
                AppRefreshStatus(loading: _loading, error: error, onRetry: _refresh),
              Expanded(child: ListView(
                reverse: true,
                padding: const EdgeInsets.all(14),
                children: [
                  for (final message in messages)
                    ConversationMessageBubble(
                      key: ValueKey(message.id),
                      body: message.body,
                      mine: message.mine,
                      createdAt: message.createdAt,
                      afterBody: message.taskId == null ? null : TextButton.icon(
                        icon: const Icon(Icons.assignment_outlined),
                        onPressed: () {
                          final task = message.taskId!;
                          if (message.taskSourceType == 'receivable_followup') {
                            context.push('/support/workspace/tasks/$task${manager ? '?manager=1' : ''}');
                          } else {
                            context.push(executive
                              ? '/admin/general-manager/decisions/$task'
                              : '/support/workspace/tasks/$task?manager=1');
                          }
                        },
                        label: const Text('فتح الحالة'),
                      ),
                    ),
                  if (_more && thread.messages.length >= 50)
                    TextButton(
                      onPressed: () => _refresh(older: true),
                      child: const Text('تحميل رسائل أقدم'),
                    ),
                ],
              )),
              if (thread.canReply && _linkedTask != null)
                ListTile(
                  dense: true,
                  title: Text('مهمة #$_linkedTask'),
                  trailing: IconButton(
                    onPressed: _sending ? null : () => setState(() => _linkedTask = null),
                    icon: const Icon(Icons.close),
                  ),
                ),
              if (!thread.canReply)
                const SafeArea(top: false, child: ListTile(title: Text('مراسلة مؤرشفة'))),
              if (thread.canReply)
                ConversationComposer(
                  controller: _composer,
                  enabled: true,
                  sending: _sending,
                  maxLength: 4000,
                  onSend: _send,
                ),
            ]),
      ),
    ));
  }
}
