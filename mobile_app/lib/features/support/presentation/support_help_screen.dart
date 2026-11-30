import 'dart:async';
import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/network/api_error_message.dart';
import '../../../core/offline/offline_store.dart';
import '../../account/data/auth_controller.dart';
import '../../messages/data/unread_inbox_repository.dart';
import '../../../core/platform/client_request_key.dart';
import '../../../core/platform/stage5_media_picker.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/account_request_scope.dart';
import '../../messages/presentation/conversation_widgets.dart';
import '../../properties/data/property_repository.dart';
import '../../properties/presentation/add_property_wizard_screen.dart';
import '../data/support_repository.dart';
import '../domain/support_models.dart';
import 'support_evidence.dart';

class SupportHelpScreen extends ConsumerWidget {
  const SupportHelpScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final unread = ref.watch(supportUnreadCountProvider);
    return Scaffold(
        appBar: const AppAppBar(title: 'الدعم'),
        body: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            _option(
                'التواصل مع الدعم',
                Icons.support_agent_outlined,
                () => _open(context, const SupportHelpConversationScreen())),
            _option(
                'سجل المحادثات',
                Icons.history_outlined,
                () => context.push('/support?view=cases'),
                unread: unread),
            _option('الأسئلة الشائعة', Icons.help_outline,
                () => _open(context, const _SupportFaqScreen())),
          ],
        ),
      );
  }

  void _open(BuildContext context, Widget page) => Navigator.of(context)
      .push<void>(MaterialPageRoute(builder: (_) => page));

  Widget _option(String title, IconData icon, VoidCallback onTap, {int unread = 0}) =>
      Card(
          child: ListTile(
        leading: Icon(icon),
        title: Text(title),
        trailing: unread == 0
            ? const Icon(Icons.chevron_left)
            : Badge(label: Text('$unread')),
        onTap: onTap,
      ));
}

class _SupportFaqScreen extends ConsumerStatefulWidget {
  const _SupportFaqScreen();

  @override
  ConsumerState<_SupportFaqScreen> createState() => _SupportFaqScreenState();
}

class _SupportFaqScreenState extends ConsumerState<_SupportFaqScreen> {
  late Future<List<Map<String, dynamic>>> _future;
  String _search = '';

  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() {
    _future = ref.read(supportRepositoryProvider).help();
    _future.ignore();
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: const AppAppBar(title: 'الأسئلة الشائعة'),
        body: FutureBuilder<List<Map<String, dynamic>>>(
          future: _future,
          builder: (context, snapshot) {
            if (snapshot.hasError) {
              return AppErrorState(
                  message: friendlyApiError(snapshot.error!),
                  onRetry: () => setState(_load));
            }
            if (!snapshot.hasData) {
              return const AppLoadingState(label: 'جارٍ تحميل الإجابات…');
            }
            final questions = snapshot.data!.where((item) =>
                '${item['question']} ${item['answer']}'
                    .contains(_search.trim()));
            return ListView(padding: const EdgeInsets.all(16), children: [
              TextField(
                  decoration: const InputDecoration(
                      prefixIcon: Icon(Icons.search),
                      hintText: 'ابحث في الأسئلة الشائعة'),
                  onChanged: (value) => setState(() => _search = value)),
              const SizedBox(height: 12),
              if (questions.isEmpty)
                const Text('ما لقينا إجابة مطابقة. تقدر تتحدث مع الدعم.'),
              for (final item in questions)
                Card(
                    child: ExpansionTile(
                        title: Text(item['question']?.toString() ?? ''),
                        children: [
                      ListTile(title: Text(item['answer']?.toString() ?? ''))
                    ])),
            ]);
          },
        ),
      );
}

class SupportHelpConversationScreen extends ConsumerStatefulWidget {
  const SupportHelpConversationScreen(
      {super.key, this.caseId, this.channel = 'assistant', this.listingId});

  final int? caseId;
  final String channel;
  final int? listingId;

  @override
  ConsumerState<SupportHelpConversationScreen> createState() =>
      _SupportHelpConversationScreenState();
}

