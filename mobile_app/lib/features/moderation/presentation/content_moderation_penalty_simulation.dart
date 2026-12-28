import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../data/content_moderation_repository.dart';
import '../domain/content_moderation_models.dart';

class ModerationPenaltySimulation extends StatefulWidget {
  const ModerationPenaltySimulation({super.key, required this.repository});

  final ContentModerationRepository repository;

  @override
  State<ModerationPenaltySimulation> createState() => _SimulationState();
}

class _SimulationState extends State<ModerationPenaltySimulation> {
  static const _levels = {
    'minor': 'بسيطة',
    'moderate': 'متوسطة',
    'serious': 'خطيرة',
  };
  static const _states = {
    'confirmed': 'مثبتة',
    'unproven': 'غير مثبتة',
    'reversed': 'أُلغي القرار',
  };
  static const _outcomes = {
    'none': 'لا إجراء مقترح',
    'notice': 'تنبيه مقترح',
    'capability_review': 'مراجعة تقييد صلاحية محددة',
    'senior_review': 'إحالة مقترحة للمراجعة الإدارية',
  };
  final _form = GlobalKey<FormState>();
  final _caseStates = ['unproven', 'confirmed', 'confirmed'];
  final _ages = ['0', '0', '0'];
  late Future<Map<String, dynamic>> _proposal;
  Map<String, dynamic>? _result;
  Object? _error;
  bool _busy = false;

  static int? _age(String value) => int.tryParse(
    value.trim().replaceAllMapped(RegExp('[٠-٩۰-۹]'), (match) {
      final digit = match[0]!.codeUnitAt(0);
      return '${digit - (digit < 1776 ? 1632 : 1776)}';
    }),
    radix: 10,
  );

  @override
  void initState() {
    super.initState();
    _proposal = widget.repository.penaltySimulationProposal();
  }

  Future<void> _run() async {
    if (_busy || !(_form.currentState?.validate() ?? false)) return;
    setState(() {
      _busy = true;
      _result = null;
      _error = null;
    });
    try {
      final cases = _levels.keys.indexed
          .map(
            (entry) => <String, Object>{
              'reference': entry.$1 + 1,
              'severity': entry.$2,
              'state': _caseStates[entry.$1],
              'age_days': _age(_ages[entry.$1])!,
            },
          )
          .toList(growable: false);
      final result = await widget.repository.simulatePenalties(cases);
      if (mounted && widget.repository.isCurrent) {
        setState(() => _result = result);
      }
    } catch (error) {
      if (mounted && widget.repository.isCurrent) {
        setState(() => _error = error);
      }
    } finally {
      if (mounted && widget.repository.isCurrent) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => FutureBuilder<Map<String, dynamic>>(
    future: _proposal,
    builder: (context, snapshot) {
      if (snapshot.hasError) {
        return AppErrorState(
          message: friendlyApiError(snapshot.error!),
          onRetry: () => setState(
            () => _proposal = widget.repository.penaltySimulationProposal(),
          ),
        );
      }
      final data = snapshot.data;
      if (data == null) return const AppLoadingState();
      final proposal = moderationMap(data['proposal']);
      final thresholds = moderationMap(data['thresholds']);
      final result = _result;
      final duration = moderationInt(result?['duration_days']);
      return Form(
        key: _form,
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const AppText(
                'جرّب حالات افتراضية. القيم مقترحة والعقوبات الآلية معطّلة.',
              ),
              for (final entry in _levels.entries.indexed) ...[
                const SizedBox(height: 12),
                Text(
                  arabicDigits(
                    'مخالفة ${entry.$2.value} · ${proposal[entry.$2.key]?['points']} نقطة · ${proposal[entry.$2.key]?['valid_days']} يومًا',
                  ),
                ),
                DropdownButtonFormField<String>(
                  initialValue: _caseStates[entry.$1],
                  decoration: (const InputDecoration(labelText: 'حالة القرار')).localized(context),
                  items: [
                    for (final state in _states.entries)
                      DropdownMenuItem(
                        value: state.key,
                        child: Text(state.value),
                      ),
                  ],
                  onChanged: _busy
                      ? null
                      : (value) {
                          if (value != null) _caseStates[entry.$1] = value;
                        },
                ),
                TextFormField(
                  initialValue: _ages[entry.$1],
                  enabled: !_busy,
                  keyboardType: TextInputType.number,
                  decoration: (const InputDecoration(
                    labelText: 'عدد الأيام منذ القرار',
                  )).localized(context),
                  onChanged: (value) => _ages[entry.$1] = value,
                  validator: (value) {
                    final age = _age(value ?? '');
                    return age == null || age < 0 || age > 3650
                        ? 'أدخل رقمًا من 0 إلى 3650.'
                        : null;
                  },
                ),
              ],
              const SizedBox(height: 12),
              for (final threshold in thresholds.entries)
                Text(
                  arabicDigits(
                    '${_outcomes[threshold.key]} من ${threshold.value['points']} نقاط',
                  ),
                ),
              const SizedBox(height: 12),
              FilledButton(
                onPressed: _busy ? null : _run,
                child: const AppText('احسب السيناريو'),
              ),
              if (_error != null) Text(friendlyApiError(_error!)),
              if (result != null)
                Semantics(
                  liveRegion: true,
                  child: Text(
                    arabicDigits(
                      '${result['total_points']} نقطة · ${_outcomes[result['result']]}'
                      '${duration > 0 ? ' · المدة المقترحة $duration يوم' : ''}',
                    ),
                  ),
                ),
            ],
          ),
        ),
      );
    },
  );
}
