import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/account_request_scope.dart';
import '../data/general_manager_repository.dart';

class GeneralManagerAssistantPanel extends ConsumerStatefulWidget {
  const GeneralManagerAssistantPanel({super.key});

  @override
  ConsumerState<GeneralManagerAssistantPanel> createState() =>
      _GeneralManagerAssistantPanelState();
}

class _GeneralManagerAssistantPanelState
    extends ConsumerState<GeneralManagerAssistantPanel> {
  final _question = TextEditingController();
  CancelToken? _transfer;
  String? _period;
  bool _compare = false, _loading = false;
  String? _status;
  Map<String, dynamic> _facts = {}, _summary = {};

  void _cancel({bool clear = false}) {
    _transfer?.cancel('Executive assistant closed');
    _transfer = null;
    if (!mounted) return;
    setState(() {
      _loading = false;
      _status = clear ? null : 'أُلغي الطلب.';
      if (clear) {
        _facts = {};
        _summary = {};
        _question.clear();
      }
    });
  }

  @override
  void dispose() {
    _transfer?.cancel('Executive assistant closed');
    _question.dispose();
    super.dispose();
  }

  Future<void> _ask() async {
    final question = _question.text.trim();
    if (question.isEmpty || _loading) return;
    final token = _transfer = CancelToken();
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    bool current() =>
        mounted &&
        identical(_transfer, token) &&
        !token.isCancelled &&
        epoch == Stage6SecureSessionStore.instance.sessionEpoch;

    setState(() {
      _loading = true;
      _status = 'جارٍ قراءة التقارير…';
      _facts = {};
      _summary = {};
    });
    try {
      final repository = ref.read(generalManagerRepositoryProvider);
      await for (final frame in repository.assistant(
        question: question,
        period: _period,
        compare: _compare,
        cancelToken: token,
      )) {
        if (!current()) return;
        final data = Map<String, dynamic>.from(frame['data'] as Map);
        switch (frame['event']) {
          case 'facts':
            setState(() => _facts = data);
            break;
          case 'complete':
            setState(() {
              _summary = data;
              _status = null;
              _loading = false;
            });
            break;
          case 'error':
            setState(() {
              _status = data['message']?.toString() ?? 'تعذّر إعداد الإجابة.';
              _loading = false;
            });
            break;
        }
      }
    } catch (error) {
      if (current()) setState(() => _status = friendlyApiError(error));
    } finally {
      if (current())
        setState(() {
          _loading = false;
          _transfer = null;
        });
    }
  }

  String _range(Object? period) {
    if (period is! Map) return '';
    return 'من ${period['from']} إلى ${period['to']} · ${period['timezone']}';
  }

  List<Map> _list(Object? value) =>
      value is List ? value.whereType<Map>().toList() : const [];

  @override
  Widget build(BuildContext context) {
    ref.listen(accountRequestScopeProvider, (old, next) {
      if (old != null && old != next) _cancel(clear: true);
    });
    final facts = _list(_facts['facts']);
    final comparison = _list(_facts['comparison']);
    final observations = (_summary['observations'] as List? ?? const [])
        .whereType<String>();
    final proposals = (_summary['proposals'] as List? ?? const [])
        .whereType<String>();
    return Padding(
      padding: const EdgeInsets.only(bottom: 16),
      child: AppSurface(
        child: ExpansionTile(
          title: const AppText('مساعد المدير العام'),
          childrenPadding: const EdgeInsets.all(12),
          children: [
            TextField(
              controller: _question,
              maxLength: 480,
              minLines: 1,
              maxLines: 3,
              decoration: (const InputDecoration(
                labelText: 'اسأل عن التقارير',
                hintText: 'كم الصفقات المؤكدة آخر أسبوع؟',
              )).localized(context),
            ),
            DropdownButtonFormField<String>(
              initialValue: _period ?? 'auto',
              decoration: (const InputDecoration(labelText: 'الفترة')).localized(context),
              items: const [
                DropdownMenuItem(value: 'auto', child: AppText('حسب السؤال')),
                DropdownMenuItem(value: 'day', child: AppText('اليوم')),
                DropdownMenuItem(value: '7d', child: AppText('آخر 7 أيام')),
                DropdownMenuItem(value: '30d', child: AppText('آخر 30 يومًا')),
              ],
              onChanged: _loading
                  ? null
                  : (value) => setState(
                      () => _period = value == 'auto' ? null : value,
                    ),
            ),
            CheckboxListTile(
              value: _compare,
              title: const AppText('قارن بالفترة السابقة'),
              onChanged: _loading
                  ? null
                  : (value) => setState(() => _compare = value == true),
            ),
            AppButton(
              label: _loading ? 'إلغاء الطلب' : 'اعرض الإجابة',
              onPressed: _loading ? _cancel : _ask,
            ),
            if (_status != null)
              Align(
                alignment: AlignmentDirectional.centerStart,
                child: Semantics(liveRegion: true, child: Text(_status!)),
              ),
            if (_facts.isNotEmpty) ...[
              Text('الحقائق · ${_range(_facts['period'])}'),
              for (final fact in facts)
                ListTile(
                  title: Text(
                    '${fact['label']} · ${fact['value']} ${fact['unit'] ?? ''}'
                        .trim(),
                  ),
                  subtitle: Text(
                    '${fact['source']}${fact['scope'] == 'snapshot' ? ' · الآن' : ''}',
                  ),
                ),
              if (comparison.isNotEmpty)
                Text('الفترة السابقة · ${_range(_facts['previous_period'])}'),
              for (final row in comparison)
                ListTile(
                  title: Text(
                    '${row['label']} · التغيّر ${row['difference']} ${row['unit'] ?? ''}'
                        .trim(),
                  ),
                  subtitle: Text(
                    'سابقًا ${row['previous']} · حاليًا ${row['current']}',
                  ),
                ),
            ],
            if (observations.isNotEmpty) const AppText('ملاحظات'),
            for (final value in observations) Text(value),
            if (proposals.isNotEmpty) const AppText('مقترحات'),
            for (final value in proposals) Text(value),
          ],
        ),
      ),
    );
  }
}
