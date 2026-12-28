import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'dart:async';
import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import '../../../core/widgets/ai_privacy_actions.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/network/api_error_message.dart';
import '../../../core/network/content_moderation_response.dart';
import '../../../core/offline/offline_store.dart';
import '../../account/data/auth_controller.dart';
import '../../messages/data/unread_inbox_repository.dart';
import '../../../core/platform/client_request_key.dart';
import '../../../core/platform/stage5_media_picker.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/theme/app_typography.dart';
import '../../../core/widgets/app_components.dart';
import '../../../core/widgets/public_policy_links.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../account/presentation/suspension_date.dart';
import '../../community/presentation/community_dialogs.dart';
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
      appBar: const AppAppBar(title: 'المساعدة والدعم'),
      body: ListView(
        padding: const EdgeInsets.all(AppSpacing.s16),
        children: [
          Card(
            color: Theme.of(context).colorScheme.primaryContainer,
            child: Padding(
              padding: const EdgeInsets.all(AppSpacing.s16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const _SupportChatAvatar(assistant: true, size: 56),
                  const SizedBox(height: AppSpacing.s8),
                  AppText(
                    'المساعد الذكي',
                    style: Theme.of(context).textTheme.titleLarge,
                  ),
                  const SizedBox(height: AppSpacing.s4),
                  const AppText('اسأل عن استخدام التطبيق أو اشرح المشكلة التي تواجهك.'),
                  if (unread > 0) ...[
                    const SizedBox(height: AppSpacing.s8),
                    AppStatusBadge(
                      label: '$unread غير مقروءة',
                      tone: AppStatusTone.info,
                    ),
                  ],
                  const SizedBox(height: AppSpacing.s12),
                  AppButton(
                    label: 'فتح المساعد الذكي',
                    expand: true,
                    onPressed: () => _open(
                      context,
                      const SupportHelpConversationScreen(resumeAssistant: true),
                    ),
                  ),
                  const AiPrivacyButton(),
                ],
              ),
            ),
          ),
          const SizedBox(height: AppSpacing.s12),
          Card(
            child: ListTile(
              leading: const Icon(Icons.flag_outlined),
              title: const AppText('متابعة بلاغ'),
              trailing: const Icon(Icons.chevron_left),
              onTap: () => enterReportReference(context, ref),
            ),
          ),
          Card(
            child: ListTile(
              leading: const Icon(Icons.help_outline),
              title: const AppText('الأسئلة الشائعة'),
              trailing: const Icon(Icons.chevron_left),
              onTap: () => _open(context, const _SupportFaqScreen()),
            ),
          ),
          Wrap(spacing: 8, children: [
            TextButton(onPressed: () => PublicPolicyLinks.open(context, '/legal/support'),
              child: const AppText('سياسة الدعم والشكاوى')),
            TextButton(onPressed: () => PublicPolicyLinks.open(context, '/legal/reports#appeal'),
              child: const AppText('البلاغات والاعتراضات')),
            TextButton(onPressed: () => PublicPolicyLinks.open(context, '/legal/intellectual-property'),
              child: const AppText('حقوق الملكية الفكرية')),
          ]),
        ],
      ),
    );
  }

  void _open(BuildContext context, Widget page) => Navigator.of(context)
      .push<void>(MaterialPageRoute(builder: (_) => page));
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
                  decoration: (const InputDecoration(
                      prefixIcon: Icon(Icons.search),
                      hintText: 'ابحث في الأسئلة الشائعة')).localized(context),
                  onChanged: (value) => setState(() => _search = value)),
              const SizedBox(height: 12),
              if (questions.isEmpty)
                const AppText('ما لقينا إجابة مطابقة. تقدر تسأل المساعد الذكي.'),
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
  const SupportHelpConversationScreen({
    super.key,
    this.caseId,
    this.channel = 'assistant',
    this.listingId,
    this.resumeAssistant = false,
  });

  final int? caseId;
  final String channel;
  final int? listingId;
  final bool resumeAssistant;

  @override
  ConsumerState<SupportHelpConversationScreen> createState() =>
      _SupportHelpConversationScreenState();
}

typedef _OutgoingMessage = ({
  String body,
  String key,
  String draftId,
  String? attachment,
});

