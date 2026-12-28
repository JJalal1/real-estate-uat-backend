import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../data/content_moderation_repository.dart';
import '../domain/content_moderation_models.dart';

Map<String, String> moderationFieldErrors(Object error) {
  if (error is! DioException) return const {};
  final errors = moderationMap(moderationMap(error.response?.data)['errors']);
  return {
    for (final entry in errors.entries)
      if (entry.value is List && (entry.value as List).isNotEmpty)
        entry.key: (entry.value as List).first.toString()
  };
}

bool moderationConflict(Object error) =>
    error is DioException && error.response?.statusCode == 409;

Future<bool> editModerationRule(
        BuildContext context, WidgetRef ref, ModerationWorkspace workspace,
        {ModerationRule? rule, bool exception = false}) async =>
    await showActorDialog<bool>(
        context: context,
        ref: ref,
        barrierDismissible: false,
        builder: (_) => _RuleEditor(
            workspace: workspace,
            rule: rule,
            exception: exception,
            repository: ref.read(contentModerationRepositoryProvider))) ??
    false;

class _RuleEditor extends StatefulWidget {
  const _RuleEditor(
      {required this.workspace,
      required this.repository,
      required this.exception,
      this.rule});
  final ModerationWorkspace workspace;
  final ContentModerationRepository repository;
  final ModerationRule? rule;
  final bool exception;
  @override
  State<_RuleEditor> createState() => _RuleEditorState();
}

class _RuleEditorState extends State<_RuleEditor> {
  late final TextEditingController _pattern;
  late String _kind, _category, _language;
  late Set<String> _surfaces;
  late bool _enabled, _evasion;
  late int _revision;
  bool _busy = false, _conflict = false;
  int? _latestRevision;
  ModerationRule? _latest;
  String? _error;
  Map<String, String> _fieldErrors = {};
  bool get _valid => mounted && widget.repository.isCurrent;
  @override
  void initState() {
    super.initState();
    final rule = widget.rule;
    _pattern = TextEditingController(text: rule?.pattern ?? '');
    _kind = rule?.kind ?? (widget.exception ? 'exception' : 'literal');
    _category = rule?.category ?? widget.workspace.categories.first.key;
    _language = rule?.language ?? 'ar';
    _surfaces = rule != null && rule.surfaces.isNotEmpty
        ? rule.surfaces.toSet()
        : widget.workspace.surfaces.map((x) => x.key).toSet();
    _enabled = rule?.enabled ?? true;
    _evasion = rule?.evasion ?? false;
    _revision = widget.workspace.revision;
  }

  @override
  void dispose() {
    _pattern.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    if (!_valid || _busy || _conflict) return;
    setState(() {
      _error = null;
      _fieldErrors = {};
    });
    if (_pattern.text.trim().isEmpty || _surfaces.isEmpty) {
      setState(() => _fieldErrors = {
            if (_pattern.text.trim().isEmpty) 'pattern': 'أدخل كلمة أو نمطًا.',
            if (_surfaces.isEmpty)
              'surfaces': 'حدد نوع محتوى واحدًا على الأقل.',
          });
      return;
    }
    setState(() => _busy = true);
    try {
      await widget.repository.saveRule(
          id: widget.rule?.id,
          expectedRevision: _revision,
          kind: _kind,
          category: _category,
          pattern: _pattern.text.trim(),
          language: _language,
          surfaces: _surfaces.toList(),
          enabled: _enabled,
          evasion: _kind != 'regex' && _evasion);
      if (mounted && widget.repository.isCurrent) Navigator.pop(context, true);
    } catch (error) {
      if (_valid) {
        setState(() {
          _error = friendlyApiError(error);
          _fieldErrors = moderationFieldErrors(error);
          _conflict = moderationConflict(error);
        });
      }
    } finally {
      if (_valid) setState(() => _busy = false);
    }
  }

