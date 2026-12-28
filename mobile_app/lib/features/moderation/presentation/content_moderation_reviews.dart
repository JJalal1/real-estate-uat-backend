import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../data/content_moderation_repository.dart';
import '../domain/content_moderation_models.dart';
import 'content_moderation_forms.dart';

class ModerationEventsView extends ConsumerStatefulWidget {
  const ModerationEventsView(
      {required this.workspace,
      required this.pendingOnly,
      required this.onChanged,
      super.key});
  final ModerationWorkspace workspace;
  final bool pendingOnly;
  final Future<void> Function() onChanged;
  @override
  ConsumerState<ModerationEventsView> createState() =>
      _ModerationEventsViewState();
}

class _ModerationEventsViewState extends ConsumerState<ModerationEventsView> {
  late final ContentModerationRepository _repository;
  List<ModerationEvent> _items = [];
  ModerationPage<ModerationEvent>? _page;
  Object? _error;
  bool _loading = true;
  int _generation = 0;
  String? _status;
  bool get _valid => mounted && _repository.isCurrent;
  @override
  void initState() {
    super.initState();
    _repository = ref.read(contentModerationRepositoryProvider);
    Future.microtask(_load);
  }

  Future<void> _load({bool more = false}) async {
    if (!_valid || (more && (_loading || !(_page?.hasMore ?? false)))) return;
    final generation = ++_generation;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final page = await _repository.events(
          status: widget.pendingOnly ? 'pending' : _status,
          page: more ? _page!.currentPage + 1 : 1);
      if (_valid && generation == _generation) {
        setState(() {
          _items = more
              ? {
                  ...{for (final item in _items) item.id: item},
                  ...{for (final item in page.items) item.id: item}
                }.values.toList()
              : page.items;
          _page = page;
        });
      }
    } catch (error) {
      if (_valid && generation == _generation) {
        setState(() {
          _error = error;
          if (!isTransientApiFailure(error)) {
            _items = [];
            _page = null;
          }
        });
      }
    } finally {
      if (_valid && generation == _generation) setState(() => _loading = false);
    }
  }

  Future<void> _open(ModerationEvent event) async {
    final changed = await showActorDialog<bool>(
        context: context,
        ref: ref,
        barrierDismissible: false,
        builder: (_) => _EventReview(
            id: event.id,
            repository: _repository,
            workspace: widget.workspace));
    if (changed == true && _valid) {
      await _load();
      if (_valid) await widget.onChanged();
    }
  }

  @override
  Widget build(BuildContext context) =>
      ListView(padding: const EdgeInsets.all(16), children: [
        const AppText(
            'تعرض هذه القائمة بيانات المحتوى العام فقط. الرسائل الخاصة لا تدخل طابور الرقابة الآلية.'),
        if (widget.pendingOnly)
          const Padding(
              padding: EdgeInsets.symmetric(vertical: 12),
              child: AppText(
                  'الموافقة تجيز إعادة إرسال النص نفسه عبر مساره الأصلي؛ لا تنشر الإعلان أو تغيّر قواعده تلقائيًا.')),
        if (!widget.pendingOnly)
          DropdownButtonFormField<String>(
              // Flutter 3.27 build compatibility; initialValue was added later.
              // ignore: deprecated_member_use
              value: _status ?? '',
              isExpanded: true,
              decoration: (const InputDecoration(labelText: 'حالة القرار')).localized(context),
              items: [
                const DropdownMenuItem(value: '', child: AppText('كل الحالات')),
                for (final item in moderationStatusLabels.entries)
                  DropdownMenuItem(
                      value: item.key,
                      child: Text(item.value, overflow: TextOverflow.ellipsis))
              ],
              onChanged: _loading
                  ? null
                  : (value) {
                      setState(() {
                        _status = value == '' ? null : value;
                        _items = [];
                        _page = null;
                      });
                      _load();
                    }),
        if (_loading || _error != null)
          AppRefreshStatus(
              loading: _loading,
              error: _error == null ? null : friendlyApiError(_error!),
              onRetry: _load),
        if (!_loading && _error == null && _items.isEmpty)
          const AppEmptyState(
              title: 'لا توجد حالات في هذه التصفية',
              message: 'تظهر هنا القرارات الفعلية بعد استخدام النظام المفعّل.',
              icon: Icons.fact_check_outlined),
        for (final event in _items)
          Card(
              key: ValueKey('moderation-event-${event.id}'),
              child: ListTile(
                  title: Text(
                      '${widget.workspace.surfaceLabel(event.surface)} — ${moderationStatusLabels[event.status] ?? event.status}'),
                  subtitle: Text(
                      '${event.categories.map(widget.workspace.categoryLabel).join('، ')}\n'
                      '${event.fields.map(moderationFieldLabel).join('، ')}'
                      '${event.createdAt == null ? '' : '\n${_date(context, event.createdAt!)}'}'),
                  trailing: const Icon(Icons.chevron_left),
                  onTap: () => _open(event))),
        if (_page?.hasMore == true)
          OutlinedButton(
              onPressed: _loading ? null : () => _load(more: true),
              child: const AppText('تحميل المزيد')),
      ]);
}

