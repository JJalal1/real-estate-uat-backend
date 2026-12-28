import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'dart:async';
import 'dart:io';

import 'package:flutter/services.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import '../../../core/network/api_error_message.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import 'actor_scoped_page.dart';
import '../../../core/widgets/app_components.dart';
import '../../../core/widgets/public_policy_links.dart';
import '../../../core/widgets/ai_privacy_actions.dart';
import '../data/account_safety_repository.dart';
import '../data/auth_controller.dart';

Future<void> _clearVideoDrafts(int actor) async {
  try {
    await const MethodChannel('real_estate/video').invokeMethod<void>('eraseVideoDrafts', {'actor': actor});
  } on PlatformException {
    // Device scratch expires independently of the confirmed server erasure.
  } on MissingPluginException {
    // Existing app hosts can complete account erasure without the native vault.
  }
}

// A success page requires this in-memory receipt from a verified deletion;
// it cannot be reconstructed from a URL or retained across a new login.
final accountErasureReceiptProvider = StateProvider<({int actor, String? reference})?>((ref) {
  ref.listen(authControllerProvider, (_, next) {
    if (next.asData?.value != null) ref.invalidateSelf();
  });
  return null;
});

class AccountSafetyScreen extends ConsumerWidget {
  const AccountSafetyScreen({super.key});
  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final actor = ref.watch(authControllerProvider).asData?.value?.id;
    return actor == null ? const Scaffold(body: Center(child: AppText('سجّل الدخول للمتابعة.')))
      : ActorBoundPage(title: 'الأمان والخصوصية', builder: (_) =>
          _AccountSafetyBody(key: ValueKey((actor, Stage6SecureSessionStore.instance.sessionEpoch)), actorId: actor));
  }
}
class _AccountSafetyBody extends ConsumerStatefulWidget {
  const _AccountSafetyBody({required this.actorId, super.key});
  final int actorId;
  @override
  ConsumerState<_AccountSafetyBody> createState() => _AccountSafetyBodyState();
}
class _AccountSafetyBodyState extends ConsumerState<_AccountSafetyBody> {
  List<BlockedAccount> _blocked = const [];
  DeletionRequestStatus? _deletion;
  String? _error;
  bool _loading = true, _busy = false, _more = false, _confirming = false;
  int _page = 1, _generation = 0;
  late final int _epoch;
  bool get _valid => mounted && _epoch == Stage6SecureSessionStore.instance.sessionEpoch &&
    ref.read(authControllerProvider).asData?.value?.id == widget.actorId;
  bool get _limited {
    final actor = ref.read(authControllerProvider).asData?.value;
    return actor == null || !actor.isActive || actor.paymentOnlyReceivableId != null;
  }
  @override
  void initState() { super.initState(); _epoch = Stage6SecureSessionStore.instance.sessionEpoch; Future.microtask(_load); }
  Future<void> _load({bool more = false}) async {
    if (!_valid) return;
    if (_limited) {
      setState(() => _loading = false);
      return;
    }
    if (more && (_busy || _loading || !_more)) return;
    final generation = ++_generation;
    setState(() { _error = null; if (more) { _busy = true; } else { _loading = true; } });
    try {
      final repo = ref.read(accountSafetyRepositoryProvider);
      final page = more ? _page + 1 : 1;
      final values = await Future.wait<dynamic>([repo.blocked(page: page), repo.deletionStatus()]);
      if (!_valid || generation != _generation) return;
      final result = values[0] as BlockedAccountPage;
      setState(() {
        _blocked = more ? [..._blocked, ...result.accounts] : result.accounts;
        _more = result.hasMore; _page = page; _deletion = values[1] as DeletionRequestStatus;
      });
    } catch (error) {
      if (_valid && generation == _generation) setState(() => _error = friendlyApiError(error));
    } finally {
      if (_valid && generation == _generation) setState(() { _loading = false; _busy = false; });
    }
  }
  Future<bool> _confirm({required String title, required String message, required String action}) async {
    if (_confirming) return false;
    setState(() => _confirming = true);
    try { return await showActorDialog<bool>(context: context, ref: ref, builder: (dialog) => AlertDialog(
      scrollable: true, title: Text(title), content: Text(message), actions: [
        TextButton(onPressed: () => Navigator.pop(dialog, false), child: const AppText('إلغاء')),
        FilledButton(onPressed: () => Navigator.pop(dialog, true), child: Text(action)),
      ])) ?? false; } finally { if (_valid) setState(() => _confirming = false); }
  }
  Future<void> _unblock(BlockedAccount account) async {
    if (_busy || !await _confirm(title: 'إلغاء الحظر؟', message: 'يمكن استئناف الرسائل الجديدة إذا كانت متاحة لدى الطرف الآخر. يبقى تاريخ المحادثة محفوظًا.', action: 'إلغاء الحظر') || !_valid) return;
    setState(() => _busy = true);
    try {
      await ref.read(accountSafetyRepositoryProvider).setBlocked(account.id, false);
      if (_valid) setState(() => _blocked = _blocked.where((x) => x.id != account.id).toList());
    } catch (error) { if (mounted && _valid) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(friendlyApiError(error)))); }
    finally { if (_valid) setState(() => _busy = false); }
  }
  Future<void> _requestDeletion() async {
    if (_busy || !await _confirm(title: 'إرسال طلب حذف الحساب؟', message: 'يراجع الدعم طلبك والحقوق القائمة والبيانات الواجب الاحتفاظ بها. إرسال الطلب لا يحذف حسابك أو إعلاناتك، وستتابع الرد من الدعم.', action: 'إرسال الطلب للمراجعة') || !_valid) return;
    setState(() => _busy = true);
    try {
      final status = await ref.read(accountSafetyRepositoryProvider).requestDeletion();
      if (_valid) setState(() => _deletion = status);
    } catch (error) { if (mounted && _valid) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(friendlyApiError(error)))); }
    finally { if (_valid) setState(() => _busy = false); }
  }
  Future<void> _eraseAccount() async {
    if (_busy || _confirming || !_valid) return;
    setState(() => _confirming = true);
    try {
      final repo = ref.read(accountSafetyRepositoryProvider);
      final overview = await repo.deletionOverview();
      if (!mounted || !_valid) return;
      final actor = ref.read(authControllerProvider).asData?.value;
      final allowedReceivable = actor?.paymentOnlyReceivableId;
      final decision = await showActorDialog<({bool confirmed, int? receivable})>(context: context, ref: ref,
        barrierDismissible: false, builder: (_) => _ErasureConfirmationDialog(
          overview: overview, allowReceivable: (id) => allowedReceivable == id ||
              (allowedReceivable == null && (actor?.isActive == true || actor?.hasAutomaticSuspension == true)),
          fetchPage: (page) => repo.deletionOverview(page: page),
        ));
      if (!mounted || decision == null || !_valid) return;
      final receivable = decision.receivable;
      if (receivable != null) {
        context.push('/finance/receivables/$receivable');
        return;
      }
      if (!decision.confirmed) return;

      setState(() => _busy = true);
      final reference = await repo.eraseAccount();
      if (!mounted || !_valid) return;
      if (Platform.isAndroid || Platform.isIOS) {
        unawaited(_clearVideoDrafts(widget.actorId));
      }
      // Capture the app-level objects before logout withdraws this actor's
      // private page. A failed server logout cannot undo a verified erasure.
      final container = ProviderScope.containerOf(context, listen: false);
      final router = GoRouter.of(context);
      try {
        await ref.read(authControllerProvider.notifier).logout();
      } catch (_) {
        if (container.read(authControllerProvider).asData?.value != null) rethrow;
      }
      // Never replace a newer account's route with an old erasure receipt.
      if (container.read(authControllerProvider).asData?.value == null) {
        container.read(accountErasureReceiptProvider.notifier).state = (actor: widget.actorId, reference: reference);
        router.go('/account-deleted');
      }
    } catch (error) {
      if (mounted && _valid) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(friendlyApiError(error))),
        );
      }
    } finally {
      if (mounted && _valid) setState(() { _confirming = false; _busy = false; });
    }
  }
  @override
  Widget build(BuildContext context) => AppDirectionality( child: Scaffold(
    appBar: AppBar(title: const AppText('الأمان والخصوصية'), actions: [IconButton(tooltip: 'تحديث', onPressed: _loading || _busy || _confirming ? null : _load, icon: const Icon(Icons.refresh))]),
    body: _loading ? const AppLoadingState() : ListView(padding: const EdgeInsets.all(16), children: [
      if (_error != null) ...[AppErrorState(message: _error!, onRetry: _load), const SizedBox(height: 16)],
      if (!_limited) AppSurface(child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        AppText('الحسابات المحظورة', style: Theme.of(context).textTheme.titleMedium),
        const SizedBox(height: 8), const AppText('الحظر يوقف الرسائل الجديدة بينكما. تبقى المحادثات السابقة وإمكانية البلاغ محفوظة.'),
        if (_blocked.isEmpty && _error == null) const Padding(padding: EdgeInsets.symmetric(vertical: 16), child: AppText('لا توجد حسابات محظورة.')),
        for (final account in _blocked) Padding(padding: const EdgeInsets.only(top: 12), child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text(account.name), Align(alignment: AlignmentDirectional.centerEnd, child: TextButton(onPressed: _busy || _confirming ? null : () => _unblock(account), child: const AppText('إلغاء الحظر'))),
        ])),
        if (_more) TextButton(onPressed: _busy || _confirming ? null : () => _load(more: true), child: const AppText('عرض المزيد')),
      ])),
      const SizedBox(height: 16),
      AppSurface(child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        AppText('حذف الحساب', style: Theme.of(context).textTheme.titleMedium),
        const SizedBox(height: 8),
        const AppText(
          'عند الحذف تُلغى الجلسات وتُمسح بيانات الهوية وتُؤرشف الإعلانات. '
          'قد تبقى الوثائق الخاضعة للحفظ والسجلات المشتركة اللازمة لحماية حقوق الأطراف.',
        ),
        const SizedBox(height: 12),
        FilledButton.icon(
          key: const ValueKey('delete-account-forever'),
          onPressed: _busy || _confirming ? null : _eraseAccount,
          icon: const Icon(Icons.delete_forever_outlined),
          label: const AppText('حذف الحساب نهائيًا'),
        ),
        const SizedBox(height: 8),
        if (!_limited) TextButton(
          key: const ValueKey('request-account-deletion'),
          onPressed: _busy || _confirming ? null : _requestDeletion,
          child: const AppText('أحتاج مراجعة الدعم قبل الحذف'),
        ),
        const PublicPolicyLinks(),
        if (!_limited) const AiPrivacyButton(),
        if (_deletion?.hasRequest == true) ...[
          const SizedBox(height: 8),
          Semantics(liveRegion: true, child: Text('${_deletion!.label} — ${_deletion!.reference}')),
          TextButton(
            onPressed: () => context.push('/support?case=${_deletion!.caseId}'),
            child: const AppText('متابعة الطلب في الدعم'),
          ),
        ],
      ])),
      if (_busy) const Padding(padding: EdgeInsets.all(16), child: Center(child: CircularProgressIndicator())),
    ])));
}