  Future<void> _readLatest() async {
    if (!_valid || _busy) return;
    setState(() => _busy = true);
    try {
      if (widget.rule case final rule?) {
        final snapshot = await widget.repository.rule(rule.id);
        if (_valid) {
          setState(() {
            _latest = snapshot.rule;
            _latestRevision = snapshot.revision;
          });
        }
      } else {
        final workspace = await widget.repository.workspace();
        if (_valid) setState(() => _latestRevision = workspace.revision);
      }
    } catch (error) {
      if (_valid) setState(() => _error = friendlyApiError(error));
    } finally {
      if (_valid) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => Directionality(
      textDirection: TextDirection.rtl,
      child: PopScope(
          canPop: !_busy,
          child: AlertDialog(
            scrollable: true,
            insetPadding:
                const EdgeInsets.symmetric(horizontal: 12, vertical: 24),
            title: Text(widget.rule == null
                ? (widget.exception ? 'إضافة استثناء' : 'إضافة قاعدة')
                : 'تعديل القاعدة'),
            content: SizedBox(
                width: 520,
                child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      if (_error != null)
                        Padding(
                            padding: const EdgeInsets.only(bottom: 12),
                            child: Semantics(
                                liveRegion: true,
                                child: Text(_error!,
                                    style: TextStyle(
                                        color: Theme.of(context)
                                            .colorScheme
                                            .error)))),
                      if (_conflict) ...[
                        const AppText(
                            'بقيت مدخلاتك كما هي. اقرأ النسخة الحالية قبل اعتماد إعادة المحاولة.'),
                        TextButton(
                            onPressed: _busy ? null : _readLatest,
                            child: const AppText('قراءة آخر نسخة')),
                        if (_latestRevision != null) ...[
                          Text('النسخة الحالية: $_latestRevision'),
                          if (_latest != null) ...[
                            Text('الكلمة أو النمط الحالي: ${_latest!.pattern}'),
                            Text(
                                'التصنيف الحالي: ${widget.workspace.categoryLabel(_latest!.category)}'),
                            Text(
                                'النوع: ${moderationKindLabels[_latest!.kind] ?? _latest!.kind}'),
                            Text(
                                'اللغة الحالية: ${moderationLanguageLabels[_latest!.language] ?? _latest!.language}'),
                            Text(
                                'أنواع المحتوى الحالية: ${_latest!.surfaces.isEmpty ? 'جميع أنواع المحتوى' : _latest!.surfaces.map(widget.workspace.surfaceLabel).join('، ')}'),
                            Text(_latest!.evasion
                                ? 'اكتشاف التحايل مفعّل'
                                : 'اكتشاف التحايل معطّل'),
                            Text(_latest!.archivedAt == null
                                ? (_latest!.enabled
                                    ? 'القاعدة الحالية مفعلة'
                                    : 'القاعدة الحالية معطلة')
                                : 'القاعدة مؤرشفة'),
                          ],
                          TextButton(
                              onPressed: _busy || _latest?.archivedAt != null
                                  ? null
                                  : () => setState(() {
                                        _revision = _latestRevision!;
                                        _conflict = false;
                                        _error = null;
                                      }),
                              child: const AppText(
                                  'اعتماد النسخة الأحدث لهذا التعديل')),
                        ],
                        const Divider(),
                      ],
                      if (!widget.exception && widget.rule?.kind != 'exception')
                        _choice(
                            'نوع القاعدة',
                            _kind,
                            {
                              'literal': moderationKindLabels['literal']!,
                              'regex': moderationKindLabels['regex']!
                            },
                            (value) => _kind = value,
                            error: _fieldErrors['kind'])
                      else
                        const AppText(
                            'هذا استثناء مسموح؛ لا يغيّر سياسات الفئات الأخرى.'),
                      const SizedBox(height: 12),
                      TextField(
                          key: const ValueKey('moderation-rule-pattern'),
                          controller: _pattern,
                          enabled: !_busy,
                          minLines: 1,
                          maxLines: 4,
                          maxLength: 256,
                          textDirection: _kind == 'regex' || _language == 'en'
                              ? TextDirection.ltr
                              : TextDirection.rtl,
                          decoration: (InputDecoration(
                              labelText: _kind == 'regex'
                                  ? 'النمط'
                                  : 'الكلمة أو العبارة',
                              errorText: _fieldErrors['pattern'],
                              errorMaxLines: 5)).localized(context),
                          onChanged: (_) {
                            if (_fieldErrors.containsKey('pattern')) {
                              setState(() => _fieldErrors.remove('pattern'));
                            }
                          }),
                      const SizedBox(height: 8),
                      _choice(
                          'نوع المخالفة',
                          _category,
                          {
                            for (final item in widget.workspace.categories)
                              item.key: item.label
                          },
                          (value) => _category = value,
                          error: _fieldErrors['category']),
                      const SizedBox(height: 12),
                      _choice('اللغة', _language, moderationLanguageLabels,
                          (value) => _language = value,
                          error: _fieldErrors['language']),
                      const SizedBox(height: 12),
                      const AppText('أنواع المحتوى'),
                      for (final surface in widget.workspace.surfaces)
                        CheckboxListTile(
                            contentPadding: EdgeInsets.zero,
                            title: Text(surface.label),
                            value: _surfaces.contains(surface.key),
                            onChanged: _busy
                                ? null
                                : (value) => setState(() {
                                      if (value == true) {
                                        _surfaces.add(surface.key);
                                      } else {
                                        _surfaces.remove(surface.key);
                                      }
                                    })),
                      if (_fieldErrors['surfaces'] != null)
                        Text(_fieldErrors['surfaces']!,
                            style: TextStyle(
                                color: Theme.of(context).colorScheme.error)),
                      SwitchListTile(
                          contentPadding: EdgeInsets.zero,
                          title: const AppText('القاعدة مفعلة'),
                          value: _enabled,
                          onChanged: _busy
                              ? null
                              : (value) => setState(() => _enabled = value)),
                      if (_kind != 'regex')
                        SwitchListTile(
                            contentPadding: EdgeInsets.zero,
                            title: const AppText('اكتشاف الفصل والرموز للتحايل'),
                            value: _evasion,
                            onChanged: _busy
                                ? null
                                : (value) => setState(() => _evasion = value)),
                      if (_kind == 'regex')
                        const AppText(
                            'اكتب جسم النمط دون فواصل أو معدلات. يتحقق الخادم من سلامته وحدود تنفيذه قبل قبوله.'),
                      const AppText(
                          'الحد الأقصى للقاعدة 256 بايت؛ يتحقق الخادم من طول النص العربي قبل الحفظ.'),
                    ])),
            actions: [
              TextButton(
                  onPressed: _busy ? null : () => Navigator.pop(context, false),
                  child: const AppText('إلغاء')),
              FilledButton(
                  key: const ValueKey('moderation-rule-save'),
                  onPressed: _busy || _conflict ? null : _save,
                  child: Text(_busy ? 'جارٍ الحفظ…' : 'حفظ'))
            ],
          )));