class _SupportHelpConversationScreenState
    extends ConsumerState<SupportHelpConversationScreen> with WidgetsBindingObserver {
  final _composer = TextEditingController();
  final _messagesScroll = ScrollController();
  final _picker = const Stage5MediaPicker();
  late final AccountRequestScope _scope;
  late final int _sessionEpoch;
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
  _OutgoingMessage? _outgoing;
  bool _replyInProgress = false;
  int? _lastReplyAttempt;
  bool _replyNeedsRetry = false;

  bool get _assistant => (_case?.summary.channel ??
      (widget.listingId == null ? widget.channel : 'human')) == 'assistant';

  String get _draftId {
    final caseId = _case?.summary.id ?? widget.caseId;
    final listingId = widget.listingId;
    return '$_draftPrefix${caseId ?? (listingId == null ? widget.channel : 'listing:$listingId')}';
  }

  bool get _isCurrent => _scope.isCurrent &&
      _sessionEpoch == Stage6SecureSessionStore.instance.sessionEpoch;

  Future<void> _restorePending({bool reconcileIntake = false}) async {
    var source = _draftId;
    var row = await _draftStore.read('outbox', source, private: true);
    final activeCase = _case;
    if (row == null && reconcileIntake && activeCase != null && mounted && _isCurrent) {
      final intakeId = '${_draftPrefix}assistant';
      final intake = await _draftStore.read('outbox', intakeId, private: true);
      // The first send may have reached the server before this screen got a case ID.
      if (intake != null && activeCase.messages.any((message) =>
          message.actorRole == 'requester' && message.clientKey == intake['key'])) {
        source = intakeId;
        row = intake;
      }
    }
    if (row == null && _case == null && widget.caseId == null && widget.listingId == null &&
        mounted && _isCurrent) {
      for (final previous in ['human', 'ticket']) {
        source = '$_draftPrefix$previous';
        row = await _draftStore.read('outbox', source, private: true);
        if (row != null || !mounted || !_isCurrent) break;
      }
    }
    if (!mounted || !_isCurrent || row == null || _outgoing != null ||
        _composer.text.isNotEmpty || _attachment != null) {
      return;
    }
    final body = row['body'];
    final key = row['key'];
    if (body is! String || key is! String) return;
    final foundFile = row['file'];
    final outgoing = (
      body: body,
      key: key,
      draftId: source,
      attachment: foundFile is String ? foundFile : null,
    );
    if (_containsOutgoing(_case, outgoing)) {
      _discardAcceptedDraft(outgoing);
    } else {
      setState(() => _outgoing = outgoing);
    }
  }

  bool _containsOutgoing(SupportCaseDetails? data, _OutgoingMessage outgoing) =>
      data?.messages.any((message) =>
          message.actorRole == 'requester' && message.clientKey == outgoing.key) ??
      false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _scope = ref.read(accountRequestScopeProvider);
    _sessionEpoch = Stage6SecureSessionStore.instance.sessionEpoch;
    _draftStore = ref.read(offlineStoreProvider);
    _draftPrefix = 'support:${ref.read(authControllerProvider).asData?.value?.id}:';
    if (widget.resumeAssistant || widget.caseId != null) {
      _loading = true;
      Future<void>.microtask(_refresh);
    }
    if (!widget.resumeAssistant) unawaited(_restorePending());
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
    _messagesScroll.dispose();
    if (_attachment != null) {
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
    final findActive = id == null && widget.resumeAssistant;
    if (_busy || (_assistant && _replyInProgress) ||
        _refreshing || (id == null && !findActive) || !_isCurrent) {
      return;
    }
    _refreshing = true;
    final revision = ++_revision;
    try {
      final repository = ref.read(supportRepositoryProvider);
      final activeId = id ?? (await repository.activeAssistantConversation())?.id;
      if (!mounted || !_isCurrent || revision != _revision) return;
      final data = activeId == null ? null : await repository.details(activeId);
      if (mounted && _isCurrent && revision == _revision) {
        final outgoing = _outgoing;
        final accepted = outgoing != null && _containsOutgoing(data, outgoing);
        if (accepted) _discardAcceptedDraft(outgoing);
        if (_case?.messages.length != data?.messages.length) {
          ref.read(unreadInboxRevisionProvider.notifier).state++;
        }
        setState(() {
          _case = data;
          if (accepted) _outgoing = null;
          _error = null;
          _loading = false;
          if (data?.assistantPendingMessageId != _lastReplyAttempt) {
            _replyNeedsRetry = false;
          }
        });
        if (findActive) {
          await _restorePending(reconcileIntake: true).catchError((Object _) {});
        }
        if (mounted && _isCurrent && revision == _revision) {
          unawaited(_requestAssistantReply());
        }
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
      if (!mounted || !_isCurrent || _busy || _outgoing != null) {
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
    final pending = _outgoing;
    if (_busy || !_isCurrent || (_case == null && widget.caseId != null) ||
        (_assistant && (_replyInProgress ||
            (pending == null && _case?.assistantPendingMessageId != null)))) {
      return;
    }
    final file = pending?.attachment ?? _attachment;
    final text = _composer.text.trim();
    final body = pending?.body ??
        (text.isEmpty && file != null ? 'أحتاج مساعدة في المرفق.' : text);
    if (body.length < 2) {
      _show('اكتب رسالتك أولًا.');
      return;
    }
    final outgoing = pending ??
        (body: body, key: newClientRequestKey(), draftId: _draftId, attachment: file);
    final revision = ++_revision;
    setState(() {
      _outgoing = outgoing;
      _composer.clear();
      _attachment = null;
      _busy = true;
    });
    if (_messagesScroll.hasClients) _messagesScroll.jumpTo(0);

    try {
      await _draftStore.write('outbox', outgoing.draftId, {
        'body': outgoing.body,
        'key': outgoing.key,
        'file': outgoing.attachment,
      }, private: true, current: () => _isCurrent);
    } catch (_) {
      // An unavailable local store should not prevent a live send.
    }

    try {
      if (!mounted || !_isCurrent) return;
      final repo = ref.read(supportRepositoryProvider);
      final existing = _case;
      final listingId = widget.listingId;
      final data = await (existing != null
          ? repo.reply(existing.summary.id, body, attachment: file, clientKey: outgoing.key,
              deferAssistant: _assistant)
          : listingId != null
              ? repo.reviewListingDecision(listingId, body, outgoing.key, attachment: file)
              : repo.openInteraction(widget.channel, body, outgoing.key, attachment: file,
                  deferAssistant: _assistant));
      if (!mounted || !_isCurrent || revision != _revision) return;
      _discardAcceptedDraft(outgoing);
      setState(() {
        _case = data;
        _outgoing = null;
        _error = null;
        _busy = false;
        _replyNeedsRetry = false;
      });
      ref.read(unreadInboxRevisionProvider.notifier).state++;
      unawaited(_requestAssistantReply());
    } catch (error) {
      if (!mounted || !_isCurrent || revision != _revision) return;
      final status = error is DioException ? error.response?.statusCode : null;
      if (error is FileSystemException || const {400, 413, 415, 422}.contains(status)) {
        unawaited(_forgetDraft(outgoing.draftId));
        setState(() {
          _outgoing = null;
          _composer.text = body;
          _attachment = error is FileSystemException ? null : file;
        });
        _show(friendlyApiError(error));
      }
    } finally {
      if (mounted && revision == _revision && _busy) {
        setState(() => _busy = false);
      }
    }
  }

  Future<void> _forgetDraft(String id) =>
      _draftStore.forget('outbox', id).catchError((Object _) {});

  void _discardAcceptedDraft(_OutgoingMessage outgoing) {
    unawaited(_forgetDraft(outgoing.draftId));
    if (outgoing.attachment case final file?) {
      _picker.clearTemporaryFiles([file]).ignore();
    }
  }

  Future<void> _requestAssistantReply({bool retry = false}) async {
    final snapshot = _case;
    final messageId = snapshot?.assistantPendingMessageId;
    if (snapshot == null || messageId == null || !_assistant || _busy ||
        _outgoing != null || _replyInProgress || !_foreground || !_isCurrent ||
        snapshot.summary.isClosed || (!retry && _lastReplyAttempt == messageId)) {
      return;
    }
    final revision = ++_revision;
    setState(() {
      _lastReplyAttempt = messageId;
      _replyInProgress = true;
      _replyNeedsRetry = false;
    });
    try {
      final data = await ref.read(supportRepositoryProvider)
          .assistantReply(snapshot.summary.id, messageId);
      if (!mounted || !_isCurrent || revision != _revision) return;
      setState(() {
        _case = data;
        _replyNeedsRetry = data.assistantPendingMessageId == messageId;
      });
      ref.read(unreadInboxRevisionProvider.notifier).state++;
    } catch (_) {
      if (mounted && _isCurrent && revision == _revision) {
        setState(() => _replyNeedsRetry = true);
      }
    } finally {
      if (mounted) {
        setState(() => _replyInProgress = false);
        if (_isCurrent && revision == _revision &&
            _case?.assistantPendingMessageId != messageId) {
          unawaited(_requestAssistantReply());
        }
      }
    }
  }

  Future<void> _answerHandoff(
    int caseId,
    int offerId, {
    required bool accepted,
  }) async {
    if (_busy || _replyInProgress || _outgoing != null || !_isCurrent ||
        _case?.assistantHandoffOfferMessageId != offerId) {
      return;
    }
    final revision = ++_revision;
    var refreshAfterFailure = false;
    setState(() => _busy = true);
    try {
      final data = await ref.read(supportRepositoryProvider).answerHandoffOffer(
        caseId,
        offerMessageId: offerId,
        accepted: accepted,
      );
      if (!mounted || !_isCurrent || revision != _revision) return;
      setState(() {
        _case = data;
        _error = null;
        _replyNeedsRetry = false;
      });
      ref.read(unreadInboxRevisionProvider.notifier).state++;
    } catch (error) {
      if (mounted && _isCurrent && revision == _revision) {
        _show(friendlyApiError(error));
        refreshAfterFailure = true;
      }
    } finally {
      if (mounted && _isCurrent && revision == _revision) {
        setState(() => _busy = false);
        if (refreshAfterFailure) {
          unawaited(_refresh(silent: true));
        } else {
          unawaited(_requestAssistantReply());
        }
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    ref.watch(accountRequestScopeProvider);
    if (!_isCurrent) return const SizedBox.shrink();
    final data = _case;
    final summary = data?.summary;
    final assistant = _assistant;
    final waiting = data?.assistantHandoffState == 'waiting';
    final showAssistant = (data != null || widget.caseId == null) &&
        (assistant || waiting);
    final showEmployee = !showAssistant && summary?.assignedToUserId != null;
    final title = showAssistant
        ? 'المساعد الذكي'
        : showEmployee
            ? 'موظف الدعم'
            : 'التواصل مع الدعم';
    final offerId = assistant && summary?.isClosed == false &&
            data?.assistantHandoffState == 'offered'
        ? data?.assistantHandoffOfferMessageId
        : null;
    final linkedListing = (summary?.targetType == 'listing' && summary?.kind != 'report')
        ? summary?.targetId
        : widget.listingId;
    final messages = data?.messages ?? const <SupportMessageItem>[];
    final outgoing = _outgoing;
    final pendingReply = assistant && data?.assistantPendingMessageId != null;
    final typing = pendingReply && outgoing == null && !_replyNeedsRetry;
    final latestRows = (outgoing == null ? 0 : 1) + (typing ? 1 : 0);
    final status = data == null ? null : _caseStatus(data);
    final offerDisabled = _busy || outgoing != null || pendingReply || _replyInProgress;
    return Scaffold(
      appBar: showAssistant || showEmployee
          ? AppBar(
              toolbarHeight: AppSizes.appBarMinHeight,
              title: Row(
                children: [
                  _SupportChatAvatar(assistant: showAssistant),
                  const SizedBox(width: AppSpacing.s8),
                  Flexible(
                    child: Text(
                      title,
                      style: AppTypography.screenTitle,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
                ],
              ),
            )
          : AppAppBar(title: title),
      body: _loading
          ? const AppLoadingState(label: 'جارٍ تحميل المحادثة…')
          : _error != null && data == null
              ? AppErrorState(message: _error!, onRetry: _refresh)
              : _SupportChatWallpaper(
                visible: showAssistant,
                child: Column(children: [
                  if (status != null)
                    Align(
                      alignment: AlignmentDirectional.centerStart,
                      child: Padding(
                        padding: const EdgeInsetsDirectional.fromSTEB(
                          AppSpacing.s16,
                          AppSpacing.s4,
                          AppSpacing.s16,
                          AppSpacing.s8,
                        ),
                        child: AppStatusBadge(
                          label: status,
                          tone: AppStatusTone.info,
                        ),
                      ),
                    ),
                  if (linkedListing != null)
                    ListTile(
                      leading: const Icon(Icons.home_outlined),
                      title: Text('إعلان رقم $linkedListing'),
                      trailing: const Icon(Icons.chevron_left),
                      onTap: () => context.push('/support/listing-decision/$linkedListing'),
                    ),
                  if (summary == null && assistant && outgoing == null)
                    const Padding(
                      padding: EdgeInsets.fromLTRB(16, 12, 16, 4),
                      child: AppText('اشرح المشكلة والخطوات التي جرّبتها. يمكنك إرفاق لقطة شاشة عند الحاجة.'),
                    ),
                  Expanded(
                    child: messages.isEmpty && latestRows == 0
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
                            controller: _messagesScroll,
                            reverse: true,
                            padding: const EdgeInsets.all(12),
                            itemCount: messages.length + latestRows,
                            itemBuilder: (context, index) {
                              if (typing && index == 0) {
                                return const _AssistantTypingIndicator();
                              }
                              if (outgoing != null && index == (typing ? 1 : 0)) {
                                final colors = Theme.of(context).colorScheme;
                                return ConversationMessageBubble(
                                  key: const ValueKey('support-outgoing-message'),
                                  body: outgoing.body,
                                  mine: true,
                                  afterBody: DefaultTextStyle.merge(
                                    style: TextStyle(
                                      color: colors.brightness == Brightness.dark
                                        ? colors.onPrimaryContainer
                                        : colors.onPrimary,
                                    ),
                                    child: Column(
                                      crossAxisAlignment: CrossAxisAlignment.start,
                                      children: [
                                        if (outgoing.attachment case final path?)
                                          Text(path.split('/').last),
                                        AppText(_busy
                                          ? 'جارٍ الإرسال…'
                                          : 'لم تُرسل الرسالة. اضغط إرسال لإعادة المحاولة.'),
                                      ],
                                    ),
                                  ),
                                );
                              }
                              final message = messages[messages.length - (index - latestRows) - 1];
                              final speaker = switch (message.actorRole) {
                                'assistant' => 'المساعد الذكي',
                                'staff' || 'support' => 'موظف الدعم',
                                _ => null,
                              };
                              return ConversationMessageBubble(
                                key: ValueKey(message.id),
                                body: message.body,
                                mine: message.actorRole == 'requester',
                                createdAt: message.createdAt,
                                beforeBody: speaker == null
                                    ? null
                                    : Text(
                                        speaker,
                                        style: const TextStyle(fontWeight: FontWeight.w600),
                                      ),
                                afterBody: Column(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    for (final file in message.attachments)
                                      SupportAttachmentButton(caseId: summary!.id, file: file),
                                    if (message.actionPath case final path?)
                                      TextButton(
                                        onPressed: () => context.push(path),
                                        child: const AppText('فتح الصفحة'),
                                      ),
                                    if (message.aiReceipt case final receipt?) AiReportButton(receipt),
                                    if (message.id == offerId) ...[
                                      const SizedBox(height: AppSpacing.s8),
                                      AppButton(
                                        label: 'أوافق على التحويل',
                                        expand: true,
                                        onPressed: offerDisabled
                                            ? null
                                            : () => _answerHandoff(
                                                summary!.id, message.id, accepted: true),
                                      ),
                                      AppButton(
                                        label: 'المتابعة مع المساعد',
                                        style: AppButtonStyle.text,
                                        onPressed: offerDisabled
                                            ? null
                                            : () => _answerHandoff(
                                                summary!.id, message.id, accepted: false),
                                      ),
                                    ],
                                  ],
                                ),
                              );
                            },
                          ),
                  ),
                  if (pendingReply && _replyNeedsRetry && !_replyInProgress)
                    TextButton.icon(
                      onPressed: _busy ? null : () => _requestAssistantReply(retry: true),
                      icon: const Icon(Icons.refresh),
                      label: const AppText('إعادة محاولة رد المساعد'),
                    ),
                  if (summary?.isClosed != true) ...[
                    if (_attachment case final file?)
                      ListTile(
                        dense: true,
                        title: Text(file.split('/').last),
                        trailing: IconButton(
                          icon: const Icon(Icons.close),
                          onPressed: _busy || outgoing != null ? null : () {
                            _picker.clearTemporaryFiles([file]).ignore();
                            setState(() => _attachment = null);
                          },
                        ),
                      ),
                    ConversationComposer(
                      controller: _composer,
                      enabled: true,
                      sending: _busy,
                      readOnly: outgoing != null,
                      onSend: pendingReply && outgoing == null ? null : _send,
                      maxLength: 5000,
                      leading: IconButton(
                        tooltip: 'إرفاق دليل',
                        onPressed: _busy || outgoing != null ? null : _pick,
                        icon: const Icon(Icons.attach_file),
                      ),
                    ),
                  ],
                ]),
              ),
    );
  }

  String? _caseStatus(SupportCaseDetails data) => switch ((
        data.summary.status,
        data.summary.channel,
        data.assistantHandoffState,
      )) {
        ('resolved', _, _) => 'أُغلقت المحادثة',
        ('dismissed', _, _) => 'أُغلقت الحالة',
        (_, _, 'waiting') => 'بانتظار استلام موظف الدعم',
        ('waiting_requester', _, _) => 'بانتظار توضيحك',
        (_, _, 'assigned') => 'استلم موظف الدعم المحادثة',
        (_, 'assistant', _) => null,
        ('open', _, _) => 'بانتظار موظف الدعم',
        _ => 'مع موظف الدعم',
      };
}

class _SupportChatAvatar extends StatelessWidget {
  const _SupportChatAvatar({required this.assistant, this.size = 38});

  final bool assistant;
  final double size;

  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    return ClipOval(
      child: Image.asset(
        assistant
            ? 'assets/ebroker_optimized/support_assistant_avatar.webp'
            : 'assets/ebroker_optimized/support_agent_avatar.webp',
        width: size,
        height: size,
        fit: BoxFit.cover,
        cacheWidth: (size * MediaQuery.devicePixelRatioOf(context)).ceil().clamp(1, 256),
        excludeFromSemantics: true,
        errorBuilder: (context, error, stackTrace) => Container(
          height: size,
          width: size,
          color: colors.primaryContainer,
          child: Icon(
            assistant ? Icons.smart_toy_outlined : Icons.support_agent_outlined,
            color: colors.onPrimaryContainer,
          ),
        ),
      ),
    );
  }
}

class _SupportChatWallpaper extends StatelessWidget {
  const _SupportChatWallpaper({required this.visible, required this.child});

  final bool visible;
  final Widget child;

  @override
  Widget build(BuildContext context) {
    if (!visible) return child;
    final dark = Theme.of(context).brightness == Brightness.dark;
    return Stack(
      fit: StackFit.expand,
      children: [
        Opacity(
          opacity: dark ? 0.06 : 0.35,
          child: Image.asset(
            'assets/ebroker_optimized/support_assistant_wallpaper.webp',
            fit: BoxFit.none,
            scale: 2,
            repeat: ImageRepeat.repeat,
            excludeFromSemantics: true,
            errorBuilder: (context, error, stackTrace) => const SizedBox.shrink(),
          ),
        ),
        child,
      ],
    );
  }
}

class _AssistantTypingIndicator extends StatelessWidget {
  const _AssistantTypingIndicator();

  @override
  Widget build(BuildContext context) {
    final color = Theme.of(context).colorScheme.onSurfaceVariant;
    return Semantics(
      liveRegion: true,
      child: ConversationMessageBubble(
        key: const ValueKey('support-assistant-typing'),
        body: '',
        mine: false,
        beforeBody: Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Flexible(child: AppText('المساعد يكتب…')),
            const SizedBox(width: 8),
            ExcludeSemantics(
              child: ConversationTypingDots(diameter: 5, color: color),
            ),
          ],
        ),
      ),
    );
  }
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
        ? _loadModeration(repository)
        : widget.publicationHold ? repository.publicationHold(widget.id) : repository.listingDecision(widget.id);
    _decision?.ignore();
  }

  Future<Map<String, dynamic>> _loadModeration(SupportRepository repository) async {
    final decision = await repository.moderationNotice(widget.id);
    if (mounted && _scope.isCurrent && decision['scope'] == 'account' &&
        decision['automatic'] == true && (decision['expired'] == true || decision['lifted'] == true) &&
        ref.read(authControllerProvider).asData?.value?.temporaryAccountSuspensionId == widget.id) {
      // Refresh authority after expiry or appeal. Another independent restriction may remain.
      ref.read(authControllerProvider.notifier).refresh().ignore();
    }
    return decision;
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
            const SnackBar(content: AppText('تغيّرت حالة الإعلان. راجع القرار المحدّث.')),
          );
          return;
        }
        await Navigator.of(context).push<void>(MaterialPageRoute(
          builder: (_) => AddPropertyWizardScreen(existingProperty: listing),
        ));
      });

  Future<void> _appealModeration() => _perform(() async {
    final repository = ref.read(supportRepositoryProvider);
    var reason = '';
    final body = await showActorDialog<String>(context: context, ref: ref,
      builder: (dialog) => StatefulBuilder(builder: (_, refresh) => AlertDialog(
        scrollable: true,
        title: const AppText('اعتراض على قرار الدعم'),
        content: TextField(onChanged: (value) => refresh(() => reason = value.trim()),
          maxLength: 5000, minLines: 2, maxLines: 5,
          decoration: (const InputDecoration(labelText: 'سبب الاعتراض')).localized(context)),
        actions: [
          TextButton(onPressed: () => Navigator.pop(dialog), child: const AppText('إلغاء')),
          FilledButton(onPressed: reason.length < 5 ? null : () => Navigator.pop(dialog, reason),
            child: const AppText('أرسل الاعتراض')),
        ],
      )),
    );
    if (body != null && mounted && _scope.isCurrent) {
      await repository.appealModeration(widget.id, body);
    }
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
          if (widget.moderation) {
            return _ModerationDecision(data: data, onAppeal: _busy ? null : _appealModeration);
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
                    title: Text(data['title']?.toString() ?? context.uiText('الإعلان')),
                     subtitle: widget.publicationHold ? null : Text(label))),
            if (data['reason'] case final String reason)
              Card(
                  child: ListTile(
                      title: AppText(needsCorrection ? 'المطلوب تصحيحه' : 'سبب القرار'),
                      subtitle: Text(reason))),
            if (data['until'] case final String deadline) ListTile(title: AppText('ينتهي الإيقاف $deadline بتوقيت اليمن')),
            if (candidate is int)
              ListTile(
                  title: const AppText('عرض الإعلان المشابه'),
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

class _ModerationDecision extends StatelessWidget {
  const _ModerationDecision({required this.data, this.onAppeal});

  final Map<String, dynamic> data;
  final VoidCallback? onAppeal;

  List<Widget> _appeal() {
    final receipt = data['appeal'];
    return [
      if (receipt is Map)
        Card(child: ListTile(
          title: Text(switch (receipt['decision']) {
            'lift' => 'رُفع الإجراء بعد الاعتراض',
            'uphold' => 'أُبقي القرار بعد الاعتراض',
            _ => 'الاعتراض قيد المراجعة',
          }),
          subtitle: Text(['المرجع ${receipt['reference']}',
            if (receipt['reason'] case final String reason) reason].join('\n')),
        )),
      if (data['can_request_review'] == true)
        TextButton(onPressed: onAppeal, child: const AppText('اعترض على القرار')),
    ];
  }

  @override
  Widget build(BuildContext context) {
    if (data['active_account_suspension'] == true && data['scope'] == 'account') {
      final automated = data['automatic'] == true;
      final start = formatSuspensionDate(context, data['started_at']);
      final end = formatSuspensionDate(context, data['ends_at']);
      final reason = data['reason']?.toString().trim();
      return ListView(
        padding: const EdgeInsets.all(AppSpacing.s16),
        children: [
          const AppInlineMessage(
            title: 'حسابك موقوف مؤقتًا',
            message: 'إليك تفاصيل الإيقاف وما يمكنك استخدامه خلال هذه الفترة.',
            tone: AppStatusTone.warning,
            icon: Icons.shield_outlined,
          ),
          const SizedBox(height: AppSpacing.s12),
          if (reason != null && reason.isNotEmpty) ...[
            AppSurface(child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                AppText('سبب الإيقاف', style: Theme.of(context).textTheme.titleSmall),
                const SizedBox(height: AppSpacing.s8),
                SelectableText(reason),
              ],
            )),
            const SizedBox(height: AppSpacing.s12),
          ],
          AppSurface(child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              AppText('المدة بتوقيت اليمن', style: Theme.of(context).textTheme.titleSmall),
              if (start != null) AppListRow(title: 'بداية الإيقاف', subtitle: start),
              if (end != null) AppListRow(title: 'نهاية الإيقاف', subtitle: end),
            ],
          )),
          const SizedBox(height: AppSpacing.s12),
          AppSurface(child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              AppText('الوصول خلال الإيقاف', style: Theme.of(context).textTheme.titleSmall),
              AppListRow(
                leading: const Icon(Icons.check_circle_outline),
                title: 'متاح',
                subtitle: automated ? 'الدعم، سداد المستحقات وحذف الحساب' : 'الرئيسية وحسابي',
              ),
              const AppListRow(
                leading: Icon(Icons.lock_outline),
                title: 'موقوف مؤقتًا',
                subtitle: 'إعلاناتي والرسائل',
              ),
            ],
          )),
          if (automated) Wrap(spacing: AppSpacing.s8, children: [
            TextButton(onPressed: () => context.push('/support'), child: const AppText('المساعدة والدعم')),
            TextButton(onPressed: () => context.push('/finance/platform-dues'), child: const AppText('المستحقات والسداد')),
            TextButton(onPressed: () => context.push('/account-safety'), child: const AppText('الأمان والخصوصية')),
          ]),
          ..._appeal(),
        ],
      );
    }
    final propertyId = data['property_id'];
    final propertyTitle = data['property_title'] as String?;
    final scope = switch (data['scope']) {
      'listing' || 'image' || 'video' => propertyTitle?.trim().isNotEmpty == true
          ? propertyTitle
          : propertyId is int
              ? 'إعلان رقم $propertyId'
              : 'الإعلان المعني',
      _ => moderationScopeLabel(data['scope']),
    };
    final lifted = data['lifted'] == true;
    final expired = data['expired'] == true && !lifted;
    final title = expired
        ? 'انتهت مدة الإجراء'
        : data['title']?.toString() ?? 'قرار مركز الدعم';
    final reason = data['reason'];
    final until = data['until'];
    return ListView(
      padding: const EdgeInsets.all(AppSpacing.s16),
      children: [
        Card(
          child: ListTile(
            leading: Icon(lifted ? Icons.check_circle_outline : Icons.flag_outlined),
            title: Text(title),
            subtitle: scope == null ? null : Text(scope),
          ),
        ),
        if (until is String && until.isNotEmpty && !lifted && !expired)
          Card(
            child: ListTile(
              leading: const Icon(Icons.schedule_outlined),
              title: const AppText('ينتهي الإجراء'),
              subtitle: Text('${_formatUntil(context, until)} بتوقيت اليمن'),
            ),
          ),
        if (reason is String && reason.isNotEmpty)
          Card(
            child: ListTile(
              title: AppText(lifted ? 'سبب رفع الإجراء' : 'سبب القرار'),
              subtitle: Text(reason),
            ),
          ),
        ..._appeal(),
      ],
    );
  }

  String _formatUntil(BuildContext context, String until) {
    // The API already expresses this date in Yemen's local time.
    final date = DateTime.tryParse('${until.trim()}Z');
    if (date == null) return until;

    final material = MaterialLocalizations.of(context);
    final day = material.formatFullDate(date);
    final time = material.formatTimeOfDay(TimeOfDay.fromDateTime(date));
    return '$day، $time';
  }
}