String _date(BuildContext context, DateTime value) =>
    MaterialLocalizations.of(context)
        .formatFullDate(value.toUtc().add(const Duration(hours: 3)));

class _EventReview extends StatefulWidget {
  const _EventReview(
      {required this.id, required this.repository, required this.workspace});
  final int id;
  final ContentModerationRepository repository;
  final ModerationWorkspace workspace;
  @override
  State<_EventReview> createState() => _EventReviewState();
}

class _EventReviewState extends State<_EventReview> {
  ModerationEventDetail? _detail;
  bool _loading = true, _busy = false, _conflict = false;
  Object? _error;
  String? _reason;
  String? _severity;
  bool get _valid => mounted && widget.repository.isCurrent;
  @override
  void initState() {
    super.initState();
    Future.microtask(_load);
  }

  Future<void> _load() async {
    if (!_valid || _busy) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final detail = await widget.repository.event(widget.id);
      if (_valid) {
        setState(() {
          _detail = detail;
          _conflict = false;
        });
      }
    } catch (error) {
      if (_valid) {
        setState(() {
          _error = error;
          _detail = null;
        });
      }
    } finally {
      if (_valid) setState(() => _loading = false);
    }
  }

  Future<void> _decide(String decision) async {
    final detail = _detail;
    if (!_valid ||
        _busy ||
        _loading ||
        _reason == null ||
        _conflict ||
        detail?.event.canReview != true ||
        !widget.workspace.canReview) {
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await widget.repository.decide(widget.id,
          revision: detail!.event.revision,
          decision: decision,
          reason: _reason!,
          severity: decision == 'reject' && _reason == 'policy_violation' &&
                  !detail.previewRedacted && detail.pendingFields.isNotEmpty
              ? _severity : null);
      if (mounted && widget.repository.isCurrent) Navigator.pop(context, true);
    } catch (error) {
      if (_valid) {
        setState(() {
          _error = error;
          _conflict = moderationConflict(error);
          if (!_conflict &&
              !isTransientApiFailure(error) &&
              moderationFieldErrors(error).isEmpty) {
            _detail = null;
          }
        });
      }
    } finally {
      if (_valid) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final detail = _detail;
    final canReview = detail?.event.canReview == true &&
        detail?.event.status == 'pending' &&
        widget.workspace.canReview;
    return Directionality(
        textDirection: TextDirection.rtl,
        child: PopScope(
            canPop: !_busy,
            child: AlertDialog(
              scrollable: true,
              insetPadding:
                  const EdgeInsets.symmetric(horizontal: 12, vertical: 24),
              title: const AppText('مراجعة المحتوى العام'),
              content: SizedBox(
                  width: 560,
                  child: Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        if (_loading) const LinearProgressIndicator(),
                        if (_error != null) ...[
                          Text(friendlyApiError(_error!),
                              style: TextStyle(
                                  color: Theme.of(context).colorScheme.error)),
                          TextButton(
                              onPressed: _busy ? null : _load,
                              child: const AppText('قراءة الحالة الحالية')),
                        ],
                        if (detail != null) ...[
                          Text(
                              widget.workspace
                                  .surfaceLabel(detail.event.surface),
                              style: Theme.of(context).textTheme.titleMedium),
                          Text(moderationStatusLabels[detail.event.status] ??
                              detail.event.status),
                          const SizedBox(height: 12),
                          for (final field in detail.pendingFields.entries) ...[
                            Text(moderationFieldLabel(field.key),
                                style: Theme.of(context).textTheme.titleSmall),
                            Text(field.value),
                            const SizedBox(height: 12),
                          ],
                          if (detail.previewRedacted)
                            const AppText('حُجبت البيانات الشخصية من المعاينة.'),
                          if (detail.pendingFields.isEmpty &&
                              !detail.previewRedacted)
                            const AppText(
                                'لا يوجد نص معلق متاح في هذه الحالة. يُحتفظ بسجل القرار المسموح فقط.'),
                          if (canReview) ...[
                            const AppText(
                                'السماح يجيز إعادة إرسال النص نفسه. لا ينشر إعلانًا أو يغيّر السعي أو صلاحيات الحساب.'),
                            const SizedBox(height: 12),
                            DropdownButtonFormField<String>(
                                // Flutter 3.27 build compatibility; initialValue was added later.
                                // ignore: deprecated_member_use
                                value: _reason,
                                isExpanded: true,
                                decoration: (const InputDecoration(
                                    labelText: 'سبب القرار')).localized(context),
                                items: [
                                  for (final reason
                                      in moderationDecisionReasons.entries)
                                    DropdownMenuItem(
                                        value: reason.key,
                                        child: Text(reason.value,
                                            overflow: TextOverflow.ellipsis))
                                ],
                                onChanged: _busy
                                    ? null
                                    : (value) =>
                                        setState(() => _reason = value)),
                            if (_reason == 'policy_violation' &&
                                !detail.previewRedacted && detail.pendingFields.isNotEmpty)
                              DropdownButtonFormField<String>(
                                key: const ValueKey('moderation-violation-severity'),
                                // ignore: deprecated_member_use
                                value: _severity,
                                isExpanded: true,
                                decoration: (const InputDecoration(labelText: 'درجة المخالفة')).localized(context),
                                hint: const AppText('بسيطة إن لم تُحدّد'),
                                items: [
                                  for (final entry in moderationViolationSeverityLabels.entries)
                                    DropdownMenuItem(value: entry.key, child: Text(entry.value)),
                                ],
                                onChanged: _busy ? null : (value) => setState(() => _severity = value),
                              ),
                          ],
                          if (detail.decisions.isNotEmpty) ...[
                            const Divider(),
                            AppText('سجل قرارات المراجعة',
                                style: Theme.of(context).textTheme.titleMedium),
                            for (final decision in detail.decisions)
                              Padding(
                                  padding: const EdgeInsets.only(top: 8),
                                  child: Text(
                                      '${decision.decision == 'approve' ? 'السماح بإعادة الإرسال' : 'رفض النص'} — '
                                      '${moderationDecisionReasons[decision.reason] ?? decision.reason}\n'
                                      'المراجع: ${decision.reviewerId}${decision.createdAt == null ? '' : ' — ${_date(context, decision.createdAt!)}'}')),
                          ],
                        ],
                      ])),
              actions: [
                TextButton(
                    onPressed:
                        _busy ? null : () => Navigator.pop(context, false),
                    child: const AppText('إغلاق')),
                if (canReview) ...[
                  OutlinedButton(
                      key: const ValueKey('moderation-reject'),
                      onPressed: _busy ||
                              _loading ||
                              _conflict ||
                              !const {
                                'policy_violation',
                                'insufficient_context'
                              }.contains(_reason)
                          ? null
                          : () => _decide('reject'),
                      child: const AppText('رفض النص')),
                  FilledButton(
                      key: const ValueKey('moderation-approve'),
                      onPressed: _busy ||
                              _loading ||
                              _conflict ||
                              !const {'false_positive', 'context_allowed'}
                                  .contains(_reason)
                          ? null
                          : () => _decide('approve'),
                      child: const AppText('السماح بإعادة الإرسال')),
                ],
              ],
            )));
  }
}
