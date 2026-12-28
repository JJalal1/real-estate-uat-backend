import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/auth_controller.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../data/content_moderation_repository.dart';
import '../domain/content_moderation_models.dart';
import 'content_moderation_enforcement.dart';
import 'content_moderation_forms.dart';
import 'content_moderation_penalty_simulation.dart';
import 'content_moderation_reviews.dart';

class ContentModerationScreen extends ConsumerWidget {
  const ContentModerationScreen({super.key});
  @override
  Widget build(BuildContext context, WidgetRef ref) => ActorBoundPage(
    title: 'الرقابة على المحتوى',
    builder: (_) {
      final user = ref.watch(authControllerProvider).asData?.value;
      if (user?.isActive != true ||
          user?.hasPermission('content.moderate') != true) {
        return const Scaffold(
          appBar: AppAppBar(title: 'الرقابة على المحتوى'),
          body: AppEmptyState(
            title: 'غير متاح لهذا الحساب',
            message: 'تحتاج صلاحية الرقابة على المحتوى للوصول إلى هذا القسم.',
            icon: Icons.lock_outline,
          ),
        );
      }
      return const _ModerationBody();
    },
  );
}

enum _Section {
  overview('نظرة عامة'),
  rules('القواعد'),
  exceptions('الاستثناءات'),
  policies('السياسات'),
  penalties('محاكاة النقاط'),
  enforcement('الإنفاذ والسجل'),
  review('المراجعة البشرية'),
  history('سجل القرارات');

  const _Section(this.label);
  final String label;
}

class _ModerationBody extends ConsumerStatefulWidget {
  const _ModerationBody();
  @override
  ConsumerState<_ModerationBody> createState() => _ModerationBodyState();
}

class _ModerationBodyState extends ConsumerState<_ModerationBody> {
  late final ContentModerationRepository _repository;
  ModerationWorkspace? _workspace;
  Object? _error;
  bool _loading = true, _busy = false;
  _Section _section = _Section.overview;
  int _generation = 0;
  bool get _valid => mounted && _repository.isCurrent;
  @override
  void initState() {
    super.initState();
    _repository = ref.read(contentModerationRepositoryProvider);
    Future.microtask(_load);
  }

