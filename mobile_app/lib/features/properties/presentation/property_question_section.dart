import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../../../core/network/api_error_message.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/network/ai_privacy.dart';
import '../../../core/widgets/ai_privacy_actions.dart';
import '../../../core/widgets/app_components.dart';
import '../../../core/widgets/ebroker_screen_sections.dart';
import '../../account/data/auth_controller.dart';
import '../../discovery/data/ai_repository.dart';

class PropertyQuestionSection extends ConsumerStatefulWidget {
  const PropertyQuestionSection({required this.propertyId, super.key});
  final int propertyId;
  @override
  ConsumerState<PropertyQuestionSection> createState() =>
      _PropertyQuestionState();
}

class _PropertyQuestionState extends ConsumerState<PropertyQuestionSection> {
  final _question = TextEditingController();
  CancelToken? _transfer;
  String? _answer, _error, _receipt;
  int? _answerEpoch;

  @override
  void dispose() {
    _transfer?.cancel();
    _question.dispose();
    super.dispose();
  }

  void _reset() {
    _transfer?.cancel();
    _transfer = null;
    _question.clear();
    _answer = _receipt = _error = null;
    _answerEpoch = null;
  }

  @override
  void didUpdateWidget(PropertyQuestionSection oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.propertyId != widget.propertyId) _reset();
  }

  Future<void> _ask() async {
    final text = _question.text.trim();
    if (_transfer != null || text.isEmpty) return;
    final transfer = CancelToken();
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final propertyId = widget.propertyId;
    bool current() =>
        mounted &&
        identical(_transfer, transfer) &&
        epoch == Stage6SecureSessionStore.instance.sessionEpoch;
    setState(() {
      _transfer = transfer;
      _answer = _receipt = _error = null;
    });
    try {
      final repository = ref.read(aiRepositoryProvider);
      final result = await AiRepository.withCancellation(
        transfer,
        () => repository.question(propertyId, text),
      );
      final answer = result['answer'];
      if (answer is! String || answer.trim().isEmpty) {
        throw StateError('Invalid answer.');
      }
      if (current()) {
        setState(() {
          _answer = answer;
          _answerEpoch = epoch;
          _receipt = validAiReceipt(result['ai_receipt']);
        });
      }
    } catch (error) {
      if (current()) setState(() => _error = friendlyApiError(error));
    } finally {
      if (mounted && identical(_transfer, transfer)) {
        setState(() => _transfer = null);
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final actor = authControllerProvider.select(
      (state) => state.asData?.value?.id,
    );
    ref.listen(actor, (_, _) => setState(_reset));
    final signedIn = ref.watch(actor) != null;
    final busy = _transfer != null;
    final currentAnswer =
        _answerEpoch == Stage6SecureSessionStore.instance.sessionEpoch;
    return EbrokerSectionPanel(
      title: 'اسأل عن هذا العقار',
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const AppText(
            'الإجابة من بيانات الإعلان. التفاصيل غير المذكورة تحتاج سؤال المعلن.',
          ),
          const SizedBox(height: 12),
          TextField(
            controller: _question,
            enabled: !busy,
            maxLength: 800,
            minLines: 1,
            maxLines: 3,
            decoration: (const InputDecoration(
              labelText: 'سؤالك',
              hintText: 'هل يوجد مصعد؟ ما المساحة؟',
            )).localized(context),
            onSubmitted: (_) => _ask(),
          ),
          AppButton(
            label: busy ? 'جار قراءة بيانات الإعلان…' : 'عرض الإجابة',
            onPressed: busy ? null : _ask,
          ),
          if (_error != null)
            Padding(
              padding: const EdgeInsets.only(top: 12),
              child: AppInlineMessage(
                message: _error!,
                tone: AppStatusTone.warning,
              ),
            ),
          if (_answer != null && currentAnswer)
            Padding(
              padding: const EdgeInsets.only(top: 12),
              child: Text(_answer!),
            ),
          if (signedIn && _receipt != null && currentAnswer)
            AiReportButton(_receipt!, epoch: _answerEpoch),
        ],
      ),
    );
  }
}
