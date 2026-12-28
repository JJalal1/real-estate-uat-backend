import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import '../../../core/widgets/acceptance_network_image.dart';
import '../../properties/presentation/property_video_section.dart';
import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/platform/client_request_key.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../messages/data/message_repository.dart';
import '../../moderation/domain/content_moderation_models.dart';
import '../data/support_repository.dart';
import '../data/support_workspace_repository.dart';
import '../domain/support_models.dart';
import '../domain/support_workspace_models.dart';
import 'support_customer_chat_screen.dart';
import 'support_evidence.dart';

class SupportReportTaskScreen extends ConsumerStatefulWidget {
  const SupportReportTaskScreen({
    super.key,
    required this.task,
    this.manager = false,
    this.actingAsAgent = false,
  });

  final SupportTaskItem task;
  final bool manager;
  final bool actingAsAgent;

  @override
  ConsumerState<SupportReportTaskScreen> createState() =>
      _SupportReportTaskScreenState();
}

class _SupportReportTaskScreenState
    extends ConsumerState<SupportReportTaskScreen> {
  late final AccountRequestScope _scope;
  late Future<Map<String, dynamic>> _data;
  final _requestKeys = <String, String>{};
  int _page = 1;
  String? _reportTypeFilter;
  bool _busy = false;

  SupportWorkspaceRepository get _repo =>
      ref.read(supportWorkspaceRepositoryProvider);

  @override
  void initState() {
    super.initState();
    _scope = ref.read(accountRequestScopeProvider);
    _load();
  }

  void _load() {
    _data =
        _repo.reportGroup(widget.task.id, page: _page, type: _reportTypeFilter);
    _data.ignore();
  }

  void _notice(String message) {
    if (mounted && _scope.isCurrent) {
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(message)));
    }
  }

  Future<void> _run(Future<void> Function() action) async {
    if (_busy || !_scope.isCurrent) return;
    setState(() => _busy = true);
    try {
      await action();
      if (!mounted || !_scope.isCurrent) return;
      ref.read(supportWorkspaceRevisionProvider.notifier).state++;
      setState(_load);
    } catch (error) {
      _notice(friendlyApiError(error));
    } finally {
      if (mounted && _scope.isCurrent) setState(() => _busy = false);
    }
  }

  Future<void> _decision(
    String action,
    String label, {
    int? propertyId,
    int? moderationId,
    int? caseId,
  }) async {
    final confirmingViolation = action == 'confirm_violation';
    final reasonField = switch (action) {
      'confirm_violation' => 'سبب إثبات المخالفة',
      'hide_image' || 'hide_video' => 'السبب الذي سيظهر لصاحب الإعلان',
      _ when action.endsWith('_listing') => 'السبب الذي سيظهر لصاحب الإعلان',
      _ when action.endsWith('_account') || action == 'lift' =>
        'السبب الذي سيظهر لصاحب الحساب',
      _ => 'سبب القرار',
    };
    final input = await _prompt(
      label,
      field: reasonField,
      days: action.startsWith('suspend_'),
      requiresSeverity: confirmingViolation,
    );
    if (input == null || !mounted || !_scope.isCurrent) return;
    final key = _requestKeys.putIfAbsent(
      '$action/$propertyId/$moderationId/$caseId/${input.$1}/${input.$2}/${input.$3}',
      newClientRequestKey,
    );
    await _run(() async {
      await _repo.decideReportGroup(widget.task.id, {
        'action': action,
        'reason': input.$1,
        'client_key': key,
        if (propertyId != null) 'property_id': propertyId,
        if (moderationId != null) 'moderation_id': moderationId,
        if (caseId != null) 'case_id': caseId,
        if (input.$3 != null) 'severity': input.$3,
        if (input.$2 != null)
          'expires_at': DateTime.now()
              .toUtc()
              .add(Duration(days: input.$2!))
              .toIso8601String(),
      });
      _notice(confirmingViolation ? 'سُجّل إثبات المخالفة.' : 'تم حفظ الإجراء.');
      if (action == 'resolve' || action == 'dismiss') {
        if (mounted && _scope.isCurrent) Navigator.of(context).pop();
      }
    });
  }

  Future<(String, int?, String?)?> _prompt(
    String title, {
    required String field,
    bool days = false,
    bool requiresSeverity = false,
    int minimum = 3,
    int maximum = 2000,
    String submit = 'حفظ',
  }) {
    String text = '';
    String count = '';
    String? severity;
    return showActorDialog<(String, int?, String?)>(
      context: context,
      ref: ref,
      builder: (dialog) => StatefulBuilder(builder: (_, refresh) {
        final duration = int.tryParse(count.replaceAllMapped(
          RegExp(r'[٠-٩۰-۹]'),
          (match) => (match[0]!.codeUnitAt(0) & 15).toString(),
        ));
        return AlertDialog(
          scrollable: true,
          title: Text(title),
          content: Column(mainAxisSize: MainAxisSize.min, children: [
            TextField(
              minLines: 2,
              maxLines: 5,
              maxLength: maximum,
              decoration: (InputDecoration(labelText: field)).localized(context),
              onChanged: (value) => refresh(() => text = value.trim()),
            ),
            if (days)
              TextField(
                keyboardType: TextInputType.number,
                decoration:
                    (const InputDecoration(labelText: 'مدة الإيقاف بالأيام')).localized(context),
                onChanged: (value) => refresh(() => count = value.trim()),
              ),
            if (requiresSeverity)
              DropdownButtonFormField<String>(
                key: const ValueKey('report-violation-severity'),
                isExpanded: true,
                decoration: (const InputDecoration(labelText: 'درجة المخالفة')).localized(context),
                items: [
                  for (final entry in moderationViolationSeverityLabels.entries)
                    DropdownMenuItem(value: entry.key, child: Text(entry.value)),
                ],
                onChanged: (value) => refresh(() => severity = value),
              ),
          ]),
          actions: [
            TextButton(
                onPressed: () => Navigator.pop(dialog),
                child: const AppText('إلغاء')),
            FilledButton(
              onPressed: text.length >= minimum &&
                      (!days || (duration ?? 0) > 0) &&
                      (!requiresSeverity || severity != null)
                  ? () => Navigator.pop(dialog, (text, days ? duration : null, severity))
                  : null,
              child: Text(submit),
            ),
          ],
        );
      }),
    );
  }

  Future<void> _contact(Map<String, dynamic> report) async {
    final caseId = report['id'] as int;
    final name = report['reporter_name']?.toString();
    if (report['contacted'] == true) {
      await _openChat(caseId, name);
      return;
    }
    final input = await _prompt(
      'مراسلة المبلّغ',
      field: 'الرسالة',
      minimum: 2,
      maximum: 5000,
      submit: 'إرسال',
    );
    if (input == null || !mounted || !_scope.isCurrent) return;
    final key = _requestKeys.putIfAbsent(
        'contact/$caseId/${input.$1}', newClientRequestKey);
    await _run(() async {
      final sent =
          await _repo.contactReporter(widget.task.id, caseId, input.$1, key);
      if (!mounted || !_scope.isCurrent) return;
      await _openChat(sent, name);
    });
  }

  Future<void> _openChat(int caseId, String? name) =>
      Navigator.of(context).push<void>(
        MaterialPageRoute(
            builder: (_) => ActorBoundPage(
                  title: 'محادثة الدعم',
                  requestScope: _scope,
                  builder: (_) => SupportCustomerChatScreen(
                      caseId: caseId, requesterName: name),
                )),
      );

  Future<void> _openConversation(
      int reportId, int caseId, List<SupportAttachment> files) async {
    final proceed = await showActorDialog<bool>(
      context: context,
      ref: ref,
      builder: (dialog) => AlertDialog(
        title: const AppText('عرض أدلة المحادثة'),
        content:
            const AppText('يُسجَّل اطلاعك على محتوى المحادثة الخاصة لهذا البلاغ.'),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(dialog, false),
              child: const AppText('إلغاء')),
          FilledButton(
              onPressed: () => Navigator.pop(dialog, true),
              child: const AppText('عرض الأدلة')),
        ],
      ),
    );
    if (proceed != true || !mounted || !_scope.isCurrent) return;
    try {
      final content = await ref
          .read(messageRepositoryProvider)
          .openReportedContent(reportId);
      if (!mounted || !_scope.isCurrent) return;
      await showActorDialog<void>(
        context: context,
        ref: ref,
        builder: (dialog) => AlertDialog(
          title: const AppText('أدلة البلاغ'),
          content: SizedBox(
              width: 480,
              child: ListView(shrinkWrap: true, children: [
                const AppStatusBadge(
                    label: 'الاطلاع للمراجع المخوّل',
                    tone: AppStatusTone.info,
                    icon: Icons.lock_outline),
                const SizedBox(height: 8),
                if (content.evidenceStatus == 'unavailable')
                  const AppText('تعذّر إثبات محتوى المحادثة وقت البلاغ.')
                else if (content.evidenceMode == 'message')
                  const AppText('الرسالة المحددة وقت البلاغ')
                else if (content.evidenceStatus != null)
                  const AppText('رسائل المحادثة حتى وقت البلاغ'),
                if (_date(content.reportedAt) case final String reportedAt)
                  Text('وقت البلاغ · $reportedAt'),
                if (content.evidencePropertyTitle case final String title)
                  Text(title),
                for (final message in content.messages)
                  ListTile(
                      title: Text(message.senderName),
                      subtitle: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(message.body),
                          if (_date(message.createdAt) case final String time)
                            Text(time),
                        ],
                      )),
                if (files.isNotEmpty) ...[
                  const AppSectionHeader(title: 'المرفقات المحفوظة مع البلاغ'),
                  for (final file in files)
                    SupportAttachmentButton(
                        caseId: caseId, file: file, staff: true),
                ],
              ])),
          actions: [
            TextButton(
                onPressed: () => Navigator.pop(dialog),
                child: const AppText('إغلاق'))
          ],
        ),
      );
      if (mounted && _scope.isCurrent) setState(_load);
    } catch (error) {
      _notice(friendlyApiError(error));
    }
  }

  Future<void> _listing(int caseId) async {
    try {
      final listing = await _repo.reportedListing(widget.task.id, caseId);
      if (!mounted || !_scope.isCurrent) return;
      await showActorDialog<void>(
          context: context,
          ref: ref,
          builder: (dialog) => AlertDialog(
                scrollable: true,
                title: const AppText('تفاصيل الإعلان'),
                content: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      if (listing['historical_listing']
                          case final Map<String, dynamic> historical) ...[
                        const AppSectionHeader(title: 'وقت البلاغ'),
                        ..._listingText(historical),
                        const SizedBox(height: 12),
                      ],
                      const AppSectionHeader(title: 'بيانات الإعلان الحالية'),
                      ..._listingText(listing),
                      AppText('إعلان رقم ${listing['id']}'),
                      if (listing['video'] case final Map<String, dynamic> video)
                        PropertyVideoSection(video: video, authenticated: true),
                      if (listing['visible'] != true)
                        const AppText('الإعلان غير معروض حاليًا'),
                      for (final (index, image)
                          in _rows(listing['images']).indexed)
                        TextButton.icon(
                          onPressed: () => _listingImage(caseId, image),
                          icon: const Icon(Icons.photo_outlined),
                          label: AppText('صورة ${index + 1}'),
                        ),
                    ]),
                actions: [
                  TextButton(
                      onPressed: () => Navigator.pop(dialog),
                      child: const AppText('إغلاق'))
                ],
              ));
    } catch (error) {
      _notice(friendlyApiError(error));
    }
  }

  List<Widget> _listingText(Map<String, dynamic> listing) => [
        if (listing['title'] case final String title) Text(title),
        if (listing['address'] case final String address) Text(address),
        if (listing['price'] != null)
          Text('${listing['price']} ${listing['currency'] ?? ''}'),
        if (listing['description'] case final String description)
          Text(description),
      ];

  Future<void> _listingImage(int caseId, Map<String, dynamic> image) async {
    try {
      final url = image['legacy_url']?.toString();
      final preview = url != null && Uri.tryParse(url)?.scheme == 'https'
          ? acceptanceNetworkImage(url)
          : Image.memory(Uint8List.fromList(await _repo.reportedListingPhoto(
              widget.task.id, caseId, image['id'] as int)));
      if (!mounted || !_scope.isCurrent) return;
      await showActorDialog<void>(
          context: context,
          ref: ref,
          builder: (_) => Dialog(
                child: InteractiveViewer(child: preview),
              ));
    } catch (error) {
      _notice(friendlyApiError(error));
    }
  }

  void _profile(Map<String, dynamic> account) {
    showActorDialog<void>(
        context: context,
        ref: ref,
        builder: (dialog) => AlertDialog(
              title: const AppText('الملف الشخصي للحساب المبلّغ عنه'),
              content: Column(
                  mainAxisSize: MainAxisSize.min,
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(account['name']?.toString() ?? ''),
                    AppText('حساب رقم ${account['id']}'),
                    Text(_accountStatus(account['status'])),
                    if (account['governorate'] case final String region)
                      Text(region),
                    if (account['verified'] == true) const AppText('حساب موثّق'),
                  ]),
              actions: [
                TextButton(
                    onPressed: () => Navigator.pop(dialog),
                    child: const AppText('إغلاق'))
              ],
            ));
  }

  @override
  Widget build(BuildContext context) {
    ref.watch(accountRequestScopeProvider);
    return Scaffold(
      appBar: const AppAppBar(title: 'مراجعة البلاغات'),
      body: !_scope.isCurrent
          ? const SizedBox.shrink()
          : FutureBuilder(
              future: _data,
              builder: (context, snapshot) {
                if (snapshot.connectionState != ConnectionState.done) {
                  return const AppLoadingState();
                }
                if (snapshot.hasError) {
                  return AppErrorState(
                      message: friendlyApiError(snapshot.error!),
                      onRetry: () => setState(_load));
                }
                final data = snapshot.data!;
                final account = data['target'] as Map<String, dynamic>;
                final rights = data['permissions'] as Map<String, dynamic>;
                final open = rights['decide'] == true;
                final last = data['last_page'] as int;
                final reports = _rows(data['reports']);
                final actions = _rows(data['actions']);
                final counts = data['report_counts'] as Map<String, dynamic>?;
                final canEscalateEvidence = open &&
                    rights['conversation'] != true &&
                    !widget.manager &&
                    widget.task.isMine &&
                    data['status'] != 'escalated' &&
                    reports.any(
                        (report) => report['conversation_report_id'] != null);
                return RefreshIndicator(
                  onRefresh: () async {
                    setState(_load);
                    try {
                      await _data;
                    } catch (_) {/* The view shows the error. */}
                  },
                  child: ListView(
                    padding: const EdgeInsets.all(16),
                    physics: const AlwaysScrollableScrollPhysics(),
                    children: [
                      Card(
                          child: ListTile(
                        leading: const Icon(Icons.person_outline, size: 20),
                        title: Text(account['name']?.toString() ??
                            context.uiText('الحساب المبلّغ عنه')),
                        subtitle: Text(supportReportCount(
                            data['total_reports'] as int,
                            data['distinct_reporters'] as int)),
                        trailing: const Icon(Icons.chevron_left, size: 18),
                        onTap: () => _profile(account),
                      )),
                      const SizedBox(height: 12),
                      _reportTypeChips(data['total_reports'] as int, counts),
                      const SizedBox(height: 8),
                      const AppSectionHeader(title: 'البلاغات'),
                      if (_reportTypeFilter != null)
                        Padding(
                          padding: const EdgeInsets.symmetric(vertical: 8),
                          child: AppText(arabicDigits(
                              'نتائج التصفية · ${data['filtered_total'] ?? reports.length}')),
                        ),
                      if (canEscalateEvidence)
                        Align(
                          alignment: AlignmentDirectional.centerStart,
                          child: TextButton.icon(
                            onPressed: _busy ? null : _escalateEvidence,
                            icon: const Icon(Icons.lock_outline),
                            label: const AppText('تصعيد لمراجعة أدلة المحادثة'),
                          ),
                        ),
                      if (reports.isEmpty)
                        const AppText('لا توجد بلاغات ضمن هذه التصفية.')
                      else
                        Card(
                          child: Column(children: [
                            for (final (index, report) in reports.indexed) ...[
                              if (index > 0) const Divider(height: 1),
                              _reportRow(report, account, rights, actions),
                            ],
                          ]),
                        ),
                      if (last > 1)
                        Row(
                            mainAxisAlignment: MainAxisAlignment.center,
                            children: [
                              TextButton(
                                  onPressed: _page <= 1 || _busy
                                      ? null
                                      : () => setState(() {
                                            _page--;
                                            _load();
                                          }),
                                  child: const AppText('السابق')),
                              Text('$_page / $last'),
                              TextButton(
                                  onPressed: _page >= last || _busy
                                      ? null
                                      : () => setState(() {
                                            _page++;
                                            _load();
                                          }),
                                  child: const AppText('التالي')),
                            ]),
                      if (actions.isNotEmpty)
                        Card(
                          child: ExpansionTile(
                            leading: const Icon(Icons.history, size: 20),
                            title: const AppText('سجل الإجراءات'),
                            subtitle:
                                AppText(arabicDigits('${actions.length} إجراء')),
                            children: [
                              for (final action in actions)
                                _actionCard(action, rights),
                            ],
                          ),
                        ),
                      if (open)
                        Wrap(spacing: 8, children: [
                          FilledButton(
                              onPressed: _busy
                                  ? null
                                  : () => _decision(
                                      'resolve', 'إغلاق المهمة بعد المراجعة'),
                              child: const AppText('إنهاء المراجعة')),
                          OutlinedButton(
                              onPressed: _busy
                                  ? null
                                  : () => _decision('dismiss', 'رفض البلاغات'),
                              child: const AppText('رفض البلاغات')),
                          if (widget.manager && data['status'] == 'escalated')
                            TextButton(
                                onPressed: _busy ? null : _returnToSupport,
                                child: const AppText('إعادة المهمة للدعم')),
                        ]),
                    ],
                  ),
                );
              },
            ),
    );
  }

  Widget _reportTypeChips(int total, Map<String, dynamic>? counts) => Wrap(
        spacing: 6,
        children: [
          for (final (type, label, count) in [
            (null, 'جميع البلاغات', total),
            ('listing', 'إعلانات', counts?['listing'] as int?),
            if (counts != null)
              ('feedback', 'التعليقات والتقييمات', counts['feedback'] as int?),
          ])
            ChoiceChip(
              label: Row(mainAxisSize: MainAxisSize.min, children: [
                Text(label),
                if (count != null) ...[
                  const SizedBox(width: 6),
                  Text(arabicDigits('$count')),
                ],
              ]),
              selected: type == _reportTypeFilter,
              onSelected: _busy
                  ? null
                  : (_) {
                      if (type == _reportTypeFilter) return;
                      setState(() {
                        _reportTypeFilter = type;
                        _page = 1;
                        _load();
                      });
                    },
            ),
        ],
      );

  Widget _reportRow(
    Map<String, dynamic> report,
    Map<String, dynamic> account,
    Map<String, dynamic> rights,
    List<Map<String, dynamic>> actions,
  ) {
    final property = report['property'] as Map<String, dynamic>?;
    final type = _reportType(report);
    final propertyTitle = property?['title'];
    final target =
        report['type'] == 'listing' ? propertyTitle : report['reporter_name'];
    final description = [type, if (target is String) target].join(' · ');
    return ListTile(
      dense: true,
      leading: Icon(
        report['type'] == 'listing' ? Icons.home_outlined : Icons.flag_outlined,
        size: 18,
      ),
      title: Text(_reason(report['reason'])),
      subtitle: Text(
        description,
        maxLines: 1,
        overflow: TextOverflow.ellipsis,
      ),
      trailing: const Icon(Icons.chevron_left, size: 18),
      onTap: _busy ? null : () => _showReport(report, account, rights, actions),
    );
  }

  Future<void> _showReport(
    Map<String, dynamic> report,
    Map<String, dynamic> account,
    Map<String, dynamic> rights,
    List<Map<String, dynamic>> actions,
  ) async {
    final property = report['property'] as Map<String, dynamic>?;
    final caseId = report['id'] as int;
    final files =
        _rows(report['files']).map(SupportAttachment.fromJson).toList();
    final conversation = report['conversation_report_id'] as int?;
    final evidence = report['evidence'] as Map<String, dynamic>?;
    final historicalListing = evidence?['listing'];
    final historicalBody = evidence?['body'];
    final rating = evidence?['rating'];
    final contentId = evidence?['target_id'];
    final contentStatus = report['content_status'];
    final contentType = report['type'];
    final listing = report['type'] == 'listing';
    final photo = report['type'] == 'listing_image';
    final video = report['type'] == 'listing_video';
    final propertyId = property?['id'] as int?;
    final belongsToAccount = property?['belongs_to_target'] == true;
    final canModerate = rights['decide'] == true &&
        (listing || photo || video
            ? rights[photo ? 'image' : video ? 'video' : 'listing'] == true &&
                propertyId != null &&
                belongsToAccount
            : rights['account'] == true);
    final targetActions = actions.where((action) =>
        action['effective'] == true &&
        (photo
            ? action['scope'] == 'image' && action['image_id'] == report['image_id']
            : video
            ? action['scope'] == 'video' && action['video_id'] == report['video_id']
            : listing
            ? action['scope'] == 'listing' &&
                propertyId != null &&
                action['property_id'] == propertyId
            : action['scope'] == 'account'));

    await showActorDialog<void>(
      context: context,
      ref: ref,
      builder: (dialog) => AlertDialog(
        scrollable: true,
        title: Text(_reason(report['reason'])),
        content: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          mainAxisSize: MainAxisSize.min,
          children: [
            AppStatusBadge(label: _reportType(report)),
            const SizedBox(height: 8),
            if (report['reporter_name'] case final String name)
              Text('المبلّغ: $name'),
            if (_date(report['created_at']) case final String date)
              Text('وقت تقديم البلاغ: $date'),
            if (report['details'] case final String details)
              if (details.trim().isNotEmpty) ...[
                const SizedBox(height: 8),
                Text(details),
              ],
            if (!listing && !photo)
              ListTile(
                dense: true,
                contentPadding: EdgeInsets.zero,
                leading: const Icon(Icons.person_outline, size: 18),
                title: const AppText('فتح ملف المستخدم'),
                subtitle: Text(account['name']?.toString() ?? ''),
                trailing: const Icon(Icons.chevron_left, size: 18),
                onTap: () => _profile(account),
              ),
            if (property != null)
              ListTile(
                dense: true,
                contentPadding: EdgeInsets.zero,
                leading: const Icon(Icons.home_outlined, size: 18),
                title: Text(photo ? 'فتح الصورة المبلّغ عنها' : listing
                    ? 'فتح الإعلان المبلّغ عنه'
                    : 'فتح الإعلان المرتبط'),
                subtitle: Text(property['title'].toString()),
                trailing: const Icon(Icons.chevron_left, size: 18),
                onTap: () => _listing(caseId),
              )
            else if (listing)
              const AppText('الإعلان غير متاح حاليًا.'),
            if (historicalListing is Map<String, dynamic> ||
                historicalBody is String ||
                rating is int)
              _reportSnapshot([
                if (historicalListing is Map<String, dynamic>)
                  ..._listingText(historicalListing),
                if (historicalBody is String) Text(historicalBody),
                if (rating is int) AppText(arabicDigits('التقييم: $rating من 5')),
              ]),
            if (evidence == null &&
                const {'listing', 'comment', 'rating'}.contains(report['type']))
              const AppText('تعذّر إثبات لقطة تاريخية لهذا البلاغ.'),
            for (final file in files)
              SupportAttachmentButton(caseId: caseId, file: file, staff: true),
            if (rights['decide'] == true && report['can_confirm_violation'] == true)
              TextButton.icon(
                key: const ValueKey('report-confirm-violation'),
                icon: const Icon(Icons.fact_check_outlined),
                onPressed: _busy ? null : () {
                  Navigator.of(dialog).pop();
                  _decision('confirm_violation', 'إثبات المخالفة', caseId: caseId);
                },
                label: const AppText('إثبات المخالفة'),
              ),
            if (rights['content'] == true && rights['decide'] == true &&
                contentId is int && (contentType == 'comment' || contentType == 'rating') &&
                (contentStatus == 'visible' || contentStatus == 'hidden'))
              TextButton(
                onPressed: _busy ? null : () {
                  Navigator.of(dialog).pop();
                  _moderateContribution(contentId, contentType == 'rating', contentStatus == 'hidden');
                },
                child: Text(contentStatus == 'hidden' ? 'أعد إظهار المحتوى' : 'أخفِ المحتوى'),
              ),
            Wrap(spacing: 8, children: [
              if (conversation != null &&
                  rights['conversation'] == true &&
                  rights['decide'] == true)
                TextButton(
                  onPressed: () =>
                      _openConversation(conversation, caseId, files),
                  child: const AppText('عرض الأدلة'),
                ),
              if (report['reporter_id'] != null &&
                  (report['can_open_chat'] == true ||
                      (rights['contact'] == true &&
                          report['contacted'] != true)))
                TextButton(
                  onPressed: _busy
                      ? null
                      : () {
                          Navigator.of(dialog).pop();
                          _contact(report);
                        },
                  child: AppText(report['contacted'] == true
                      ? 'فتح المحادثة مع المبلّغ'
                      : 'مراسلة المبلّغ'),
                ),
            ]),
            if (canModerate || targetActions.isNotEmpty) ...[
              const Divider(),
              Text(photo ? 'الإجراء على الصورة' : video ? 'الإجراء على الفيديو' : listing ? 'الإجراء على الإعلان' : 'الإجراء على المستخدم',
                  style: Theme.of(context).textTheme.titleSmall),
              for (final action in targetActions) _activeActionBadge(action),
              if (canModerate)
                for (final (action, label, icon) in photo
                    ? const [('hide_image', 'إخفاء الصورة', Icons.hide_image_outlined)]
                    : video
                    ? const [('hide_video', 'إخفاء الفيديو', Icons.videocam_off_outlined)]
                    : listing
                    ? const [
                        (
                          'suspend_listing',
                          'إيقاف الإعلان مؤقتًا',
                          Icons.schedule
                        ),
                        (
                          'ban_listing',
                          'حظر الإعلان نهائيًا',
                          Icons.block_outlined
                        ),
                      ]
                    : const [
                        (
                          'suspend_account',
                          'إيقاف المستخدم مؤقتًا',
                          Icons.schedule
                        ),
                        (
                          'ban_account',
                          'حظر المستخدم نهائيًا',
                          Icons.block_outlined
                        ),
                      ])
                  ListTile(
                    dense: true,
                    contentPadding: EdgeInsets.zero,
                    leading: Icon(icon, size: 18),
                    title: Text(label),
                    trailing: const Icon(Icons.chevron_left, size: 18),
                    onTap: _busy
                        ? null
                        : () {
                            Navigator.of(dialog).pop();
                            _decision(action, label,
                                propertyId: listing ? propertyId : null,
                                caseId: photo || video ? caseId : null);
                          },
                  ),
            ],
          ],
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialog),
            child: const AppText('إغلاق'),
          ),
        ],
      ),
    );
  }

  Widget _reportSnapshot(List<Widget> children) => Padding(
        padding: const EdgeInsets.symmetric(vertical: 8),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          AppText('وقت البلاغ', style: Theme.of(context).textTheme.titleSmall),
          ...children,
        ]),
      );

  Future<void> _moderateContribution(int id, bool rating, bool restoring) async {
    final support = ref.read(supportRepositoryProvider);
    if (restoring) {
      final confirmed = await showActorDialog<bool>(context: context, ref: ref,
        builder: (dialog) => AlertDialog(
          title: const AppText('إعادة إظهار المحتوى للزوار'),
          actions: [
            TextButton(onPressed: () => Navigator.pop(dialog), child: const AppText('إلغاء')),
            FilledButton(onPressed: () => Navigator.pop(dialog, true), child: const AppText('أعد الإظهار')),
          ],
        ));
      if (confirmed != true || !mounted || !_scope.isCurrent) return;
      await _run(() => rating ? support.restoreRating(id) : support.restoreComment(id));
    } else {
      final input = await _prompt('إخفاء المحتوى', field: 'سبب الإخفاء', minimum: 5, maximum: 500);
      if (input == null || !mounted || !_scope.isCurrent) return;
      await _run(() => rating ? support.hideRating(id, input.$1) : support.hideComment(id, input.$1));
    }
  }

  Widget _activeActionBadge(Map<String, dynamic> action) {
    final until = _date(action['expires_at']);
    return AppStatusBadge(
      label: until == null ? 'حظر قائم' : 'إيقاف قائم حتى $until',
      tone: AppStatusTone.warning,
    );
  }

  Widget _actionCard(Map<String, dynamic> action, Map<String, dynamic> rights) {
    final listing = action['scope'] == 'listing';
    final photo = action['scope'] == 'image';
    final allowed = rights[photo ? 'image' : listing ? 'listing' : 'account'] == true;
    final created = _date(action['created_at']);
    final until = _date(action['expires_at']);
    final lifted = _date(action['lifted_at']);
    final active = action['effective'] == true;
    final propertyTitle = action['property_title']?.toString();
    return Card(
        child: ListTile(
      title: Text(photo ? 'إجراء على صورة إعلان' : listing
          ? propertyTitle ??
              'إجراء على إعلان رقم ${action['property_id'] ?? 'محذوف'}'
          : 'إجراء على الحساب وإعلاناته'),
      subtitle: AppText([
        action['reason'].toString(),
        if (created != null) 'سُجّل $created',
        if (!active && lifted == null) 'انتهى الإجراء',
        if (until != null) 'موعد انتهاء الإيقاف $until',
        if (active && until == null) 'حظر قائم',
        if (lifted != null) 'رُفع الإجراء $lifted',
        if (action['lift_reason'] case final String reason)
          'سبب الرفع: $reason',
      ].join('\n')),
      trailing: active && allowed
          ? TextButton(
              onPressed: _busy
                  ? null
                  : () => _decision('lift', 'رفع الإجراء',
                      moderationId: action['id'] as int),
              child: const AppText('رفع الإجراء'),
            )
          : null,
    ));
  }

  Future<void> _escalateEvidence() async {
    final input =
        await _prompt('سبب تصعيد أدلة المحادثة', field: 'سبب التصعيد');
    if (input == null || !mounted || !_scope.isCurrent) return;
    await _run(() async {
      await _repo.escalate(widget.task.id, input.$1,
          actingAsAgent: widget.actingAsAgent);
      _notice('تم تصعيد المهمة إلى المدير العام.');
    });
  }

  Future<void> _returnToSupport() async {
    final note = await _prompt('إعادة المهمة للدعم', field: 'التوجيه');
    if (note == null || !mounted || !_scope.isCurrent) return;
    await _run(() async {
      await _repo.resolveEscalation(widget.task.id, note.$1);
      if (mounted && _scope.isCurrent) Navigator.of(context).pop();
    });
  }
}