  Future<void> _load() async {
    if (!_valid) return;
    final generation = ++_generation;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final value = await _repository.workspace();
      if (_valid && generation == _generation) {
        setState(() => _workspace = value);
      }
    } catch (error) {
      if (_valid && generation == _generation) {
        setState(() {
          _error = error;
          if (!isTransientApiFailure(error)) _workspace = null;
        });
      }
    } finally {
      if (_valid && generation == _generation) setState(() => _loading = false);
    }
  }

  Future<void> _surface(ModerationSurface surface, bool enabled) async {
    if (!_valid || _busy || _workspace?.canManage != true) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await _repository.setSurface(surface.key, enabled, _workspace!.revision);
      if (_valid) await _load();
    } catch (error) {
      if (_valid) {
        setState(() {
          _error = error;
          if (!isTransientApiFailure(error) && !moderationConflict(error)) {
            _workspace = null;
          }
        });
      }
    } finally {
      if (_valid) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final workspace = _workspace;
    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        appBar: AppAppBar(
          title: 'الرقابة على المحتوى',
          actions: [
            IconButton(
              tooltip: 'تحديث الرقابة',
              onPressed: _loading || _busy ? null : _load,
              icon: const Icon(Icons.refresh),
            ),
          ],
        ),
        body: workspace == null
            ? (_loading
                  ? const AppLoadingState()
                  : AppErrorState(
                      message: friendlyApiError(
                        _error ?? StateError('Missing moderation workspace'),
                      ),
                      onRetry: _load,
                    ))
            : !workspace.canRead
            ? const AppEmptyState(
                title: 'غير متاح لهذا الحساب',
                message: 'لا توجد صلاحية قراءة هذا القسم.',
                icon: Icons.lock_outline,
              )
            : Column(
                children: [
                  if (_loading || _error != null)
                    AppRefreshStatus(
                      loading: _loading,
                      error: _error == null ? null : friendlyApiError(_error!),
                      onRetry: _load,
                    ),
                  SingleChildScrollView(
                    scrollDirection: Axis.horizontal,
                    child: Padding(
                      padding: const EdgeInsets.all(12),
                      child: Row(
                        children: [
                          for (final section in _Section.values)
                            if ((section != _Section.penalties ||
                                    workspace.canSimulatePenalties) &&
                                (section != _Section.enforcement ||
                                    workspace.canManageEnforcement))
                              Padding(
                                padding: const EdgeInsetsDirectional.only(
                                  end: 8,
                                ),
                                child: ChoiceChip(
                                  key: ValueKey(
                                    'moderation-tab-${section.name}',
                                  ),
                                  label: Text(section.label),
                                  selected: _section == section,
                                  onSelected: _busy
                                      ? null
                                      : (_) =>
                                            setState(() => _section = section),
                                ),
                              ),
                        ],
                      ),
                    ),
                  ),
                  Expanded(
                    child: switch (_section) {
                      _Section.enforcement =>
                        workspace.canManageEnforcement
                            ? ModerationEnforcement(repository: _repository)
                            : const AppEmptyState(
                                title: 'الإنفاذ غير متاح',
                                message:
                                    'يتطلب هذا القسم صلاحية إدارة الإعدادات.',
                                icon: Icons.lock_outline,
                              ),
                      _Section.penalties =>
                        workspace.canSimulatePenalties
                            ? ModerationPenaltySimulation(
                                repository: _repository,
                              )
                            : const AppEmptyState(
                                title: 'محاكاة النقاط غير متاحة',
                                message:
                                    'يتطلب هذا القسم صلاحية إدارة الإعدادات.',
                                icon: Icons.lock_outline,
                              ),
                      _Section.overview => ListView(
                        padding: const EdgeInsets.all(16),
                        children: [
                          AppSurface(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.stretch,
                              children: [
                                Text(
                                  workspace.hardEnabled
                                      ? 'النظام متاح وفق الأنواع المفعلة'
                                      : 'النظام معطل من إعداد التشغيل',
                                  style: Theme.of(
                                    context,
                                  ).textTheme.titleMedium,
                                ),
                                const SizedBox(height: 8),
                                if (!workspace.hardEnabled)
                                  const AppText(
                                    'حفظ السياسات هنا لا يتجاوز تعطيل النظام من إعداد التشغيل.',
                                  ),
                                const AppText(
                                  'فحص محلي. لا تُعرض المحادثات الخاصة في طابور الرقابة الآلية.',
                                ),
                                const SizedBox(height: 8),
                                Text(
                                  'القواعد: ${workspace.ruleCount} • الاستثناءات: ${workspace.exceptionCount} • للمراجعة: ${workspace.pendingCount}',
                                ),
                              ],
                            ),
                          ),
                          const SizedBox(height: 16),
                          AppText(
                            'التفعيل حسب نوع المحتوى',
                            style: Theme.of(context).textTheme.titleMedium,
                          ),
                          for (final surface in workspace.surfaces)
                            SwitchListTile(
                              key: ValueKey(
                                'moderation-surface-${surface.key}',
                              ),
                              contentPadding: EdgeInsets.zero,
                              title: Text(surface.label),
                              value: surface.enabled,
                              onChanged:
                                  workspace.canManage && !_busy && !_loading
                                  ? (value) => _surface(surface, value)
                                  : null,
                            ),
                          if (!workspace.canManage)
                            const AppText(
                              'هذه الصلاحية للقراءة والمراجعة؛ تعديل القاموس والسياسات يحتاج صلاحية الإدارة الحالية.',
                            ),
                          const SizedBox(height: 16),
                          _StatisticsView(
                            key: ValueKey(workspace.revision),
                            repository: _repository,
                            workspace: workspace,
                          ),
                        ],
                      ),
                      _Section.rules || _Section.exceptions => _RulesView(
                        key: ValueKey(_section),
                        workspace: workspace,
                        exception: _section == _Section.exceptions,
                        onChanged: _load,
                      ),
                      _Section.policies => ListView(
                        padding: const EdgeInsets.all(16),
                        children: [
                          const AppText(
                            'الفئات تصنيف ثابت. تضبط سياسة كل فئة لكل نوع محتوى دون تغيير صلاحيات الحسابات.',
                          ),
                          const SizedBox(height: 12),
                          for (final policy in workspace.policies)
                            Card(
                              child: ListTile(
                                title: Text(
                                  workspace.categoryLabel(policy.category),
                                ),
                                subtitle: Text(
                                  '${workspace.surfaceLabel(policy.surface)}\n${moderationActionLabels[policy.action] ?? policy.action}',
                                ),
                                trailing: workspace.canManage
                                    ? const Icon(Icons.edit_outlined)
                                    : null,
                                onTap: !workspace.canManage
                                    ? null
                                    : () async {
                                        final changed =
                                            await editModerationPolicy(
                                              context,
                                              ref,
                                              workspace,
                                              policy,
                                            );
                                        if (changed && _valid) {
                                          await _load();
                                        }
                                      },
                              ),
                            ),
                        ],
                      ),
                      _Section.review ||
                      _Section.history => ModerationEventsView(
                        key: ValueKey((_section, workspace.revision)),
                        workspace: workspace,
                        pendingOnly: _section == _Section.review,
                        onChanged: _load,
                      ),
                    },
                  ),
                ],
              ),
      ),
    );
  }
}

