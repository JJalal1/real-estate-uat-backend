import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../features/account/data/account_request_scope.dart';
import '../../features/account/presentation/actor_scoped_page.dart';
import '../../features/community/presentation/community_dialogs.dart';
import '../local/stage6_secure_session_store.dart';
import '../network/ai_privacy.dart';
import 'public_policy_links.dart';
import '../network/api_client.dart';
import '../network/api_error_message.dart';
import '../network/report_receipt.dart';

class AiPrivacyButton extends ConsumerWidget {
  const AiPrivacyButton({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) => TextButton(
        onPressed: () => showActorDialog<void>(
          context: context,
          ref: ref,
          builder: (_) => const _AiPrivacyDialog(),
        ),
        child: const Text('خصوصية المساعد الذكي'),
      );
}

class AiReportButton extends ConsumerWidget {
  const AiReportButton(this.reference, {this.epoch, super.key});
  final String reference;
  final int? epoch;

  @override
  Widget build(BuildContext context, WidgetRef ref) => TextButton(
        onPressed: () async {
          final receipt = validAiReceipt(reference);
          final scope = ref.read(accountRequestScopeProvider);
          final openedAt =
              epoch ?? Stage6SecureSessionStore.instance.sessionEpoch;
          if (receipt == null ||
              !scope.isCurrent ||
              openedAt != Stage6SecureSessionStore.instance.sessionEpoch) {
            return;
          }
          final choice = await showActorDialog<String>(
            context: context,
            ref: ref,
            builder: (dialog) => SimpleDialog(
              title: const Text('الإبلاغ عن الإجابة'),
              children: [
                for (final reason in const {
                  'incorrect': 'معلومة غير صحيحة',
                  'unsafe': 'محتوى غير آمن',
                  'privacy': 'خصوصية البيانات',
                  'other': 'سبب آخر',
                }.entries)
                  SimpleDialogOption(
                    onPressed: () => Navigator.pop(dialog, reason.key),
                    child: Text(reason.value),
                  ),
              ],
            ),
          );
          if (choice == null ||
              !context.mounted ||
              openedAt != Stage6SecureSessionStore.instance.sessionEpoch) {
            return;
          }
          try {
            final dio = ref.read(dioProvider);
            final options = await scope.options();
            if (openedAt != Stage6SecureSessionStore.instance.sessionEpoch)
              return;
            final response = await dio.post<Map<String, dynamic>>('/ai/feedback/$receipt',
                data: {'reason': choice}, options: options);
            if (context.mounted && scope.isCurrent &&
                openedAt == Stage6SecureSessionStore.instance.sessionEpoch) {
              final data = response.data?['data'];
              showReportReceipt(context, ref,
                ReportReceipt.fromJson(data is Map<String, dynamic> ? data : null));
            }
          } catch (error) {
            if (context.mounted && scope.isCurrent &&
                openedAt == Stage6SecureSessionStore.instance.sessionEpoch) {
              ScaffoldMessenger.of(context)
                  .showSnackBar(SnackBar(content: Text(friendlyApiError(error))));
            }
          }
        },
        child: const Text('أبلغ عن الإجابة'),
      );
}

class _AiPrivacyDialog extends ConsumerStatefulWidget {
  const _AiPrivacyDialog();

  @override
  ConsumerState<_AiPrivacyDialog> createState() => _AiPrivacyDialogState();
}

class _AiPrivacyDialogState extends ConsumerState<_AiPrivacyDialog> {
  late final AccountRequestScope _scope;
  late final int _epoch;
  Map<dynamic, dynamic>? _status;
  String? _error;
  bool _busy = true;

  @override
  void initState() {
    super.initState();
    _scope = ref.read(accountRequestScopeProvider);
    _epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    Future.microtask(_load);
  }

  bool get _current =>
      mounted &&
      _scope.isCurrent &&
      _epoch == Stage6SecureSessionStore.instance.sessionEpoch;

  Future<void> _load({String? purpose, String? decision}) async {
    if (!_current) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final dio = ref.read(dioProvider);
      final options = await _scope.options();
      if (!_current) return;
      final document = _status?['document'];
      final response = purpose == null
          ? await dio.get('/ai/privacy', options: options)
          : await dio.put('/ai/privacy/$purpose', options: options, data: {
              'decision': decision,
              if (document is Map) 'version': document['version'],
              if (document is Map) 'sha256': document['sha256'],
            });
      final data = response.data;
      if (data is! Map || data['data'] is! Map)
        throw StateError('Invalid consent status.');
      if (_current) setState(() => _status = data['data'] as Map);
    } catch (error) {
      if (_current) setState(() => _error = friendlyApiError(error));
    } finally {
      if (_current) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final document = _status?['document'];
    final url = document is Map ? Uri.tryParse('${document['url']}') : null;
    final purposes = _status?['purposes'];
    return AlertDialog(
      scrollable: true,
      title: const Text('خصوصية المساعد الذكي'),
      content: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Text(
              'يمكنك اختيار ما تسمح بإرساله إلى Google Gemini لكل غرض. يمكنك متابعة البحث العادي.'),
          if (url != null &&
              url.scheme == 'https' &&
              url.host.isNotEmpty &&
              url.userInfo.isEmpty)
            TextButton(
              onPressed: () => PublicPolicyLinks.open(context, url.toString()),
              child: const Text('اقرأ الإفصاح المعتمد'),
            ),
          if (_status != null && _status?['eligible'] != true)
            const Text('الإتاحة الخاصة للمساعد غير مفعلة لحسابك.'),
          if (_error != null) Text(_error!),
          if (_busy) const LinearProgressIndicator(),
          if (purposes is List)
            for (final row in purposes.whereType<Map>())
              if (row['key'] is String &&
                  RegExp(r'^[a-z_]{1,30}$').hasMatch(row['key'] as String)) ...[
                Text('${row['label']}'),
                Wrap(children: [
                  if (row['decision'] == 'accepted')
                    TextButton(
                      onPressed: _busy
                          ? null
                          : () => _load(
                              purpose: row['key'] as String,
                              decision: 'revoked'),
                      child: const Text('اسحب الموافقة'),
                    ),
                  if (_status?['eligible'] == true &&
                      document is Map &&
                      row['accepted'] != true) ...[
                    TextButton(
                      onPressed: _busy
                          ? null
                          : () => _load(
                              purpose: row['key'] as String,
                              decision: 'accepted'),
                      child: const Text('أوافق على الإرسال'),
                    ),
                    TextButton(
                      onPressed: _busy || row['decision'] == 'declined'
                          ? null
                          : () => _load(
                              purpose: row['key'] as String,
                              decision: 'declined'),
                      child: const Text('أرفض'),
                    ),
                  ],
                ]),
              ],
        ],
      ),
      actions: [
        if (_error != null && !_busy)
          TextButton(onPressed: _load, child: const Text('أعد التحميل')),
        TextButton(
            onPressed: () => Navigator.pop(context),
            child: const Text('إغلاق')),
      ],
    );
  }
}
