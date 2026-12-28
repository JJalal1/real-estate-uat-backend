import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../features/account/data/account_request_scope.dart';
import '../../features/account/presentation/actor_scoped_page.dart';
import '../../features/community/presentation/community_dialogs.dart';
import '../local/stage6_secure_session_store.dart';
import '../network/ai_privacy.dart';
import '../network/api_client.dart';
import '../network/api_error_message.dart';
import '../network/legal_documents.dart';
import '../network/report_receipt.dart';
import 'public_policy_links.dart';

class AiPrivacyButton extends ConsumerWidget {
  const AiPrivacyButton({this.prompt, super.key});

  final AiConsentPrompt? prompt;

  @override
  Widget build(BuildContext context, WidgetRef ref) => TextButton(
        onPressed: () async {
          final notice = prompt;
          if (!ref.read(accountRequestScopeProvider).isCurrent ||
              (notice != null &&
                  notice.epoch != Stage6SecureSessionStore.instance.sessionEpoch)) {
            return;
          }
          if (notice != null) {
            ScaffoldMessenger.maybeOf(context)?.hideCurrentSnackBar();
          }
          await showActorDialog<void>(
            context: context,
            ref: ref,
            builder: (_) => _AiPrivacyDialog(purpose: notice?.purpose),
          );
        },
        child: Text(prompt == null ? 'خصوصية المساعد الذكي' : 'راجع موافقة Gemini'),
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
              title: const AppText('الإبلاغ عن الإجابة'),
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
            if (openedAt != Stage6SecureSessionStore.instance.sessionEpoch) {
              return;
            }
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
        child: const AppText('أبلغ عن الإجابة'),
      );
}

class _AiPrivacyDialog extends ConsumerStatefulWidget {
  const _AiPrivacyDialog({this.purpose});

  final String? purpose;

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
              if (decision != 'revoked' && document is Map) ...{
                'version': document['version'],
                'sha256': document['sha256'],
              },
            });
      final data = response.data;
      if (data is! Map || data['data'] is! Map) {
        throw StateError('Invalid consent status.');
      }
      if (_current) setState(() => _status = data['data'] as Map);
    } catch (error) {
      if (_current) {
        setState(() {
          if (purpose != null &&
              error is DioException &&
              error.response?.statusCode == 409) {
            _status = null;
            _error = 'تغيّر إصدار السياسة. أعد تحميل الإصدار الساري قبل اختيارك.';
          } else {
            _error = friendlyApiError(error);
          }
        });
      }
    } finally {
      if (_current) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final document = _status?['document'];
    final rawUrl = document is Map ? document['url'] : null;
    final version = document is Map ? document['version'] : null;
    final digest = document is Map ? document['sha256'] : null;
    final url = rawUrl is String ? Uri.tryParse(rawUrl) : null;
    final location = url != null && isPublicLegalHttps(url) && !url.hasQuery && !url.hasFragment
        ? LegalDocumentLocation.fromUri(Uri(path: url.path))
        : null;
    final canReview = location?.key == 'ai' &&
        version is String &&
        location!.version == version &&
        digest is String &&
        RegExp(r'^[a-f0-9]{64}$').hasMatch(digest);
    final purposes = _status?['purposes'];
    return AlertDialog(
      scrollable: true,
      title: const AppText('خصوصية المساعد الذكي'),
      content: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const AppText(
              'تُشارك البيانات الموضحة لكل غرض مع Google Gemini عند موافقتك. يمكنك متابعة البحث العادي والعمل يدويًا.'),
          if (canReview)
            TextButton(
              onPressed: () => PublicPolicyLinks.open(context, location.path),
              child: Text('سياسة استخدام الذكاء الاصطناعي · الإصدار $version'),
            ),
          if (_status != null && _status?['eligible'] != true)
            const AppText('الإتاحة الخاصة للمساعد غير مفعلة لحسابك.'),
          if (_status?['eligible'] == true && !canReview)
            const AppText('تعذّر عرض إصدار السياسة الساري.'),
          if (_error != null) Text(_error!),
          if (_busy) const LinearProgressIndicator(),
          if (purposes is List)
            for (final row in purposes.whereType<Map>())
              if (validAiPurpose(row['key']) != null &&
                  (widget.purpose == null || widget.purpose == row['key'])) ...[
                Text('${row['label']}'),
                if (row['disclosure'] case final String details) Text(details),
                if (row['accepted'] == true)
                  const AppText('الموافقة سارية لهذا الغرض. يمكنك العودة وإعادة المحاولة.'),
                Wrap(children: [
                  if (row['decision'] == 'accepted')
                    TextButton(
                      onPressed: _busy
                          ? null
                          : () => _load(
                              purpose: row['key'] as String,
                              decision: 'revoked'),
                      child: const AppText('اسحب الموافقة'),
                    ),
                  if (_status?['eligible'] == true &&
                      canReview &&
                      row['accepted'] != true) ...[
                    TextButton(
                      onPressed: _busy
                          ? null
                          : () => _load(
                              purpose: row['key'] as String,
                              decision: 'accepted'),
                      child: const AppText('أوافق على الإرسال'),
                    ),
                    TextButton(
                      onPressed: _busy || row['decision'] == 'declined'
                          ? null
                          : () => _load(
                              purpose: row['key'] as String,
                              decision: 'declined'),
                      child: const AppText('أرفض'),
                    ),
                  ],
                ]),
              ],
        ],
      ),
      actions: [
        if (_error != null && !_busy)
          TextButton(onPressed: _load, child: const AppText('أعد التحميل')),
        TextButton(
            onPressed: () => Navigator.pop(context),
            child: const AppText('إغلاق')),
      ],
    );
  }
}
