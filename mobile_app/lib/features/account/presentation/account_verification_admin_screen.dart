import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'actor_scoped_page.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../data/account_verification_repository.dart';
import '../data/account_verification_queue.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../data/auth_controller.dart';
import '../data/account_request_scope.dart';
import '../domain/account_verification.dart';

final verificationAdminQueueProvider = StateNotifierProvider.autoDispose.family<
    VerificationQueue<AccountVerificationApplication>,
    VerificationQueueState<AccountVerificationApplication>, (String, String?)>((ref, filters) =>
  createVerificationQueue<AccountVerificationApplication>(ref,
    load: (page) => ref.read(accountVerificationRepositoryProvider).adminQueue(
      status: filters.$1, type: filters.$2, page: page),
    idOf: (item) => item.userId,
    invalidate: ref.invalidateSelf));

class AccountVerificationAdminScreen extends ConsumerWidget {
  const AccountVerificationAdminScreen({super.key});
  @override
  Widget build(BuildContext context, WidgetRef ref) => ActorBoundPage(
    title: 'مراجعة التحقق', builder: (_) => const _AccountVerificationAdminScreenBody());
}
class _AccountVerificationAdminScreenBody extends ConsumerStatefulWidget {
  const _AccountVerificationAdminScreenBody();
  @override
  ConsumerState<_AccountVerificationAdminScreenBody> createState() => _AccountVerificationAdminScreenState();
}