class _RulesView extends ConsumerStatefulWidget {
  const _RulesView({
    required this.workspace,
    required this.exception,
    required this.onChanged,
    super.key,
  });
  final ModerationWorkspace workspace;
  final bool exception;
  final Future<void> Function() onChanged;
  @override
  ConsumerState<_RulesView> createState() => _RulesViewState();
}

class _RulesViewState extends ConsumerState<_RulesView> {
  late final ContentModerationRepository _repository;
  final _query = TextEditingController();
  late String _kind = widget.exception ? 'exception' : 'literal';
  String? _category, _language;
  List<ModerationRule> _rows = [];
  ModerationPage<ModerationRule>? _page;
  Object? _error;
  bool _loading = true, _busy = false;
  int _generation = 0;
  bool get _valid => mounted && _repository.isCurrent;
  @override
  void initState() {
    super.initState();
    _repository = ref.read(contentModerationRepositoryProvider);
    Future.microtask(_load);
  }

  @override
  void didUpdateWidget(_RulesView oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.workspace.revision != widget.workspace.revision) {
      Future.microtask(_load);
    }
  }

  @override
  void dispose() {
    _query.dispose();
    super.dispose();
  }

  Future<void> _load({bool more = false}) async {
    if (!_valid || (more && (_loading || !(_page?.hasMore ?? false)))) return;
    final generation = ++_generation;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final page = await _repository.rules(
        kind: _kind,
        page: more ? _page!.currentPage + 1 : 1,
        query: _query.text,
        category: _category,
        language: _language,
      );
      if (_valid && generation == _generation) {
        setState(() {
          _rows = more
              ? {
                  ...{for (final row in _rows) row.id: row},
                  ...{for (final row in page.items) row.id: row},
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
            _rows = [];
            _page = null;
          }
        });
      }
    } finally {
      if (_valid && generation == _generation) setState(() => _loading = false);
    }
  }

  Future<void> _edit([ModerationRule? rule]) async {
    final changed = await editModerationRule(
      context,
      ref,
      widget.workspace,
      rule: rule,
      exception: widget.exception,
    );
    if (changed && _valid) await widget.onChanged();
  }

  Future<void> _delete(ModerationRule rule) async {
    if (!_valid || _busy) return;
    final yes = await showActorDialog<bool>(
      context: context,
      ref: ref,
      builder: (dialog) => AlertDialog(
        scrollable: true,
        title: const AppText('حذف القاعدة من القاموس؟'),
        content: Text(
          'تُؤرشف القاعدة ويبقى سجل القرارات محفوظًا.\n${rule.pattern}',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialog, false),
            child: const AppText('إلغاء'),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(dialog, true),
            child: const AppText('حذف القاعدة'),
          ),
        ],
      ),
    );
    if (yes != true || !_valid) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await _repository.deleteRule(rule.id, widget.workspace.revision);
      if (_valid) await widget.onChanged();
    } catch (error) {
      if (_valid) setState(() => _error = error);
    } finally {
      if (_valid) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => ListView(
    padding: const EdgeInsets.all(16),
    children: [
      if (widget.workspace.canManage)
        Align(
          alignment: AlignmentDirectional.centerStart,
          child: FilledButton.icon(
            key: const ValueKey('moderation-add-rule'),
            onPressed: _busy ? null : _edit,
            icon: const Icon(Icons.add),
            label: Text(widget.exception ? 'إضافة استثناء' : 'إضافة قاعدة'),
          ),
        ),
      const SizedBox(height: 12),
      TextField(
        key: const ValueKey('moderation-rule-query'),
        controller: _query,
        decoration: (InputDecoration(
          labelText: 'البحث في القاموس',
          suffixIcon: IconButton(
            tooltip: 'بحث في القاموس',
            onPressed: _loading ? null : _load,
            icon: const Icon(Icons.search),
          ),
        )).localized(context),
        onSubmitted: (_) => _load(),
      ),
      if (!widget.exception)
        Wrap(
          spacing: 8,
          children: [
            for (final kind in const ['literal', 'regex'])
              ChoiceChip(
                label: Text(moderationKindLabels[kind]!),
                selected: _kind == kind,
                onSelected: _loading
                    ? null
                    : (_) {
                        setState(() {
                          _kind = kind;
                          _rows = [];
                          _page = null;
                        });
                        _load();
                      },
              ),
          ],
        ),
      const SizedBox(height: 8),
      DropdownButtonFormField<String>(
        // Flutter 3.27 build compatibility; initialValue was added later.
        // ignore: deprecated_member_use
        value: _category ?? '',
        isExpanded: true,
        decoration: (const InputDecoration(labelText: 'تصنيف الكلمات')).localized(context),
        items: [
          const DropdownMenuItem(value: '', child: AppText('كل الفئات')),
          for (final category in widget.workspace.categories)
            DropdownMenuItem(
              value: category.key,
              child: Text(category.label, overflow: TextOverflow.ellipsis),
            ),
        ],
        onChanged: _loading
            ? null
            : (value) {
                setState(() {
                  _category = value == '' ? null : value;
                  _rows = [];
                  _page = null;
                });
                _load();
              },
      ),
      const SizedBox(height: 8),
      DropdownButtonFormField<String>(
        // Flutter 3.27 build compatibility; initialValue was added later.
        // ignore: deprecated_member_use
        value: _language ?? '',
        isExpanded: true,
        decoration: (const InputDecoration(labelText: 'اللغة')).localized(context),
        items: [
          const DropdownMenuItem(value: '', child: AppText('كل اللغات')),
          for (final language in moderationLanguageLabels.entries)
            DropdownMenuItem(value: language.key, child: Text(language.value)),
        ],
        onChanged: _loading
            ? null
            : (value) {
                setState(() {
                  _language = value == '' ? null : value;
                  _rows = [];
                  _page = null;
                });
                _load();
              },
      ),
      if (_loading || _error != null)
        AppRefreshStatus(
          loading: _loading,
          error: _error == null ? null : friendlyApiError(_error!),
          onRetry: () async {
            if (_error != null && moderationConflict(_error!)) {
              await widget.onChanged();
            } else {
              await _load();
            }
          },
        ),
      if (!_loading && _error == null && _rows.isEmpty)
        const AppEmptyState(
          title: 'لا توجد قواعد في هذه التصفية',
          message: 'غيّر معايير البحث أو أضف قاعدة حسب صلاحيتك.',
          icon: Icons.rule_outlined,
        ),
      for (final rule in _rows)
        Padding(
          padding: const EdgeInsets.only(top: 12),
          child: AppSurface(
            key: ValueKey('moderation-rule-${rule.id}'),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  rule.pattern,
                  textDirection: rule.kind == 'regex' || rule.language == 'en'
                      ? TextDirection.ltr
                      : TextDirection.rtl,
                  maxLines: 4,
                  overflow: TextOverflow.ellipsis,
                  style: Theme.of(context).textTheme.titleMedium,
                ),
                Text(
                  '${widget.workspace.categoryLabel(rule.category)} • ${moderationLanguageLabels[rule.language] ?? rule.language}',
                ),
                Text(
                  rule.surfaces.map(widget.workspace.surfaceLabel).join('، '),
                ),
                Text(rule.enabled ? 'مفعلة' : 'معطلة'),
                if (widget.workspace.canManage)
                  Wrap(
                    spacing: 8,
                    children: [
                      TextButton.icon(
                        onPressed: _busy ? null : () => _edit(rule),
                        icon: const Icon(Icons.edit_outlined),
                        label: const AppText('تعديل'),
                      ),
                      TextButton.icon(
                        onPressed: _busy ? null : () => _delete(rule),
                        icon: const Icon(Icons.delete_outline),
                        label: const AppText('حذف'),
                      ),
                    ],
                  ),
              ],
            ),
          ),
        ),
      if (_page?.hasMore == true)
        Padding(
          padding: const EdgeInsets.only(top: 12),
          child: OutlinedButton(
            onPressed: _loading ? null : () => _load(more: true),
            child: const AppText('تحميل المزيد'),
          ),
        ),
    ],
  );
}