class _SupportHelpConversationScreenState
    extends ConsumerState<SupportHelpConversationScreen> with WidgetsBindingObserver {
  final _composer = TextEditingController();
  final _picker = const Stage5MediaPicker();
  late final AccountRequestScope _scope;
  late final int _sessionEpoch;
  String _clientKey = newClientRequestKey();
  SupportCaseDetails? _case;
  String? _attachment;
  String? _error;
  Timer? _poll;
  bool _busy = false;
  bool _loading = false;
  bool _refreshing = false;
  bool _foreground = true;
  int _revision = 0;
  late final OfflineStore _draftStore;
  late final String _draftPrefix;
  String? _restoredDraftId;
  bool _pending = false;
  bool _savingDraft = false;

  String get _draftId {
    final caseId = _case?.summary.id ?? widget.caseId;
    final listingId = widget.listingId;
    return '$_draftPrefix${caseId ?? (listingId == null ? widget.channel : 'listing:$listingId')}';
  }

  bool get _isCurrent => _scope.isCurrent &&
      _sessionEpoch == Stage6SecureSessionStore.instance.sessionEpoch;

  Future<void> _restorePending() async {
    var source = _draftId;
    var row = await _draftStore.read('outbox', source, private: true);
    if (row == null && widget.caseId == null && widget.listingId == null &&
        mounted && _isCurrent) {
      for (final previous in ['human', 'ticket']) {
        source = '$_draftPrefix$previous';
        row = await _draftStore.read('outbox', source, private: true);
        if (row != null || !mounted || !_isCurrent) break;
      }
    }
    if (!mounted || !_isCurrent || row == null || _composer.text.isNotEmpty) return;
    if (row['body'] is! String || row['key'] is! String) return;
    final draft = row;
    setState(() {
      _restoredDraftId = source;
      _composer.text = draft['body'] as String;
      _clientKey = draft['key'] as String;
      _attachment = draft['file'] as String?;
      _pending = true;
    });
  }

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _scope = ref.read(accountRequestScopeProvider);
    _sessionEpoch = Stage6SecureSessionStore.instance.sessionEpoch;
    _draftStore = ref.read(offlineStoreProvider);
    _draftPrefix = 'support:${ref.read(authControllerProvider).asData?.value?.id}:';
    unawaited(_restorePending());
    if (widget.caseId != null) {
      _loading = true;
      Future<void>.microtask(_refresh);
    }
    _poll = Timer.periodic(const Duration(seconds: 5), (_) {
      if (mounted && _foreground &&
          _case != null &&
          !_case!.summary.isClosed &&
          ModalRoute.of(context)?.isCurrent == true) {
        unawaited(_refresh(silent: true));
      }
    });
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _poll?.cancel();
    _composer.dispose();
    if (!_pending && !_busy && _attachment != null) {
      _picker.clearTemporaryFiles([_attachment!]).ignore();
    }
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    _foreground = state == AppLifecycleState.resumed;
    if (_foreground && mounted && ModalRoute.of(context)?.isCurrent == true) {
      unawaited(_refresh(silent: _case != null));
    }
  }

  Future<void> _refresh({bool silent = false}) async {
    final id = _case?.summary.id ?? widget.caseId;
    if (_busy || _refreshing || id == null || !_isCurrent) return;
    _refreshing = true;
    final revision = ++_revision;
    try {
      final data = await ref.read(supportRepositoryProvider).details(id);
      if (mounted && _isCurrent && revision == _revision) {
        if (_case?.messages.length != data.messages.length) {
          ref.read(unreadInboxRevisionProvider.notifier).state++;
        }
        setState(() {
          _case = data;
          _error = null;
          _loading = false;
        });
      }
    } catch (error) {
      if (mounted && _isCurrent && revision == _revision && !silent) {
        setState(() {
          _error = friendlyApiError(error);
          _loading = false;
        });
      }
    } finally {
      _refreshing = false;
    }
  }

  Future<void> _pick() async {
    try {
      final selected = await _picker.pickSupportEvidence();
      if (selected == null) return;
      if (!mounted || !_isCurrent || _pending) {
        await _picker.clearTemporaryFiles([selected]);
        return;
      }
      if (_attachment != null) {
        _picker.clearTemporaryFiles([_attachment!]).ignore();
      }
      setState(() => _attachment = selected);
    } catch (_) {
      if (mounted) _show('تعذّر إرفاق الملف. اختر صورة أو ملف PDF بحجم مناسب.');
    }
  }

  void _show(String message) => ScaffoldMessenger.of(context)
      .showSnackBar(SnackBar(content: Text(message)));

  Future<void> _send() async {
    final text = _composer.text.trim();
    final body = text.isEmpty && _attachment != null
        ? 'أحتاج مساعدة في المرفق.'
        : text;
    if (body.length < 2) {
      _show('اكتب رسالتك أولًا.');
      return;
    }
    if (_busy || _savingDraft || !_isCurrent || (_case == null && widget.caseId != null)) return;
    setState(() => _savingDraft = true);
    final file = _attachment;
    final draftId = _restoredDraftId ?? _draftId;
    _pending = true;
    try {
      await _draftStore.write('outbox', draftId, {'body': body,'key': _clientKey,'file': file},
          private: true, current: () => _isCurrent);
    } catch (_) {
      // A device without local storage can still send a live message.
    }
    if (!mounted) return;
    setState(() => _savingDraft = false);
    if (!_isCurrent) return;
    await _change(
        (repo) {
          final existing = _case;
          if (existing != null) {
            return repo.reply(existing.summary.id, body, attachment: file, clientKey: _clientKey);
          }
          final listingId = widget.listingId;
          return listingId == null
              ? repo.openInteraction(widget.channel, body, _clientKey, attachment: file)
              : repo.reviewListingDecision(listingId, body, _clientKey, attachment: file);
        },
        onSuccess: () async {
          await _forgetPending(draftId);
          if (!mounted || !_isCurrent) return;
          ref.read(unreadInboxRevisionProvider.notifier).state++;
          _composer.clear();
          setState(() => _attachment = null);
          if (file != null) _picker.clearTemporaryFiles([file]).ignore();
        },
        onFailure: (error) async {
          final status = error is DioException ? error.response?.statusCode : null;
          if (error is FileSystemException || const {400, 413, 415, 422}.contains(status)) {
            await _forgetPending(draftId);
          }
        });
    if (!mounted && !_pending && file != null) _picker.clearTemporaryFiles([file]).ignore();
  }

  Future<void> _forgetPending(String draftId) async {
    await _draftStore.forget('outbox', draftId).catchError((Object _) {});
    _pending = false;
    _restoredDraftId = null;
    _clientKey = newClientRequestKey();
  }

  Future<void> _change(
      Future<SupportCaseDetails> Function(SupportRepository) action,
      {FutureOr<void> Function()? onSuccess,
      FutureOr<void> Function(Object)? onFailure}) async {
    if (_busy || !_isCurrent) return;
    ++_revision;
    setState(() => _busy = true);
    try {
      final data = await action(ref.read(supportRepositoryProvider));
      if (!mounted || !_isCurrent) return;
      setState(() {
        _case = data;
        _error = null;
      });
      await onSuccess?.call();
    } catch (error) {
      if (mounted && _isCurrent) {
        await onFailure?.call(error);
        if (mounted && _isCurrent && !_pending) _show(friendlyApiError(error));
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    ref.watch(accountRequestScopeProvider);
    if (!_isCurrent) return const SizedBox.shrink();
    final data = _case;
    final summary = data?.summary;
    final assistant = (summary?.channel ?? (widget.listingId == null ? widget.channel : 'human')) == 'assistant';
    const title = 'التواصل مع الدعم';
    final linkedListing = (summary?.targetType == 'listing' && summary?.kind != 'report')
        ? summary?.targetId
        : widget.listingId;
    final messages = data?.messages ?? const <SupportMessageItem>[];
    final sending = _busy || _savingDraft;
    return Scaffold(
      appBar: AppAppBar(title: title),
      body: _loading
          ? const AppLoadingState(label: 'جارٍ تحميل المحادثة…')
          : _error != null && data == null
              ? AppErrorState(message: _error!, onRetry: _refresh)
              : Column(children: [
                  if (linkedListing != null)
                    ListTile(
                      leading: const Icon(Icons.home_outlined),
                      title: Text('إعلان رقم $linkedListing'),
                      trailing: const Icon(Icons.chevron_left),
                      onTap: () => context.push('/support/listing-decision/$linkedListing'),
                    ),
                  if (summary == null && assistant)
                    const Padding(
                      padding: EdgeInsets.fromLTRB(16, 12, 16, 4),
                      child: Text('يرد عليك المساعد الذكي أولًا. تقدر ترسل لقطة شاشة، وإذا احتجت موظفًا تستمر المحادثة نفسها مع مركز الدعم.'),
                    ),
                  if (summary != null)
                    Padding(
                      padding: const EdgeInsetsDirectional.fromSTEB(16, 8, 16, 4),
                      child: Text(_caseStatus(summary),
                        style: Theme.of(context).textTheme.bodySmall),
                    ),
                  Expanded(
                    child: messages.isEmpty
                        ? Align(
                            alignment: AlignmentDirectional.bottomStart,
                            child: data?.description.isNotEmpty == true
                                ? Padding(
                                    padding: const EdgeInsets.symmetric(horizontal: 12),
                                    child: ConversationMessageBubble(
                                      body: data!.description,
                                      mine: true,
                                    ),
                                  )
                                : null,
                          )
                        : ListView.builder(
                            reverse: true,
                            padding: const EdgeInsets.all(12),
                            itemCount: messages.length,
                            itemBuilder: (context, index) {
                              final message = messages[messages.length - index - 1];
                              return ConversationMessageBubble(
                                key: ValueKey(message.id),
                                body: message.body,
                                mine: message.actorRole == 'requester',
                                createdAt: message.createdAt,
                                beforeBody: message.actorRole == 'assistant'
                                    ? const Text('المساعد الذكي', style: TextStyle(fontWeight: FontWeight.w600))
                                    : null,
                                afterBody: Column(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    for (final file in message.attachments)
                                      SupportAttachmentButton(caseId: summary!.id, file: file),
                                    if (message.actionPath case final path?)
                                      TextButton(
                                        onPressed: () => context.push(path),
                                        child: const Text('فتح الصفحة'),
                                      ),
                                  ],
                                ),
                              );
                            },
                          ),
                  ),
                  if (assistant && summary != null && !summary.isClosed)
                    TextButton(
                      onPressed: sending || _pending
                          ? null
                          : () => _change((repo) => repo.handoff(summary.id), onSuccess: () {
                              ref.read(unreadInboxRevisionProvider.notifier).state++;
                            }),
                      child: const Text('تواصل مع موظف الدعم'),
                    ),
                  if (summary?.isClosed != true) ...[
                    if (_pending && !sending)
                      const Padding(
                        padding: EdgeInsets.symmetric(horizontal: 12),
                        child: Text('الرسالة معلّقة. اضغط إرسال لإعادة المحاولة.'),
                      ),
                    if (_attachment case final file?)
                      ListTile(
                        dense: true,
                        title: Text(file.split('/').last),
                        trailing: IconButton(
                          icon: const Icon(Icons.close),
                          onPressed: sending || _pending ? null : () {
                            _picker.clearTemporaryFiles([file]).ignore();
                            setState(() => _attachment = null);
                          },
                        ),
                      ),
                    ConversationComposer(
                      controller: _composer,
                      enabled: true,
                      sending: sending,
                      readOnly: _pending,
                      onSend: _send,
                      maxLength: 5000,
                      leading: IconButton(
                        tooltip: 'إرفاق دليل',
                        onPressed: sending || _pending ? null : _pick,
                        icon: const Icon(Icons.attach_file),
                      ),
                    ),
                  ],
                ]),
    );
  }

  String _caseStatus(SupportCaseSummary summary) =>
      switch ((summary.status, summary.channel)) {
        ('resolved', _) => 'أُغلقت المحادثة',
        ('dismissed', _) => 'أُغلقت الحالة',
        ('waiting_requester', _) => 'بانتظار توضيحك',
        (_, 'assistant') => 'مع المساعد الذكي',
        ('open', _) => 'بانتظار موظف الدعم',
        _ => 'مع موظف الدعم',
      };
}