class _AccountVerificationAdminScreenState
    extends ConsumerState<_AccountVerificationAdminScreenBody> {
  String _status = 'pending';
  String _typeFilter = 'all';
  bool _busy = false;
  (String, String?) get _filters => (_status, _typeFilter == 'all' ? null : _typeFilter);

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(authControllerProvider).asData?.value;
    final allowed = user?.isPlatformOwner == true ||
        user?.hasPermission('accounts.verify_profiles') == true;
    return AppDirectionality(

      child: Scaffold(
        appBar: AppBar(
          title: const AppText('طلبات توثيق الحسابات'),
          actions: [
            IconButton(
              tooltip: 'تحديث',
              onPressed: _busy ? null : _reload,
              icon: const EbrokerIcon(Icons.refresh),
            ),
          ],
        ),
        body: !allowed
            ? const Center(child: AppText('لا تملك صلاحية مراجعة طلبات التحقق.'))
            : Column(
                children: [
                  Padding(
                    padding: const EdgeInsets.fromLTRB(12, 10, 12, 4),
                    child: Row(
                      children: [
                        Expanded(
                          child: DropdownButtonFormField<String>(
                            isExpanded: true,
                            value: _status,
                            decoration: const InputDecoration(
                              label: AppText('الحالة'),

                            ),
                            items: const [
                              DropdownMenuItem(
                                value: 'pending',
                                child: AppText('قيد المراجعة'),
                              ),
                              DropdownMenuItem(
                                value: 'needs_more_info',
                                child: AppText('يحتاج مستندًا إضافيًا'),
                              ),
                              DropdownMenuItem(
                                value: 'approved',
                                child: AppText('موثق'),
                              ),
                              DropdownMenuItem(
                                value: 'rejected',
                                child: AppText('مرفوض'),
                              ),
                            ],
                            onChanged: _busy
                                ? null
                                : (value) {
                                    if (value == null) return;
                                    setState(() {
                                      _status = value;
                                    });
                                  },
                          ),
                        ),
                        const SizedBox(width: 8),
                        Expanded(
                          child: DropdownButtonFormField<String>(
                            isExpanded: true,
                            value: _typeFilter,
                            decoration: const InputDecoration(
                              label: AppText('نوع الحساب'),

                            ),
                            items: const [
                              DropdownMenuItem<String>(
                                value: 'all',
                                child: AppText('الكل'),
                              ),
                              DropdownMenuItem<String>(
                                value: 'owner',
                                child: AppText('مالك'),
                              ),
                              DropdownMenuItem<String>(
                                value: 'broker',
                                child: AppText('دلال'),
                              ),
                              DropdownMenuItem<String>(
                                value: 'office',
                                child: AppText('مكتب عقارات'),
                              ),
                            ],
                            onChanged: _busy
                                ? null
                                : (value) {
                                    setState(() {
                                      if (value == null) return;
                                      _typeFilter = value;
                                    });
                                  },
                          ),
                        ),
                      ],
                    ),
                  ),
                  Expanded(
                    child: _queueBody(),
                  ),
                ],
              ),
      ),
    );
  }

  Widget _queueBody() {
    final state = ref.watch(verificationAdminQueueProvider(_filters));
    final controller = ref.read(verificationAdminQueueProvider(_filters).notifier);
    if (state.items.isEmpty && state.loading) return const AppLoadingState();
    if (state.items.isEmpty && state.error != null) {
      return AppErrorState(message: friendlyApiError(state.error!), onRetry: _reload);
    }
    final hasHeader = state.loading || state.error != null;
    final hasFooter = state.page?.hasMore ?? false;
    return RefreshIndicator(onRefresh: _reload,
      child: ListView.builder(
        key: ObjectKey(controller), physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.fromLTRB(12, 8, 12, 24),
        itemCount: state.items.isEmpty ? 1 : state.items.length + (hasHeader ? 1 : 0) + (hasFooter ? 1 : 0),
        itemBuilder: (context, index) {
          if (state.items.isEmpty) {
            return const Padding(padding: EdgeInsets.all(24),
              child: Center(child: AppText('لا توجد طلبات بهذه الفلاتر.')));
          }
          if (hasHeader && index == 0) {
            return AppRefreshStatus(loading: state.loading,
              error: state.error == null ? null : friendlyApiError(state.error!), onRetry: _reload);
          }
          final itemIndex = index - (hasHeader ? 1 : 0);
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
          return Card(key: ValueKey('verification-${item.userId}'),
            child: ListTile(
              leading: const CircleAvatar(child: EbrokerIcon(Icons.verified_user_outlined)),
              title: Text(item.name, style: const TextStyle(fontWeight: FontWeight.w600)),
              subtitle: Text('${item.typeLabel} • ${item.statusLabel}\n${item.phone ?? ''}'),
              isThreeLine: true, trailing: const EbrokerIcon(Icons.chevron_left),
              onTap: _busy ? null : () => _reviewApplication(item)));
        }));
  }

  Future<void> _reviewApplication(
      AccountVerificationApplication application) async {
    final repository = ref.read(accountVerificationRepositoryProvider);
    final actor = ref.read(authControllerProvider).asData?.value?.id;
    if (actor == null) return;
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final requestScope = ref.read(accountRequestScopeProvider);
    await Navigator.of(context).push<void>(
      MaterialPageRoute(
        builder: (_) => ActorBoundPage(title: 'مراجعة التحقق', actorId: actor,
          sessionEpoch: epoch, requestScope: requestScope,
          builder: (_) => _AccountVerificationReviewDetails(
            application: application,
            repository: repository,
            sessionEpoch: epoch,
            requestScope: requestScope,
            onAction: _performAction,
          )),
      ),
    );
    if (mounted) _reload();
  }

  Future<bool> _performAction(
    AccountVerificationApplication application,
    String action,
    String? note,
  ) async {
    if (!mounted) return false;
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final scope = ref.read(accountRequestScopeProvider);
    bool current() => mounted && scope.isCurrent &&
        epoch == Stage6SecureSessionStore.instance.sessionEpoch;
    setState(() => _busy = true);
    try {
      final repository = ref.read(accountVerificationRepositoryProvider);
      switch (action) {
        case 'approve':
          await repository.approve(application.userId, note: note);
          break;
        case 'more_info':
          await repository.requestMoreInfo(application.userId, note ?? '');
          break;
        case 'reject':
          await repository.reject(application.userId, note ?? '');
          break;
      }
      return current();
    } catch (error) {
      if (mounted && current()) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(friendlyApiError(error))),
        );
      }
      return false;
    } finally {
      if (current()) setState(() => _busy = false);
    }
  }

  Future<void> _reload() => ref.read(verificationAdminQueueProvider(_filters).notifier).refresh();
}

