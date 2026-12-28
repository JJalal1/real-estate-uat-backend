import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../data/content_moderation_repository.dart';
import '../domain/content_moderation_models.dart';

const _severities = {
  'minor': 'بسيطة',
  'moderate': 'متوسطة',
  'serious': 'خطيرة',
};
const _actions = {
  'warning': 'التنبيه',
  'hide_content': 'إخفاء المحتوى مؤقتًا',
  'restrict_comments': 'تقييد التعليقات',
  'restrict_messages': 'تقييد المراسلة',
  'restrict_publication': 'تقييد النشر',
  'suspend_account': 'إيقاف الحساب مؤقتًا',
};
const _states = {
  'confirmed': 'مثبتة',
  'reversed': 'أُلغي القرار',
  'expired': 'منتهية',
  'active': 'ساري',
  'ended': 'رُفع الإجراء',
  'delivered': 'سُجّل التنبيه',
  'open': 'مفتوح',
  'under_review': 'قيد المراجعة',
  'resolved': 'محسوم',
  'closed': 'مغلق',
  'rejected': 'مرفوض',
  'waiting_support': 'في انتظار الدعم',
};
const _contentTypes = {
  'listing': 'إعلان',
  'listing_image': 'صورة إعلان',
  'listing_video': 'فيديو إعلان',
  'comment': 'تعليق',
  'rating': 'تقييم',
  'advertiser': 'حساب معلن',
  'private_message': 'رسالة خاصة',
  'conversation_thread': 'محادثة',
  'public_name': 'اسم ظاهر',
  'public_text': 'محتوى عام',
};
const _appealOutcomes = {'uphold': 'تأييد القرار', 'lift': 'رفع الإجراء'};

enum _Panel {
  policy('القواعد والإصدارات'),
  violations('المخالفات'),
  sanctions('العقوبات'),
  appeals('اعتراضات الإنفاذ');

  const _Panel(this.label);
  final String label;
}

class ModerationEnforcement extends StatefulWidget {
  const ModerationEnforcement({super.key, required this.repository});

  final ContentModerationRepository repository;

  @override
  State<ModerationEnforcement> createState() => _EnforcementState();
}

class _EnforcementState extends State<ModerationEnforcement> {
  _Panel _panel = _Panel.policy;
  int _page = 1;
  int? _userId;
  bool _busy = false;
  String? _message;
  late Future<Map<String, dynamic>> _data;

  @override
  void initState() {
    super.initState();
    _data = _load();
  }

  Future<Map<String, dynamic>> _load() => widget.repository.enforcement(
    records: _panel == _Panel.policy ? null : _panel.name,
    page: _page,
    userId: _userId,
  );