class SupportDecisionScreen extends ConsumerStatefulWidget {
  const SupportDecisionScreen(
      {super.key, required this.id, this.publicationHold = false, this.moderation = false});
  final int id;
  final bool publicationHold;
  final bool moderation;

  @override
  ConsumerState<SupportDecisionScreen> createState() =>
      _SupportDecisionScreenState();
}

class _SupportDecisionScreenState extends ConsumerState<SupportDecisionScreen> {
  late final AccountRequestScope _scope;
  Future<Map<String, dynamic>>? _decision;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    _scope = ref.read(accountRequestScopeProvider);
    _load();
  }

  void _load() {
    final repository = ref.read(supportRepositoryProvider);
    _decision = widget.moderation
        ? repository.moderationNotice(widget.id)
        : widget.publicationHold ? repository.publicationHold(widget.id) : repository.listingDecision(widget.id);
    _decision?.ignore();
  }

  Future<void> _openChat(int? existingCase) => _perform(() async {
        final navigator = Navigator.of(context);
        if (widget.publicationHold) {
          final result = await ref.read(supportRepositoryProvider).reviewPublicationHold(widget.id);
          if (mounted && _scope.isCurrent) {
            await context.push<void>('/support?case=${result.summary.id}');
          }
          return;
        }
        if (existingCase != null) {
          await context.push<void>('/support?case=$existingCase');
        } else {
          await navigator.push<void>(MaterialPageRoute(
            builder: (_) => SupportHelpConversationScreen(listingId: widget.id),
          ));
        }
      });

  Future<void> _editListing() => _perform(() async {
        final listing = await ref.read(propertyRepositoryProvider).details(widget.id);
        if (!mounted || !_scope.isCurrent) return;
        if (!listing.canEdit || listing.reviewStatus != 'returned_for_correction') {
          ScaffoldMessenger.of(context).showSnackBar(
            const SnackBar(content: Text('تغيّرت حالة الإعلان. راجع القرار المحدّث.')),
          );
          return;
        }
        await Navigator.of(context).push<void>(MaterialPageRoute(
          builder: (_) => AddPropertyWizardScreen(existingProperty: listing),
        ));
      });

  Future<void> _perform(Future<void> Function() action) async {
    if (_busy || !_scope.isCurrent) return;
    setState(() => _busy = true);
    try {
      await action();
    } catch (error) {
      if (mounted && _scope.isCurrent) {
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(friendlyApiError(error))));
      }
    } finally {
      if (mounted && _scope.isCurrent) {
        setState(() {
          _busy = false;
          _load();
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    ref.watch(accountRequestScopeProvider);
    if (!_scope.isCurrent) return const SizedBox.shrink();
    return Scaffold(
      appBar: AppAppBar(
          title: widget.moderation ? 'قرار مركز الدعم' : widget.publicationHold ? 'حالة النشر' : 'قرار الإعلان'),
      body: FutureBuilder<Map<String, dynamic>>(
        future: _decision,
        builder: (context, snapshot) {
          if (snapshot.hasError) {
            return AppErrorState(
                message: friendlyApiError(snapshot.error!),
                onRetry: () => setState(_load));
          }
          final data = snapshot.data;
          if (data == null) {
            return const AppLoadingState(label: 'جارٍ تحميل القرار…');
          }
          final candidate = data['previous_property_id'];
          final status = data['status'];
          final needsCorrection = status == 'returned_for_correction';
          final existingCase = (data['support_case_id'] as num?)?.toInt();
          final label = switch (status) {
            'returned_for_correction' => 'أُعيد الإعلان للتصحيح',
            'rejected_duplicate' => 'رُفض الإعلان بسبب التكرار',
            'under_review' => 'الإعلان قيد التحقيق',
            'submitted' => 'بانتظار مراجعة الإعلان',
            'approved' => 'اعتُمد الإعلان',
            'rejected_blocked' => 'رُفض الإعلان',
            'draft' => 'مسودة',
            _ => 'حالة الإعلان',
          };
          return ListView(padding: const EdgeInsets.all(16), children: [
            Card(
                child: ListTile(
                    title: Text(data['title']?.toString() ?? 'الإعلان'),
                    subtitle: widget.publicationHold || widget.moderation ? null : Text(label))),
            if (data['reason'] case final String reason)
              Card(
                  child: ListTile(
                      title: Text(needsCorrection ? 'المطلوب تصحيحه' : 'سبب القرار'),
                      subtitle: Text(reason))),
            if (data['until'] case final String deadline) ListTile(title: Text('ينتهي الإيقاف $deadline بتوقيت اليمن')),
            if (candidate is int)
              ListTile(
                  title: const Text('عرض الإعلان المشابه'),
                  trailing: const Icon(Icons.chevron_left),
                  onTap: () => context.push('/properties/$candidate')),
            if (needsCorrection) ...[
              const SizedBox(height: 12),
              AppButton(label: 'تعديل الإعلان', onPressed: _busy ? null : _editListing),
            ],
            if (data['can_request_review'] == true)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: AppButton(
                  label: widget.publicationHold ? 'مراجعة الدعم' : 'تواصل مع الدعم',
                  loading: _busy,
                  style: needsCorrection ? AppButtonStyle.outlined : AppButtonStyle.filled,
                  onPressed: _busy ? null : () => _openChat(existingCase),
                ),
              ),
          ]);
        },
      ),
    );
  }
}