class _AccountVerificationReviewDetails extends ConsumerStatefulWidget {
  const _AccountVerificationReviewDetails({
    required this.application,
    required this.repository,
    required this.sessionEpoch,
    required this.requestScope,
    required this.onAction,
  });

  final AccountVerificationApplication application;
  final AccountVerificationRepository repository;
  final int sessionEpoch;
  final AccountRequestScope requestScope;
  final Future<bool> Function(
    AccountVerificationApplication application,
    String action,
    String? note,
  ) onAction;

  @override
  ConsumerState<_AccountVerificationReviewDetails> createState() =>
      _AccountVerificationReviewDetailsState();
}

class _AccountVerificationReviewDetailsState
    extends ConsumerState<_AccountVerificationReviewDetails> {
  bool _busy = false;

  @override
  Widget build(BuildContext context) {
    final a = widget.application;
    return AppDirectionality(

      child: Scaffold(
        appBar: AppBar(title: AppText('مراجعة ${a.typeLabel}', english: 'Audit ${a.typeLabel}')),
        body: ListView(
          padding: const EdgeInsets.fromLTRB(14, 12, 14, 110),
          children: [
            Card(
              child: Padding(
                padding: const EdgeInsets.all(14),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(a.name,
                        style: const TextStyle(
                            fontSize: 20, fontWeight: FontWeight.w600)),
                    const SizedBox(height: 6),
                    Text(a.phone ?? ''),
                    AppText('نوع الحساب: ${a.typeLabel}', english: 'Type of account: ${a.typeLabel}'),
                    AppText('الحالة: ${a.statusLabel}', english: 'Status: ${a.statusLabel}'),
                    if (a.note != null) AppText('الملاحظة السابقة: ${a.note}', english: 'Former note: ${a.note}'),
                  ],
                ),
              ),
            ),
            const SizedBox(height: 8),
            _detailsCard(a),
            const SizedBox(height: 8),
            AppText('المستندات',
                style: Theme.of(context)
                    .textTheme
                    .titleLarge
                    ?.copyWith(fontWeight: FontWeight.w600)),
            const SizedBox(height: 6),
            ...a.documents.map((document) => Card(
                  child: ListTile(
                    leading: const EbrokerIcon(Icons.description_outlined),
                    title: Text(accountVerificationDocumentLabel(document.kind),
                        style: const TextStyle(fontWeight: FontWeight.w700)),
                    subtitle: Text(document.originalName),
                    trailing: const EbrokerIcon(Icons.open_in_full),
                    onTap: _busy ? null : () => _openDocument(document),
                  ),
                )),
            if (a.status == 'pending' || a.status == 'needs_more_info') ...[
              const SizedBox(height: 16),
              EbrokerFilledButton.icon(
                onPressed: _busy ? null : () => _action('approve'),
                icon: const EbrokerIcon(Icons.verified_outlined),
                label: const AppText('اعتماد التحقق'),
              ),
              const SizedBox(height: 8),
              EbrokerOutlinedButton.icon(
                onPressed: _busy ? null : () => _action('more_info'),
                icon: const EbrokerIcon(Icons.info_outline),
                label: const AppText('طلب مستند أو توضيح إضافي'),
              ),
              const SizedBox(height: 8),
              EbrokerOutlinedButton.icon(
                onPressed: _busy ? null : () => _action('reject'),
                icon: const EbrokerIcon(Icons.cancel_outlined),
                label: const AppText('رفض الطلب'),
              ),
            ],
          ],
        ),
      ),
    );
  }

  Widget _detailsCard(AccountVerificationApplication a) {
    final rows = <(String, String?)>[
      ('المحافظة', a.detailText('governorate')),
      ('المديرية', a.detailText('district')),
      if (a.type == 'broker')
        ('مناطق العمل', a.detailStrings('work_areas').join('، ')),
      if (a.type == 'broker')
        ('التخصصات', a.detailStrings('specialties').join('، ')),
      if (a.type == 'office') ('اسم المكتب', a.detailText('office_name')),
      if (a.type == 'office')
        ('رقم السجل التجاري', a.detailText('commercial_register_number')),
      if (a.type == 'office') ('الحي', a.detailText('neighborhood')),
      if (a.type == 'office') ('الشارع', a.detailText('street')),
      if (a.type == 'office') ('أقرب معلم', a.detailText('landmark')),
      if (a.type == 'office') ('هاتف المكتب', a.detailText('office_phone')),
      if (a.type == 'office')
        (
          'الموقع',
          a.detailDouble('latitude') == null
              ? null
              : '${a.detailDouble('latitude')!.toStringAsFixed(6)}, ${a.detailDouble('longitude')!.toStringAsFixed(6)}'
        ),
    ];
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const AppText('بيانات الطلب',
                style: TextStyle(fontSize: 17, fontWeight: FontWeight.w600)),
            const Divider(),
            ...rows.where((row) => row.$2 != null && row.$2!.trim().isNotEmpty).map(
                  (row) => Padding(
                    padding: const EdgeInsets.only(bottom: 7),
                    child: Text('${row.$1}: ${row.$2}'),
                  ),
                ),
          ],
        ),
      ),
    );
  }

  Future<void> _openDocument(AccountVerificationDocumentItem document) async {
    final epoch = widget.sessionEpoch;
    final scope = widget.requestScope;
    bool current() => mounted && scope.isCurrent &&
        epoch == Stage6SecureSessionStore.instance.sessionEpoch;
    if (!mounted || !current()) return;
    setState(() => _busy = true);
    try {
      final bytes = await widget.repository
          .documentBytes(widget.application.userId, document.kind);
      if (!mounted || !current()) return;
      await showActorDialog<void>(
        context: context, ref: ref,
        builder: (context) => Dialog(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 720, maxHeight: 760),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                ListTile(
                  title: Text(accountVerificationDocumentLabel(document.kind)),
                  trailing: IconButton(
                    onPressed: () => Navigator.of(context).pop(),
                    icon: const EbrokerIcon(Icons.close),
                  ),
                ),
                Flexible(
                  child: InteractiveViewer(
                    child: Image.memory(
                      bytes,
                      fit: BoxFit.contain,
                      errorBuilder: (_, __, ___) => const Padding(
                        padding: EdgeInsets.all(30),
                        child: AppText('تعذر عرض هذا الملف كصورة.'),
                      ),
                    ),
                  ),
                ),
              ],
            ),
          ),
        ),
      );
    } catch (error) {
      if (mounted && current()) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(friendlyApiError(error))),
        );
      }
    } finally {
      if (current()) setState(() => _busy = false);
    }
  }

  Future<void> _action(String action) async {
    final epoch = widget.sessionEpoch;
    final scope = widget.requestScope;
    bool current() => mounted && scope.isCurrent &&
        epoch == Stage6SecureSessionStore.instance.sessionEpoch;
    if (!mounted || !current()) return;
    String? note;
    if (action == 'more_info' || action == 'reject') {
      note = await _askNote(
        action == 'reject' ? 'سبب الرفض' : 'ما المستند أو التوضيح المطلوب؟',
        required: true,
      );
      if (note == null || !current()) return;
    } else {
      note = await _askNote('ملاحظة الاعتماد (اختياري)', required: false);
      if (note == null || !current()) return;
    }
    setState(() => _busy = true);
    final ok = await widget.onAction(widget.application, action, note);
    if (!mounted || !current()) return;
    setState(() => _busy = false);
    if (ok) Navigator.of(context).pop();
  }

  Future<String?> _askNote(String title, {required bool required}) async {
    final controller = TextEditingController();
    final result = await showActorDialog<String?>(
      context: context, ref: ref,
      builder: (context) => AlertDialog(
        title: Text(title),
        content: TextField(
          controller: controller,
          maxLines: 4,
          decoration: const InputDecoration(),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(null),
            child: const AppText('إلغاء'),
          ),
          EbrokerFilledButton(
            onPressed: () {
              final value = controller.text.trim();
              if (required && value.length < 3) return;
              Navigator.of(context).pop(value.isEmpty ? '' : value);
            },
            child: const AppText('تأكيد'),
          ),
        ],
      ),
    );
    controller.dispose();
    return result;
  }
}