List<Map<String, dynamic>> _rows(Object? data) =>
    data is List ? data.whereType<Map<String, dynamic>>().toList() : const [];

String? _date(Object? raw) {
  final instant = DateTime.tryParse(raw?.toString() ?? '');
  if (instant == null) return null;
  final time = instant.toUtc().add(const Duration(hours: 3));
  return time.toIso8601String().substring(0, 16).replaceFirst('T', ' ');
}

String _accountStatus(Object? status) => switch (status) {
      'active' => 'حساب نشط',
      'restricted' || 'suspended' => 'حساب موقوف',
      'banned' => 'حساب محظور',
      'deleted' => 'حساب محذوف',
      _ => 'حساب بانتظار التحقق',
    };

String _reportType(Map<String, dynamic> report) => switch (report['type']) {
      'listing' => 'بلاغ عن إعلان',
      'listing_image' => 'بلاغ عن صورة إعلان',
      'listing_video' => 'بلاغ عن فيديو إعلان',
      'advertiser' when report['context_property_id'] != null =>
        'بلاغ عن مستخدم من التعليقات والتقييمات',
      'advertiser' => 'بلاغ عن حساب',
      'conversation_thread' => 'بلاغ عن محادثة',
      'comment' => 'بلاغ عن تعليق',
      'rating' => 'بلاغ عن تقييم',
      _ => 'بلاغ',
    };

String _reason(Object? reason) => switch (reason) {
      'abuse' => 'إساءة',
      'fraud' => 'احتيال',
      'spam' => 'رسائل مزعجة',
      'privacy' => 'انتهاك الخصوصية',
      'duplicate' => 'إعلان مكرر',
      'misleading' => 'معلومات مضللة',
      'harassment' => 'مضايقة',
      'impersonation' => 'انتحال الصفة',
      'dangerous_content' => 'تهديد أو محتوى خطر',
      'child_safety' => 'سلامة القاصرين',
      'intellectual_property' => 'انتهاك حقوق المحتوى',
      _ => 'سبب آخر',
    };
