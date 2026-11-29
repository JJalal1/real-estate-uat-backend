import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/platform/client_request_key.dart';
import '../../../core/offline/offline_store.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/auth_controller.dart';
import '../data/support_workspace_repository.dart';
import '../domain/support_workspace_models.dart';

final _staffContacts = FutureProvider.autoDispose<List<Map<String, dynamic>>>((ref) =>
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
  }

  Future<void> _refresh() async {
    await Future.wait<void>([
      _loadInternal(),
      if (!widget.executive) _loadCases(1),
    ]);
  }

  Future<void> _loadInternal() async {
    if (!mounted || !_scope.isCurrent) return;
    final revision = ++_internalRevision;
    setState(() {
      _loadingInternal = true;
      _internalError = null;
    });
    try {
      final rows = await ref.read(supportWorkspaceRepositoryProvider).staffThreads();
      if (!mounted || !_scope.isCurrent || revision != _internalRevision) return;
      setState(() {
        _internal = rows;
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

  Future<void> _loadCases(int page) async {
    if (!mounted || !_scope.isCurrent) return;
    final revision = ++_caseRevision;
    setState(() {
      _loadingCases = true;
      _error = null;
    });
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

  Future<void> _openChannel({int? memberId, int? teamId}) async {
    if (_opening) return;
    setState(() => _opening = true);
    try {
      final thread =
          await ref.read(supportWorkspaceRepositoryProvider).openStaffThread(memberId: memberId, teamId: teamId);
      if (mounted && _scope.isCurrent) {
        await context.push<void>('/support/internal/${thread.id}');
        if (mounted) await _refresh();
      }
    } catch (error) {
      if (mounted && _scope.isCurrent) {
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(friendlyApiError(error))));
      }
    } finally {
      if (mounted && _scope.isCurrent) setState(() => _opening = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    ref.watch(accountRequestScopeProvider);
    if (!_scope.isCurrent) return const SizedBox.shrink();
    final contacts = widget.manager || widget.executive ? null : ref.watch(_staffContacts);
    return Scaffold(
      appBar: const AppAppBar(title: 'الرسائل'),
      body: RefreshIndicator(
              onRefresh: _refresh,
              child: ListView(
                physics: const AlwaysScrollableScrollPhysics(),
                padding: const EdgeInsets.all(12),
                children: [
                  if (widget.manager)
                    Card(
                        child: ListTile(
                            leading: const Icon(Icons.chat_bubble_outline),
                            title: const Text('مراسلة المدير العام'),
                            trailing: const Icon(Icons.chevron_left),
                            onTap: _opening ? null : () => _openChannel())),
                  const Text('مراسلات الفريق'),
                  if (contacts != null) contacts.when(
                    loading: () => const LinearProgressIndicator(),
                    error: (error, _) => ListTile(
                      title: const Text('تعذّر تحميل قائمة مديري الفريق'),
                      subtitle: Text(friendlyApiError(error)),
                      trailing: IconButton(icon: const Icon(Icons.refresh), tooltip: 'إعادة المحاولة',
                          onPressed: () => ref.invalidate(_staffContacts))),
                    data: (rows) => Column(children: [for (final row in rows) ListTile(
                      title: Text('مراسلة مدير ${row['team_name']}'), subtitle: Text(row['name'].toString()),
                      leading: const Icon(Icons.chat_bubble_outline),
                      onTap: _opening ? null : () => _openChannel(memberId: row['manager_id'] as int, teamId: row['team_id'] as int),
                    )]),
                  ),
                  if (_loadingInternal)
                    const LinearProgressIndicator(semanticsLabel: 'جارٍ تحميل مراسلات الفريق'),
                  if (_internalError case final problem?)
                    ListTile(
                      title: const Text('تعذّر تحميل مراسلات الفريق'),
                      subtitle: Text(problem),
                      trailing: IconButton(tooltip: 'إعادة المحاولة',
                        onPressed: _loadInternal, icon: const Icon(Icons.refresh)),
                    ),
                  if (!_loadingInternal && _internalError == null && _internal.isEmpty)
                    const ListTile(title: Text('لا توجد مراسلات للفريق.')),
                  for (final thread in _internal)
                    Card(
                        child: ListTile(
                      leading: const Icon(Icons.chat_bubble_outline),
                      title: Text(thread.name),
                      subtitle: Text(
                          [
                            if (thread.team != null) thread.team!,
                            if (thread.preview != null) thread.preview!
                          ].join('\n'),
                          maxLines: 2,
                          overflow: TextOverflow.ellipsis),
                      trailing: thread.unread > 0
                          ? Badge(label: Text('${thread.unread}'))
                          : const Icon(Icons.chevron_left),
                      onTap: () async {
                        await context
                            .push<void>('/support/internal/${thread.id}');
                        if (mounted) await _refresh();
                      },
                    )),
                  if (!widget.executive) ...[
                    const Text('محادثات المستخدمين'),
                    if (_loadingCases)
                      const LinearProgressIndicator(semanticsLabel: 'جارٍ تحميل محادثات المستخدمين'),
                    if (_error case final error?)
                      ListTile(
                        title: const Text('تعذّر تحميل محادثات المستخدمين'),
                        subtitle: Text(error),
                        trailing: IconButton(
                          tooltip: 'إعادة المحاولة',
                          icon: const Icon(Icons.refresh),
                          onPressed: () => _loadCases(1),
                        ),
                      ),
                    if (!_loadingCases && _error == null && _cases.isEmpty)
                      const ListTile(title: Text('لا توجد محادثات مفتوحة.')),
                  ],
                  for (final task in _cases)
                    Card(
                        child: ListTile(
                      leading: Badge.count(count: task.unreadReplies, isLabelVisible: task.unreadReplies > 0,
                        child: const Icon(Icons.support_agent_outlined)),
                      title: Text(task.requesterName ?? task.subject),
                      subtitle: Text(
                          [
                            task.subject,
                            if (task.lastMessagePreview != null)
                              task.lastMessagePreview!
                          ].join('\n'),
                          maxLines: 2,
                          overflow: TextOverflow.ellipsis),
                      trailing: task.status == 'escalated'
                          ? const Text('مصعّد')
                          : const Icon(Icons.chevron_left),
                      onTap: () async {
                        await context.push<void>(
                            '/support/workspace/tasks/${task.id}${widget.manager ? '?manager=1' : ''}');
                        if (mounted) await _refresh();
                      },
                    )),
                  if (_more)
                    TextButton(
                        onPressed: _loadingCases ? null : () => _loadCases(_page + 1),
                        child: const Text('المزيد')),
                ],
              )),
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
        _clientKey = newClientRequestKey();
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
    return Scaffold(
      appBar: AppAppBar(title: thread?.name ?? 'محادثة داخلية'),
      body: thread == null
          ? _error != null
              ? AppErrorState(message: _error!, onRetry: _refresh)
              : const AppLoadingState(label: 'جارٍ تحميل المحادثة…')
          : Column(children: [
              Expanded(
                  child: ListView(padding: const EdgeInsets.all(12), children: [
                if (_more && thread.messages.length >= 50)
                  TextButton(
                      onPressed: () => _refresh(older: true),
                      child: const Text('رسائل أقدم')),
                for (final message in {
                  ...{for (final m in _older) m.id: m},
                  for (final m in thread.messages) m.id: m
                }.values)
                  Align(
                      alignment: message.mine
                          ? AlignmentDirectional.centerEnd
                          : AlignmentDirectional.centerStart,
                      child: Card(
                          color: message.mine
                              ? Theme.of(context).colorScheme.primaryContainer
                              : null,
                          child: Padding(
                              padding: const EdgeInsets.all(12),
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                mainAxisSize: MainAxisSize.min,
                                children: [
                                  Text(message.body),
                                  if (message.taskId case final task?)
                                    TextButton.icon(
                                        icon: const Icon(
                                            Icons.assignment_outlined),
                                        onPressed: () {
                                          if (message.taskSourceType == 'receivable_followup') {
                                            context.push('/support/workspace/tasks/$task${manager ? '?manager=1' : ''}');
                                          } else {
                                            context.push(executive
                                                ? '/admin/general-manager/decisions/$task'
                                                : '/support/workspace/tasks/$task?manager=1');
                                          }
                                        },
                                        label: const Text('فتح الحالة')),
                                ],
                              )))),
              ])),
              if (thread.canReply && _linkedTask != null)
                ListTile(
                    dense: true,
                    title: Text('مهمة #$_linkedTask'),
                    trailing: IconButton(
                        onPressed: _sending
                            ? null
                            : () => setState(() => _linkedTask = null),
                        icon: const Icon(Icons.close))),
              if (!thread.canReply)
                const SafeArea(
                    top: false,
                    child: ListTile(title: Text('مراسلة مؤرشفة'))),
              if (thread.canReply) SafeArea(
                  top: false,
                  child: Padding(
                      padding: const EdgeInsets.all(12),
                      child: Row(children: [
                        Expanded(
                            child: TextField(
                                controller: _composer,
                                enabled: !_sending,
                                minLines: 1,
                                maxLines: 4,
                                decoration: const InputDecoration(
                                    hintText: 'اكتب رسالة'))),
                        IconButton.filled(
                            onPressed: _sending ? null : _send,
                            tooltip: 'إرسال',
                            icon: const Icon(Icons.send_outlined)),
                      ]))),
            ]),
    );
  }
}
