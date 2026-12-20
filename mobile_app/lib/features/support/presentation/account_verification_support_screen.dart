import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'dart:typed_data';

import 'package:flutter/material.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/account_verification_queue.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../account/data/auth_controller.dart';
import '../../account/data/account_request_scope.dart';
import '../data/account_verification_support_repository.dart';

final verificationSupportQueueProvider = StateNotifierProvider.autoDispose.family<
    VerificationQueue<AccountVerificationSupportItem>,
    VerificationQueueState<AccountVerificationSupportItem>, int?>((ref, focus) =>
  createVerificationQueue<AccountVerificationSupportItem>(ref,
    load: (page) => ref.read(accountVerificationSupportRepositoryProvider).pending(
      userId: focus, page: page, perPage: focus == null ? 40 : 1),
    idOf: (item) => item.userId,
    invalidate: ref.invalidateSelf));

class AccountVerificationSupportScreen extends ConsumerWidget {
  const AccountVerificationSupportScreen({super.key, this.focusUserId});

  final int? focusUserId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final actor = ref.watch(authControllerProvider).asData?.value?.id;
    final scope = ref.watch(accountRequestScopeProvider);
    return actor == null ? const Scaffold(body: Center(child: AppText('سجّل الدخول للمتابعة.')))
      : _VerificationSupportBody(key: ValueKey((actor, Stage6SecureSessionStore.instance.sessionEpoch, scope, focusUserId)), focusUserId: focusUserId);
  }
}
class _VerificationSupportBody extends ConsumerStatefulWidget {
  const _VerificationSupportBody({this.focusUserId, super.key});
  final int? focusUserId;
  @override
  ConsumerState<_VerificationSupportBody> createState() => _AccountVerificationSupportScreenState();
}