  Future<void> _write(Future<void> Function() save) async {
    if (_busy || !widget.repository.isCurrent) return;
    setState(() {
      _busy = true;
      _message = null;
    });
    try {
      await save();
      if (mounted && widget.repository.isCurrent) {
        setState(() {
          _message = 'حُفظ إصدار الإنفاذ.';
          _page = 1;
          _data = _load();
        });
      }
    } catch (error) {
      if (mounted && widget.repository.isCurrent) {
        setState(
          () => _message =
              error is DioException && error.response?.statusCode == 409
              ? 'تغير الإصدار. حدّث الصفحة وراجع قواعد الإنفاذ الحالية قبل الحفظ.'
              : friendlyApiError(error),
        );
      }
    } finally {
      if (mounted && widget.repository.isCurrent) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => Column(
    children: [
      Padding(
        padding: const EdgeInsets.symmetric(horizontal: 16),
        child: Row(
          children: [
            Expanded(
              child: DropdownButton<_Panel>(
                key: const ValueKey('moderation-enforcement-panel'),
                isExpanded: true,
                value: _panel,
                items: [
                  for (final panel in _Panel.values)
                    DropdownMenuItem(value: panel, child: Text(panel.label)),
                ],
                onChanged: _busy
                    ? null
                    : (panel) => setState(() {
                        _panel = panel!;
                        _page = 1;
                        _message = null;
                        _data = _load();
                      }),
              ),
            ),
            IconButton(
              tooltip: 'تحديث بيانات الإنفاذ',
              onPressed: _busy ? null : () => setState(() => _data = _load()),
              icon: const Icon(Icons.refresh),
            ),
          ],
        ),
      ),
      if (_message != null)
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 16),
          child: Semantics(liveRegion: true, child: Text(_message!)),
        ),
      Expanded(
        child: FutureBuilder<Map<String, dynamic>>(
          future: _data,
          builder: (context, snapshot) {
            if (snapshot.connectionState != ConnectionState.done) {
              return const AppLoadingState();
            }
            if (snapshot.hasError) {
              return AppErrorState(
                message: friendlyApiError(snapshot.error!),
                onRetry: () => setState(() => _data = _load()),
              );
            }
            final data = snapshot.data!;
            final policy = moderationMap(data['policy']);
            final records = _panel == _Panel.policy
                ? moderationMap(data['history'])
                : data;
            final rows = moderationRows(records['items']);
            final behavior = moderationMap(
              moderationMap(data['behavior'])['confirmed_by_type'],
            );
            return ListView(
              padding: const EdgeInsets.all(16),
              children: [
                if (_panel == _Panel.policy) ...[
                  _PolicyForm(
                    key: ValueKey('enforcement-${policy['revision']}'),
                    data: data,
                    busy: _busy,
                    onSave: (values) =>
                        _write(() => widget.repository.saveEnforcement(values)),
                    onEmergency: (stopped, reason) => _write(
                      () => widget.repository.setEnforcementEmergency(
                        moderationInt(policy['revision']),
                        stopped,
                        reason,
                      ),
                    ),
                  ),
                  const SizedBox(height: 16),
                  AppText(
                    'سجل إصدارات الإنفاذ',
                    style: Theme.of(context).textTheme.titleMedium,
                  ),
                ],
                if (_panel != _Panel.policy && _userId != null)
                  Align(
                    alignment: AlignmentDirectional.centerStart,
                    child: TextButton.icon(
                      onPressed: () => _filterAccount(null),
                      icon: const Icon(Icons.close),
                      label: Text('الحساب $_userId'),
                    ),
                  ),
                if (_panel == _Panel.violations && behavior.isNotEmpty)
                  ListTile(
                    title: const AppText('المخالفات السارية المثبتة للحساب'),
                    subtitle: Text(
                      behavior.entries
                          .map(
                            (entry) =>
                                '${_contentTypes[entry.key] ?? 'محتوى'} · ${entry.value}',
                          )
                          .join('، '),
                    ),
                  ),
                if (rows.isEmpty)
                  const Padding(
                    padding: EdgeInsets.all(12),
                    child: AppText('لا توجد سجلات.'),
                  ),
                for (final row in rows) _record(row),
                if (moderationInt(records['last_page']) > 1)
                  Wrap(
                    spacing: 8,
                    children: [
                      TextButton(
                        onPressed: _page > 1 && !_busy ? () => _move(-1) : null,
                        child: const AppText('السابق'),
                      ),
                      TextButton(
                        onPressed:
                            _page < moderationInt(records['last_page']) &&
                                !_busy
                            ? () => _move(1)
                            : null,
                        child: const AppText('التالي'),
                      ),
                    ],
                  ),
              ],
            );
          },
        ),
      ),
    ],
  );

  void _move(int delta) => setState(() {
    _page += delta;
    _data = _load();
  });

  void _filterAccount(int? id) => setState(() {
    _userId = id;
    _page = 1;
    _data = _load();
  });