  Widget _choice(String label, String value, Map<String, String> choices,
          ValueChanged<String> change, {String? error}) =>
      DropdownButtonFormField<String>(
          // Flutter 3.27 build compatibility; initialValue was added later.
          // ignore: deprecated_member_use
          value: value,
          isExpanded: true,
          decoration: (InputDecoration(
              labelText: label, errorText: error, errorMaxLines: 4)).localized(context),
          items: [
            for (final item in choices.entries)
              DropdownMenuItem(
                  value: item.key,
                  child: Text(item.value, overflow: TextOverflow.ellipsis))
          ],
          onChanged: _busy
              ? null
              : (next) {
                  if (next != null) setState(() => change(next));
                });
}

Future<bool> editModerationPolicy(BuildContext context, WidgetRef ref,
        ModerationWorkspace workspace, ModerationPolicy policy) async =>
    await showActorDialog<bool>(
        context: context,
        ref: ref,
        barrierDismissible: false,
        builder: (_) => _PolicyEditor(
            workspace: workspace,
            policy: policy,
            repository: ref.read(contentModerationRepositoryProvider))) ??
    false;

class _PolicyEditor extends StatefulWidget {
  const _PolicyEditor(
      {required this.workspace,
      required this.policy,
      required this.repository});
  final ModerationWorkspace workspace;
  final ModerationPolicy policy;
  final ContentModerationRepository repository;
  @override
  State<_PolicyEditor> createState() => _PolicyEditorState();
}