class _StatisticsView extends StatefulWidget {
  const _StatisticsView({
    required this.repository,
    required this.workspace,
    super.key,
  });
  final ContentModerationRepository repository;
  final ModerationWorkspace workspace;
  @override
  State<_StatisticsView> createState() => _StatisticsViewState();
}

class _StatisticsViewState extends State<_StatisticsView> {
  late Future<ModerationStatistics> _future = widget.repository.statistics();
  @override
  Widget build(BuildContext context) => FutureBuilder<ModerationStatistics>(
    future: _future,
    builder: (context, snapshot) {
      if (snapshot.connectionState != ConnectionState.done) {
        return const AppRefreshStatus(loading: true);
      }
      if (snapshot.hasError) {
        return AppErrorState(
          message: friendlyApiError(snapshot.error!),
          onRetry: () =>
              setState(() => _future = widget.repository.statistics()),
        );
      }
      final stats = snapshot.data!;
      return AppSurface(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            AppText(
              'إحصائيات الرقابة',
              style: Theme.of(context).textTheme.titleMedium,
            ),
            Text('الفترة: ${stats.since} إلى ${stats.until}'),
            Text('إجمالي القرارات: ${stats.total}'),
            for (final item in stats.byAction.entries)
              Text(
                '${moderationActionLabels[item.key] ?? item.key}: ${item.value}',
              ),
            const Divider(),
            const AppText('حسب نوع المحتوى'),
            for (final item in stats.bySurface.entries)
              Text('${widget.workspace.surfaceLabel(item.key)}: ${item.value}'),
            const Divider(),
            const AppText('حسب التصنيف'),
            for (final item in stats.byCategory.entries)
              Text(
                '${widget.workspace.categoryLabel(item.key)}: ${item.value}',
              ),
            const Divider(),
            Text('الرسائل الخاصة: ${stats.privateTotal} (إحصاء إجمالي فقط)'),
            for (final item in stats.privateByAction.entries)
              Text(
                '${moderationActionLabels[item.key] ?? item.key}: ${item.value}',
              ),
            const AppText(
              'هذه الأرقام لا تمنح الوصول إلى نصوص المحادثات أو أصحابها.',
            ),
          ],
        ),
      );
    },
  );
}