class _ErasureConfirmationDialog extends StatefulWidget {
  const _ErasureConfirmationDialog({required this.overview, required this.allowReceivable, required this.fetchPage});
  final AccountDeletionOverview overview;
  final bool Function(int id) allowReceivable;
  final Future<AccountDeletionOverview> Function(int page) fetchPage;

  @override
  State<_ErasureConfirmationDialog> createState() => _ErasureConfirmationDialogState();
}

class _ErasureConfirmationDialogState extends State<_ErasureConfirmationDialog> {
  late var _overview = widget.overview;
  int _page = 1;
  bool _loading = false;
  String? _error;

  Future<void> _loadPage(int page) async {
    setState(() { _loading = true; _error = null; });
    try {
      final next = await widget.fetchPage(page);
      if (!mounted) return;
      setState(() { _page = page; _overview = next; });
    } catch (error) {
      if (mounted) setState(() => _error = friendlyApiError(error));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  String _adenDate(BuildContext context, DateTime value) {
    final date = value.toUtc().add(const Duration(hours: 3));
    final locale = MaterialLocalizations.of(context);
    final time = locale.formatTimeOfDay(TimeOfDay(hour: date.hour, minute: date.minute), alwaysUse24HourFormat: true);
    return '${locale.formatCompactDate(date)} $time';
  }

  @override
  Widget build(BuildContext context) => Directionality(
    textDirection: TextDirection.rtl,
    child: AlertDialog(
      scrollable: true,
      title: const AppText('حذف الحساب نهائيًا'),
      content: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
        const AppText('سيلغى دخولك وتزال بيانات هويتك من الحساب وتختفي إعلاناتك من العرض.'),
        const SizedBox(height: 12),
        const AppText('الحذف مجاني. تبقى المستحقات والعقود قائمة، ويمكنك متابعة الحذف قبل السداد.'),
        const FinancialDisclosureLink(),
        for (final entry in _overview.outstanding.entries)
          Text('إجمالي المتبقي للمنصة ${entry.value} ${entry.key}'),
        for (final entry in _overview.pendingPayouts.entries)
          Text('دفعات مستحقة لك قيد التسوية ${entry.value} ${entry.key}'),
        for (final due in _overview.receivables) ...[
          const Divider(),
          Text('${due.reference} · ${due.reason} · ${due.amount} ${due.currency}'),
          Text(due.statusLabel),
          if (due.proofUnderReview) const AppText('إثبات سداد قيد المراجعة'),
          if (due.dueAt case final date?) Text('موعد السداد ${_adenDate(context, date)} بتوقيت اليمن'),
          if (widget.allowReceivable(due.id)) TextButton(
            onPressed: () => Navigator.pop(context, (confirmed: false, receivable: due.id)),
            child: const AppText('التفاصيل والسداد'),
          ),
        ],
        if (_error case final message?) Text(message),
        if (_page > 1) TextButton(onPressed: _loading ? null : () => _loadPage(_page - 1),
          child: const AppText('المستحقات السابقة')),
        if (_overview.hasMore) TextButton(onPressed: _loading ? null : () => _loadPage(_page + 1),
          child: const AppText('المستحقات التالية')),
        if (_loading) const LinearProgressIndicator(),
      ]),
      actions: [
        TextButton(onPressed: () => Navigator.pop(context), child: const AppText('إلغاء')),
        FilledButton(
          key: const ValueKey('erase-account-forever'),
          style: FilledButton.styleFrom(
            backgroundColor: Theme.of(context).colorScheme.error,
            foregroundColor: Theme.of(context).colorScheme.onError,
          ),
          onPressed: () => Navigator.pop(context, (confirmed: true, receivable: null)),
          child: const AppText('تأكيد حذف الحساب'),
        ),
      ],
    ),
  );
}