  Widget _record(Map<String, dynamic> row) {
    if (_panel == _Panel.policy) {
      final rules = moderationMap(row['rules']);
      return ExpansionTile(
        title: Text(
          'الإصدار ${row['revision']} · ${row['enabled'] == true ? 'مفعّل' : 'معطّل'}',
        ),
        subtitle: Text(row['reason']?.toString() ?? 'التهيئة الأولى'),
        children: [
          ListTile(
            title: Text(
              row['emergency_stopped'] == true
                  ? 'الإيقاف الطارئ مفعّل'
                  : 'الإيقاف الطارئ غير مفعّل',
            ),
            subtitle: Text(
              '${row['created_at'] ?? '—'} · الحساب ${row['actor_user_id'] ?? '—'}',
            ),
          ),
          for (final entry in moderationMap(rules['severities']).entries)
            ListTile(
              title: Text(_severities[entry.key] ?? entry.key),
              subtitle: Text(
                '${moderationMap(entry.value)['points']} نقطة · ${moderationMap(entry.value)['valid_days']} يومًا',
              ),
            ),
          for (final entry in moderationMap(rules['actions']).entries)
            if (_actions.containsKey(entry.key))
              ListTile(
                title: Text(_actions[entry.key]!),
                subtitle: Text(
                  '${moderationMap(entry.value)['enabled'] == true ? 'مفعّل' : 'معطّل'} · العتبة ${moderationMap(entry.value)['threshold']} · ${moderationMap(entry.value)['duration_hours']} ساعة',
                ),
              ),
        ],
      );
    }
    final status = _states[row['state'] ?? row['status']] ?? 'قيد المتابعة';
    final account = 'الحساب ${row['user_id']}';
    return switch (_panel) {
      _Panel.violations => ListTile(
        trailing: _userId == null && moderationInt(row['user_id']) > 0
            ? IconButton(
                tooltip: 'اعرض مخالفات هذا الحساب',
                icon: const Icon(Icons.filter_list),
                onPressed: () => _filterAccount(moderationInt(row['user_id'])),
              )
            : null,
        title: Text(
          'المخالفة ${row['id']} · ${_severities[row['severity']] ?? '—'}',
        ),
        subtitle: Text(
          '$account · ${row['points']} نقطة · $status\nإصدار القواعد ${row['rules_version'] ?? '—'} · ${_contentTypes[row['content_type']] ?? 'محتوى'}\nالانتهاء ${row['expires_at'] ?? '—'}'
          '${row['enforcement_review_pending'] == true ? '\nبانتظار مراجعة الإنفاذ' : ''}',
        ),
      ),
      _Panel.sanctions => ListTile(
        title: Text(_actions[row['action']] ?? 'إجراء'),
        subtitle: Text(
          '$account · المخالفة ${row['violation_id']} · $status\nالانتهاء ${row['expires_at'] ?? '—'}',
        ),
      ),
      _Panel.appeals => ListTile(
        title: Text('الاعتراض ${row['reference']}'),
        subtitle: Text(
          '$account · ${_actions[row['action']] ?? 'إجراء'} · $status${_appealOutcomes.containsKey(row['outcome']) ? '\n${_appealOutcomes[row['outcome']]}' : ''}',
        ),
      ),
      _Panel.policy => const SizedBox.shrink(),
    };
  }
}

class _PolicyForm extends StatefulWidget {
  const _PolicyForm({
    super.key,
    required this.data,
    required this.busy,
    required this.onSave,
    required this.onEmergency,
  });

  final Map<String, dynamic> data;
  final bool busy;
  final ValueChanged<Map<String, Object>> onSave;
  final void Function(bool stopped, String reason) onEmergency;

  @override
  State<_PolicyForm> createState() => _PolicyFormState();
}

class _PolicyFormState extends State<_PolicyForm> {
  final _form = GlobalKey<FormState>();
  late final Map<String, dynamic> _policy;
  late final Map<String, Map<String, dynamic>> _points, _actionsByType;
  late bool _enabled;
  String _reason = '';

  @override
  void initState() {
    super.initState();
    _policy = moderationMap(widget.data['policy']);
    _enabled = _policy['enabled'] == true;
    final rules = moderationMap(
      _policy['rules'] ?? widget.data['reference_rules'],
    );
    _points = _copyRules(rules, 'severities', _severities.keys);
    _actionsByType = _copyRules(rules, 'actions', _actions.keys);
  }

  static Map<String, Map<String, dynamic>> _copyRules(
    Map<String, dynamic> rules,
    String name,
    Iterable<String> keys,
  ) {
    final group = moderationMap(rules[name]);
    return {
      for (final key in keys)
        key: Map<String, dynamic>.from(moderationMap(group[key])),
    };
  }

  static int? _integer(String? value) => int.tryParse(
    (value ?? '').trim().replaceAllMapped(RegExp('[٠-٩۰-۹]'), (match) {
      final digit = match[0]!.codeUnitAt(0);
      return '${digit - (digit < 1776 ? 1632 : 1776)}';
    }),
    radix: 10,
  );

  Widget _number(
    String name,
    Map<String, dynamic> values,
    String key,
    int min,
    int max,
  ) => TextFormField(
    decoration: (InputDecoration(labelText: name)).localized(context),
    enabled: !widget.busy,
    initialValue: values[key]?.toString(),
    keyboardType: TextInputType.number,
    validator: (text) {
      final n = _integer(text);
      return n == null || n < min || n > max
          ? 'أدخل عددًا من $min إلى $max.'
          : null;
    },
    onSaved: (text) => values[key] = _integer(text),
  );