class _AccountVerificationSupportScreenState
    extends ConsumerState<_VerificationSupportBody> {
  int? _approvingUserId;
  int _sessionVersion = 0;
  bool _expired = false;
  late int? _actor;
  late int _epoch;

  @override
  void initState() {
    super.initState();
    _actor = ref.read(authControllerProvider).asData?.value?.id;
    _epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    ref.listenManual(authControllerProvider, (_, next) {
      final actor = next.asData?.value?.id;
      final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
      if (actor == _actor && epoch == _epoch) return;
      _expired = true;
      _sessionVersion++;
      _actor = actor;
      _epoch = epoch;
    });
  }

  bool _current(int version, int epoch) => mounted && !_expired && _actor != null &&
      version == _sessionVersion && epoch == Stage6SecureSessionStore.instance.sessionEpoch &&
      _actor == ref.read(authControllerProvider).asData?.value?.id;

  Future<void> _refresh() => ref.read(
    verificationSupportQueueProvider(widget.focusUserId).notifier).refresh();

  @override
  Widget build(BuildContext context) {
    return AppDirectionality(

      child: Scaffold(
        appBar: AppBar(
          title: AppText(widget.focusUserId == null
              ? 'طلبات تحقق الحسابات'
              : 'تفاصيل طلب التحقق'),
          actions: [
            IconButton(
              tooltip: 'تحديث',
              onPressed: _approvingUserId == null ? _refresh : null,
              icon: const EbrokerIcon(Icons.refresh),
            ),
          ],
        ),
        body: _queueBody(),
      ),
    );
  }

  Widget _queueBody() {
    final state = ref.watch(verificationSupportQueueProvider(widget.focusUserId));
    final controller = ref.read(verificationSupportQueueProvider(widget.focusUserId).notifier);
    if (state.items.isEmpty && state.loading) return const AppLoadingState();
    if (state.items.isEmpty && state.error != null) {
      return AppErrorState(message: friendlyApiError(state.error!), onRetry: _refresh);
    }
    if (state.items.isEmpty) {
      return RefreshIndicator(onRefresh: _refresh,
        child: ListView(physics: const AlwaysScrollableScrollPhysics(), children: [
          const SizedBox(height: 140),
          const EbrokerIcon(Icons.fact_check_outlined, size: 56),
          const SizedBox(height: 14),
          Center(child: AppText(widget.focusUserId == null
            ? 'لا توجد طلبات تحقق معلقة حاليًا.'
            : 'طلب التحقق غير موجود في قائمة المراجعة الحالية.')),
        ]));
    }
    final hasStatus = state.loading || state.error != null;
    final hasFooter = state.page!.hasMore;
    return RefreshIndicator(onRefresh: _refresh,
      child: ListView.separated(key: ObjectKey(controller),
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.fromLTRB(14, 12, 14, 28),
        itemCount: state.items.length + 1 + (hasStatus ? 1 : 0) + (hasFooter ? 1 : 0),
        separatorBuilder: (_, __) => const SizedBox(height: 8),
        itemBuilder: (context, index) {
          if (index == 0) {
            return Card(child: Padding(padding: const EdgeInsets.all(14),
              child: AppText(widget.focusUserId == null
                ? 'الوارد المشترك يعرض الطلبات غير المسندة. استلم المهمة من مركز الدعم قبل تنفيذ قرار عليها.'
                : 'هذه المهمة مفتوحة من مساحة العمل. راجع البيانات والمستندات ثم نفذ الإجراء المسموح لك.')));
          }
          if (hasStatus && index == 1) {
            return AppRefreshStatus(loading: state.loading,
              error: state.error == null ? null : friendlyApiError(state.error!), onRetry: _refresh);
          }
          final itemIndex = index - 1 - (hasStatus ? 1 : 0);
          if (itemIndex == state.items.length) {
            if (state.loadingMore || state.pageError != null) {
              return AppRefreshStatus(key: const ValueKey('verification-page-status'),
                loading: state.loadingMore,
                error: state.pageError == null ? null : friendlyApiError(state.pageError!),
                onRetry: controller.loadMore);
            }
            return TextButton(key: const ValueKey('verification-more'),
              onPressed: state.loading || state.error != null ? null : controller.loadMore,
              child: const AppText('المزيد من طلبات التحقق'));
          }
          final item = state.items[itemIndex];
          final location = <String>[item.detailText('governorate'), item.detailText('district')]
              .where((value) => value.isNotEmpty).join(' - ');
          return Card(key: ValueKey('verification-${item.userId}'), child: ListTile(
            leading: const CircleAvatar(child: EbrokerIcon(Icons.verified_user_outlined)),
            title: AppText(item.name.isEmpty ? 'مستخدم #${item.userId}' : item.name,
              style: const TextStyle(fontWeight: FontWeight.w700)),
            subtitle: Text([item.typeLabel, if (item.phone.isNotEmpty) item.phone,
              if (location.isNotEmpty) location].join('\n')),
            isThreeLine: item.phone.isNotEmpty || location.isNotEmpty,
            trailing: _approvingUserId == item.userId
              ? const SizedBox.square(dimension: 22, child: CircularProgressIndicator(strokeWidth: 2))
              : const EbrokerIcon(Icons.chevron_left),
            onTap: _approvingUserId == null ? () => _showDetails(item) : null));
        }));
  }

  Future<void> _showDetails(AccountVerificationSupportItem item) async {
    final version = _sessionVersion, epoch = _epoch;
    if (!_current(version, epoch)) return;
    final documents = _documentsFor(item.type);
    await showActorDialog<void>(
      ref: ref,
      context: context,
      builder: (dialogContext) => AppDirectionality(

        child: AlertDialog(
          title: AppText(item.name.isEmpty ? 'طلب تحقق #${item.userId}' : item.name),
          content: SizedBox(
            width: 520,
            child: SingleChildScrollView(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisSize: MainAxisSize.min,
                children: [
                  _InfoLine(label: 'نوع الحساب', value: item.typeLabel),
                  if (item.phone.isNotEmpty)
                    _InfoLine(label: 'الهاتف', value: item.phone),
                  _detail(item, 'المحافظة', 'governorate'),
                  _detail(item, 'المديرية', 'district'),
                  if (item.type == 'broker') ...[
                    _detail(item, 'مناطق العمل', 'work_areas'),
                    _detail(item, 'التخصصات', 'specialties'),
                  ],
                  if (item.type == 'office') ...[
                    _detail(item, 'اسم المكتب', 'office_name'),
                    _detail(item, 'رقم السجل التجاري', 'commercial_register_number'),
                    _detail(item, 'الحي', 'neighborhood'),
                    _detail(item, 'الشارع', 'street'),
                    _detail(item, 'أقرب معلم', 'landmark'),
                    _detail(item, 'هاتف المكتب', 'office_phone'),
                    _detail(item, 'خط العرض', 'latitude'),
                    _detail(item, 'خط الطول', 'longitude'),
                  ],
                  const Divider(height: 28),
                  const AppText(
                    'المستندات',
                    style: TextStyle(fontWeight: FontWeight.w600),
                  ),
                  const SizedBox(height: 8),
                  ...documents.map(
                    (document) => Padding(
                      padding: const EdgeInsets.only(bottom: 6),
                      child: EbrokerOutlinedButton.icon(
                        onPressed: () => _openDocument(item, document),
                        icon: const EbrokerIcon(Icons.image),
                        label: Text(document.label),
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.of(dialogContext).pop(),
              child: const AppText('إغلاق'),
            ),
            EbrokerFilledButton.icon(
              onPressed: () {
                Navigator.of(dialogContext).pop();
                if (_current(version, epoch)) _confirmApprove(item);
              },
              icon: const EbrokerIcon(Icons.verified_outlined),
              label: const AppText('اعتماد التحقق'),
            ),
          ],
        ),
      ),
    );
  }

  Widget _detail(
    AccountVerificationSupportItem item,
    String label,
    String key,
  ) {
    final value = item.detailText(key);
    if (value.isEmpty) return const SizedBox.shrink();
    return _InfoLine(label: label, value: value);
  }

  Future<void> _openDocument(
    AccountVerificationSupportItem item,
    _VerificationDocument document,
  ) async {
    final version = _sessionVersion, epoch = _epoch;
    if (!_current(version, epoch)) return;
    try {
      final bytes = await ref
          .read(accountVerificationSupportRepositoryProvider)
          .documentBytes(item.userId, document.kind);
      if (!_current(version, epoch)) return;
      if (bytes.isEmpty) {
        _message('المستند غير موجود أو فارغ.');
        return;
      }
      await _showImage(document.label, bytes);
    } catch (error) {
      if (_current(version, epoch)) _message('تعذر فتح ${document.label}: ${friendlyApiError(error)}');
    }
  }

  Future<void> _showImage(String title, Uint8List bytes) async {
    await showActorDialog<void>(
      ref: ref,
      context: context,
      builder: (dialogContext) => AppDirectionality(

        child: Dialog(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 700, maxHeight: 760),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                ListTile(
                  title: Text(title),
                  trailing: IconButton(
                    tooltip: 'إغلاق',
                    onPressed: () => Navigator.of(dialogContext).pop(),
                    icon: const EbrokerIcon(Icons.close),
                  ),
                ),
                const Divider(height: 1),
                Flexible(
                  child: InteractiveViewer(
                    minScale: 0.8,
                    maxScale: 5,
                    child: Image.memory(
                      bytes,
                      fit: BoxFit.contain,
                      errorBuilder: (_, __, ___) => const Padding(
                        padding: EdgeInsets.all(24),
                        child: AppText('تعذر عرض هذا الملف كصورة.'),
                      ),
                    ),
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }

  Future<void> _confirmApprove(AccountVerificationSupportItem item) async {
    final version = _sessionVersion, epoch = _epoch;
    if (!_current(version, epoch)) return;
    final accepted = await showActorDialog<bool>(
      ref: ref,
      context: context,
      builder: (dialogContext) => AlertDialog(
        title: const AppText('اعتماد طلب التحقق؟'),
        content: AppText(
          'سيصبح حساب ${item.typeLabel} موثقًا، وبعد نجاح الاعتماد يستطيع استخدام صلاحيات النشر المسموحة لهذه الصفة.', english: 'The ${item.typeLabel} account will become documented and, after successful certification, it can use the permissible publishing powers.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(dialogContext).pop(false),
            child: const AppText('إلغاء'),
          ),
          EbrokerFilledButton(
            onPressed: () => Navigator.of(dialogContext).pop(true),
            child: const AppText('اعتماد'),
          ),
        ],
      ),
    );
    if (accepted != true || !_current(version, epoch)) return;
    setState(() => _approvingUserId = item.userId);
    try {
      await ref
          .read(accountVerificationSupportRepositoryProvider)
          .approve(item.userId);
      if (!_current(version, epoch)) return;
      _message('تم اعتماد طلب التحقق بنجاح.');
      await _refresh();
    } catch (error) {
      if (_current(version, epoch)) _message(friendlyApiError(error));
    } finally {
      if (_current(version, epoch)) setState(() => _approvingUserId = null);
    }
  }

  List<_VerificationDocument> _documentsFor(String type) => switch (type) {
        'owner' => const <_VerificationDocument>[
            _VerificationDocument('identity_document', 'صورة الهوية / الجواز'),
            _VerificationDocument('identity_back', 'الوجه الخلفي للهوية'),
            _VerificationDocument('selfie', 'صورة السيلفي'),
          ],
        'broker' => const <_VerificationDocument>[
            _VerificationDocument('identity_document', 'صورة الهوية / الجواز'),
            _VerificationDocument('identity_back', 'الوجه الخلفي للهوية'),
            _VerificationDocument('selfie', 'صورة السيلفي'),
            _VerificationDocument('professional_license', 'المستند المهني'),
          ],
        _ => const <_VerificationDocument>[
            _VerificationDocument('responsible_identity', 'هوية مسؤول المكتب'),
            _VerificationDocument('identity_back', 'الوجه الخلفي للهوية'),
            _VerificationDocument('selfie', 'صورة السيلفي'),
            _VerificationDocument('commercial_register', 'السجل التجاري'),
            _VerificationDocument('office_license', 'ترخيص المكتب'),
            _VerificationDocument('office_frontage', 'واجهة المكتب'),
            _VerificationDocument('office_logo', 'شعار المكتب'),
          ],
      };

  void _message(String message) {
    if (!mounted) return;
    ScaffoldMessenger.of(context)
      ..hideCurrentSnackBar()
      ..showSnackBar(SnackBar(content: Text(message)));
  }
}

class _InfoLine extends StatelessWidget {
  const _InfoLine({required this.label, required this.value});

  final String label;
  final String value;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(bottom: 6),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            SizedBox(
              width: 120,
              child: Text(
                '$label:',
                style: const TextStyle(fontWeight: FontWeight.w700),
              ),
            ),
            Expanded(child: Text(value)),
          ],
        ),
      );
}

class _VerificationDocument {
  const _VerificationDocument(this.kind, this.label);

  final String kind;
  final String label;
}