class AccountDeletedScreen extends ConsumerWidget {
  const AccountDeletedScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final receipt = ref.watch(accountErasureReceiptProvider);
    final guest = ref.watch(authControllerProvider).asData?.value == null;
    void home() {
      ref.read(accountErasureReceiptProvider.notifier).state = null;
      context.go('/');
    }
    if (receipt == null || !guest) {
      return Scaffold(body: Center(child: TextButton(onPressed: home,
        child: const AppText('العودة للرئيسية'))));
    }
    return Directionality(
    textDirection: TextDirection.rtl,
    child: Scaffold(
      appBar: AppBar(title: const AppText('عقاري'), automaticallyImplyLeading: false),
      body: Center(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(24),
          child: AppSurface(
            child: Column(mainAxisSize: MainAxisSize.min, children: [
              Icon(Icons.check_circle_outline, color: Theme.of(context).colorScheme.primary, size: 36),
              const SizedBox(height: 16),
              AppText('تم حذف حسابك نهائيًا', style: Theme.of(context).textTheme.titleLarge),
              if (receipt.reference case final reference?) ...[
                const SizedBox(height: 8),
                const AppText('مرجع الحذف'),
                SelectableText(reference, textDirection: TextDirection.ltr),
              ],
              const SizedBox(height: 16),
              FilledButton(
                key: const ValueKey('account-deleted-home'),
                onPressed: home,
                child: const AppText('العودة للرئيسية'),
              ),
            ]),
          ),
        ),
      ),
    ),
  );
  }
}