class _PolicyEditorState extends State<_PolicyEditor> {
  late String _action = widget.policy.action;
  late int _revision = widget.workspace.revision;
  ModerationWorkspace? _latest;
  bool _busy = false, _conflict = false;
  String? _error;
  Future<void> _readLatest() async {
    if (_busy || !widget.repository.isCurrent) return;
    setState(() => _busy = true);
    try {
      final latest = await widget.repository.workspace();
      if (mounted && widget.repository.isCurrent) {
        setState(() => _latest = latest);
      }
    } catch (error) {
      if (mounted && widget.repository.isCurrent) {
        setState(() => _error = friendlyApiError(error));
      }
    } finally {
      if (mounted && widget.repository.isCurrent) {
        setState(() => _busy = false);
      }
    }
  }

  Future<void> _save() async {
    if (_busy || !widget.repository.isCurrent || _conflict) return;
    setState(() => _busy = true);
    try {
      await widget.repository.setPolicies([
        ModerationPolicy(
            category: widget.policy.category,
            surface: widget.policy.surface,
            action: _action)
      ], _revision);
      if (mounted && widget.repository.isCurrent) Navigator.pop(context, true);
    } catch (error) {
      if (mounted && widget.repository.isCurrent) {
        setState(() {
          _error = friendlyApiError(error);
          _conflict = moderationConflict(error);
        });
      }
    } finally {
      if (mounted && widget.repository.isCurrent) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => Directionality(
      textDirection: TextDirection.rtl,
      child: AlertDialog(
          scrollable: true,
          title: const AppText('سياسة التعامل'),
          content: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                    '${widget.workspace.categoryLabel(widget.policy.category)} — ${widget.workspace.surfaceLabel(widget.policy.surface)}'),
                if (_error != null)
                  Text(_error!,
                      style: TextStyle(
                          color: Theme.of(context).colorScheme.error)),
                if (_conflict) ...[
                  const AppText(
                      'بقي اختيارك محفوظًا. اقرأ السياسة الحالية قبل اعتماد إعادة المحاولة.'),
                  TextButton(
                      onPressed: _busy ? null : _readLatest,
                      child: const AppText('قراءة السياسة الحالية')),
                  if (_latest != null) ...[
                    Text(
                        'السياسة الحالية: ${moderationActionLabels[_latest!.policies.where((p) => p.category == widget.policy.category && p.surface == widget.policy.surface).firstOrNull?.action] ?? 'غير متاحة'}'),
                    TextButton(
                        onPressed: _busy || !_latest!.canManage
                            ? null
                            : () => setState(() {
                                  _revision = _latest!.revision;
                                  _conflict = false;
                                  _error = null;
                                }),
                        child: const AppText('اعتماد النسخة الأحدث لهذا التعديل')),
                  ],
                ],
                const SizedBox(height: 12),
                DropdownButtonFormField<String>(
                    // Flutter 3.27 build compatibility; initialValue was added later.
                    // ignore: deprecated_member_use
                    value: _action,
                    isExpanded: true,
                    items: [
                      for (final item in moderationActionLabels.entries)
                        DropdownMenuItem(
                            value: item.key,
                            child: Text(item.value,
                                overflow: TextOverflow.ellipsis))
                    ],
                    onChanged: _busy
                        ? null
                        : (value) {
                            if (value != null) setState(() => _action = value);
                          }),
                const SizedBox(height: 12),
                const AppText(
                    'المراجعة لا تنشر المحتوى تلقائيًا. المطابقة لا تحذف السجل ولا تعاقب الحساب.'),
              ]),
          actions: [
            TextButton(
                onPressed: _busy ? null : () => Navigator.pop(context, false),
                child: const AppText('إغلاق')),
            FilledButton(
                onPressed: _busy || _conflict ? null : _save,
                child: const AppText('حفظ السياسة'))
          ]));
}