  void _save() {
    if (!_form.currentState!.validate()) return;
    _form.currentState!.save();
    widget.onSave({
      'expected_revision': moderationInt(_policy['revision']),
      'enabled': _enabled,
      'reason': _reason,
      'rules': {'severities': _points, 'actions': _actionsByType},
    });
  }

  Future<void> _emergency(bool stopped) async {
    var reason = '';
    final key = GlobalKey<FormState>();
    final value = await showDialog<String>(
      context: context,
      builder: (dialog) => AlertDialog(
        title: Text(stopped ? 'أوقف الإنفاذ الجديد' : 'ارفع الإيقاف الطارئ'),
        content: Form(
          key: key,
          child: TextFormField(
            decoration: (const InputDecoration(labelText: 'السبب')).localized(context),
            maxLength: 400,
            validator: (value) =>
                (value ?? '').trim().length < 3 ? 'أدخل سببًا واضحًا.' : null,
            onChanged: (value) => reason = value.trim(),
          ),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialog),
            child: const AppText('إلغاء'),
          ),
          TextButton(
            onPressed: () {
              if (key.currentState!.validate()) Navigator.pop(dialog, reason);
            },
            child: const AppText('تأكيد'),
          ),
        ],
      ),
    );
    if (mounted && value != null) widget.onEmergency(stopped, value);
  }

  @override
  Widget build(BuildContext context) {
    final stopped = _policy['emergency_stopped'] == true;
    return Form(
      key: _form,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            'إصدار القواعد ${_policy['revision']}',
            style: Theme.of(context).textTheme.titleMedium,
          ),
          Text(
            stopped
                ? 'الإيقاف الطارئ مفعّل.'
                : widget.data['armed'] == true
                ? 'الإنفاذ متاح ضمن نطاق التشغيل المسموح.'
                : 'الإنفاذ غير نشط.',
          ),
          if (widget.data['mode'] == 'isolated')
            const AppText(
              'نطاق الاختبار يقتصر على الحسابات الاصطناعية المصرّح بها.',
            ),
          if (_policy['rules'] == null)
            const AppText(
              'الأرقام المعروضة مرجع اختباري. احفظ القيم المعتمدة قبل استخدام الإنفاذ.',
            ),
          TextButton(
            key: const ValueKey('moderation-enforcement-emergency'),
            onPressed: widget.busy ? null : () => _emergency(!stopped),
            child: Text(
              stopped ? 'ارفع الإيقاف الطارئ' : 'أوقف الإنفاذ الجديد',
            ),
          ),
          SwitchListTile(
            contentPadding: EdgeInsets.zero,
            title: const AppText('تفعيل السياسة عند إتاحة الإنفاذ'),
            value: _enabled,
            onChanged: widget.busy
                ? null
                : (value) => setState(() => _enabled = value),
          ),
          for (final severity in _severities.entries) ...[
            Text('المخالفة ${severity.value}'),
            _number('النقاط', _points[severity.key]!, 'points', 1, 100),
            _number(
              'صلاحية النقاط بالأيام',
              _points[severity.key]!,
              'valid_days',
              1,
              3650,
            ),
          ],
          for (final action in _actions.entries) ...[
            SwitchListTile(
              contentPadding: EdgeInsets.zero,
              title: Text(action.value),
              value: _actionsByType[action.key]!['enabled'] == true,
              onChanged: widget.busy
                  ? null
                  : (value) => setState(
                      () => _actionsByType[action.key]!['enabled'] = value,
                    ),
            ),
            _number(
              'عتبة النقاط',
              _actionsByType[action.key]!,
              'threshold',
              1,
              10000,
            ),
            if (action.key != 'warning')
              _number(
                'مدة الإجراء بالساعات',
                _actionsByType[action.key]!,
                'duration_hours',
                1,
                8760,
              ),
          ],
          TextFormField(
            enabled: !widget.busy,
            maxLength: 400,
            decoration: (const InputDecoration(labelText: 'سبب تعديل القواعد')).localized(context),
            validator: (value) =>
                (value ?? '').trim().length < 3 ? 'أدخل سببًا واضحًا.' : null,
            onSaved: (value) => _reason = value!.trim(),
          ),
          AppButton(
            label: 'احفظ إصدار القواعد',
            onPressed: widget.busy ? null : _save,
          ),
        ],
      ),
    );
  }
}
