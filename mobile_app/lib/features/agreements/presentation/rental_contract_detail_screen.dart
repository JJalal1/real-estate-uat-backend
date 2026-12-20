import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart' show AppErrorState, AppRefreshStatus, AppLoadingState;
import '../../account/presentation/actor_scoped_page.dart';
import '../../account/data/account_request_scope.dart';
import '../data/agreement_repository.dart';
import '../domain/agreement_models.dart';
import 'agreement_forms.dart';

class RentalContractDetailScreen extends ConsumerWidget {
  const RentalContractDetailScreen({required this.contractId, super.key});
  final int contractId;
  @override
  Widget build(BuildContext context, WidgetRef ref) => ActorBoundPage(title: 'عقد الإيجار داخل التطبيق', builder: (_) =>
    _RentalContractDetailScreenForActor(key: ValueKey(contractId), contractId: contractId));
}

class _RentalContractDetailScreenForActor extends ConsumerStatefulWidget {
  const _RentalContractDetailScreenForActor({required this.contractId, super.key});
  final int contractId;

  @override
  ConsumerState<_RentalContractDetailScreenForActor> createState() =>
      _RentalContractPageState();
}

class _RentalContractPageState
    extends ConsumerState<_RentalContractDetailScreenForActor> {
  RentalContract? _contract;
  bool _loading = true;
  bool _busy = false;
  String? _error;
  int _generation = 0;
  late final AccountRequestScope _scope;

  @override
  void initState() {
    super.initState();
    _scope = ref.read(accountRequestScopeProvider);
    Future.microtask(_load);
  }

  Future<void> _load() async {
    if (!mounted || !_scope.isCurrent) return;
    final generation = ++_generation;
    if (mounted && _scope.isCurrent) setState(() { _loading = true; _error = null; });
    try {
      final value = await ref
          .read(agreementRepositoryProvider)
          .contract(widget.contractId);
      if (!mounted || !_scope.isCurrent || generation != _generation) return;
      setState(() {
        _contract = value;
        _loading = false;
        _error = null;
      });
    } catch (error) {
      if (!mounted || !_scope.isCurrent || generation != _generation) return;
      setState(() {
        if (!isTransientApiFailure(error)) { _contract = null; }
        _loading = false;
        _error = friendlyApiError(error);
      });
    }
  }

  Future<void> _accept() async {
    if (!mounted || !_scope.isCurrent) return;
    final contract = _contract;
    if (contract == null || _busy || _loading || _error != null) return;
    setState(() => _busy = true);
    try {
      final updated = await ref
          .read(agreementRepositoryProvider)
          .acceptRentalContract(contract.id, contract.currentRevision.id);
      if (!mounted || !_scope.isCurrent) return;
      ref.read(agreementDataRevisionProvider.notifier).state++;
      setState(() => _contract = updated);
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: AppText(updated.isActive
              ? 'وافق الطرفان على نفس نسخة عقد الإيجار داخل التطبيق.'
              : 'تم تسجيل قبولك لهذه النسخة. بانتظار الطرف الآخر.'),
        ),
      );
    } catch (error) {
      if (mounted && _scope.isCurrent) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(friendlyApiError(error))),
        );
        await _load();
      }
    } finally {
      if (mounted && _scope.isCurrent) setState(() => _busy = false);
    }
  }

  Future<void> _revise() async {
    if (!mounted || !_scope.isCurrent) return;
    final contract = _contract;
    if (contract == null || _busy || _loading || _error != null) return;
    final terms = await showRentalContractTermsSheet(
      context, ref: ref,
      current: contract.currentRevision,
    );
    if (terms == null || !mounted || !_scope.isCurrent) return;
    setState(() => _busy = true);
    try {
      final updated = await ref
          .read(agreementRepositoryProvider)
          .reviseRentalContract(contract.id, terms);
      if (!mounted || !_scope.isCurrent) return;
      ref.read(agreementDataRevisionProvider.notifier).state++;
      setState(() => _contract = updated);
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: AppText(
            'تم إنشاء نسخة جديدة. يحتاج الطرفان إلى قبولها من جديد.',
          ),
        ),
      );
    } catch (error) {
      if (mounted && _scope.isCurrent) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(friendlyApiError(error))),
        );
      }
    } finally {
      if (mounted && _scope.isCurrent) setState(() => _busy = false);
    }
  }

  Future<void> _cancel() async {
    if (!mounted || !_scope.isCurrent) return;
    final contract = _contract;
    if (contract == null || _busy || _loading || _error != null) return;
    final reason = await _reasonDialog('إلغاء مسودة عقد الإيجار');
    if (reason == null || !mounted || !_scope.isCurrent) return;
    setState(() => _busy = true);
    try {
      final updated = await ref
          .read(agreementRepositoryProvider)
          .cancelRentalContract(contract.id, reason);
      if (!mounted || !_scope.isCurrent) return;
      ref.read(agreementDataRevisionProvider.notifier).state++;
      setState(() => _contract = updated);
    } catch (error) {
      if (mounted && _scope.isCurrent) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(friendlyApiError(error))),
        );
      }
    } finally {
      if (mounted && _scope.isCurrent) setState(() => _busy = false);
    }
  }

  Future<void> _terminate() async {
    if (!mounted || !_scope.isCurrent) return;
    final contract = _contract;
    if (contract == null || _busy || _loading || _error != null) return;
    final reason = await _reasonDialog('تسجيل انتهاء عقد الإيجار داخل التطبيق');
    if (reason == null || !mounted || !_scope.isCurrent) return;
    final confirmed = await showActorDialog<bool>(
      context: context, ref: ref,
      builder: (dialogContext) => AlertDialog(
        title: const AppText('تأكيد تسجيل الانتهاء'),
        content: const AppText(
          'سيتم حفظ انتهاء السجل داخل التطبيق مع السبب والتاريخ. لا يمثل هذا الإجراء بحد ذاته حكماً قانونياً أو توثيقاً حكومياً.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialogContext, false),
            child: const AppText('رجوع'),
          ),
          EbrokerFilledButton(
            onPressed: () => Navigator.pop(dialogContext, true),
            child: const AppText('تسجيل الانتهاء'),
          ),
        ],
      ),
    );
    if (confirmed != true || !mounted || !_scope.isCurrent) return;
    setState(() => _busy = true);
    try {
      final updated = await ref
          .read(agreementRepositoryProvider)
          .terminateRentalContract(contract.id, reason);
      if (!mounted || !_scope.isCurrent) return;
      ref.read(agreementDataRevisionProvider.notifier).state++;
      setState(() => _contract = updated);
    } catch (error) {
      if (mounted && _scope.isCurrent) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(friendlyApiError(error))),
        );
      }
    } finally {
      if (mounted && _scope.isCurrent) setState(() => _busy = false);
    }
  }

  Future<String?> _reasonDialog(String title) async {
    if (!mounted || !_scope.isCurrent) return null;
    final controller = TextEditingController();
    final result = await showActorDialog<String>(
      context: context, ref: ref,
      builder: (dialogContext) => AlertDialog(
        title: Text(title),
        content: TextField(
          controller: controller,
          minLines: 2,
          maxLines: 5,
          maxLength: 3000,
          decoration: const InputDecoration(label: AppText('السبب')),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialogContext),
            child: const AppText('رجوع'),
          ),
          EbrokerFilledButton(
            onPressed: () => Navigator.pop(dialogContext, controller.text.trim()),
            child: const AppText('تأكيد'),
          ),
        ],
      ),
    );
    controller.dispose();
    if (result == null || result.trim().length < 2) return null;
    return result.trim();
  }

  @override
  Widget build(BuildContext context) {
    return AppDirectionality(

      child: Scaffold(
        appBar: AppBar(
          title: const AppText('عقد الإيجار داخل التطبيق'),
          actions: [
            IconButton(
              onPressed: _busy || _loading ? null : _load,
              icon: const EbrokerIcon(Icons.refresh),
              tooltip: 'تحديث',
            ),
          ],
        ),
        body: _contract == null && _loading
            ? const AppLoadingState()
            : _contract == null
                ? AppErrorState(message: _error ?? 'هذا السجل غير متاح.', onRetry: _load)
                : _body(_contract!),
      ),
    );
  }

  Widget _body(RentalContract contract) {
    final revision = contract.currentRevision;
    return ListView(
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.all(16),
      children: [
        AppRefreshStatus(loading: _loading, error: _error, onRetry: _load),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(14),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  children: [
                    const EbrokerIcon(Icons.home_work_outlined),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Text(
                        contract.statusLabel,
                        style: const TextStyle(fontWeight: FontWeight.w600),
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 6),
                AppText('مرجع: ${contract.reference}', english: 'Repertory: ${contract.reference}'),
                const SizedBox(height: 8),
                const AppText(
                  'هذا سجل عقد إيجار داخل التطبيق فقط. لا يمثل توثيقاً حكومياً أو تسجيلاً رسمياً أو حكماً على الأثر القانوني، ولا يقدم استشارة قانونية.',
                ),
              ],
            ),
          ),
        ),
        const SizedBox(height: 12),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(14),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const AppText('العقار والأطراف',
                    style: TextStyle(fontWeight: FontWeight.w600)),
                const SizedBox(height: 8),
                _row('العقار', contract.propertyTitle),
                if (contract.propertyAddress != null)
                  _row('العنوان', contract.propertyAddress!),
                _row('المستأجر', contract.tenantName),
                _row('المعلن/المؤجر', contract.advertiserName),
              ],
            ),
          ),
        ),
        const SizedBox(height: 12),
        _termsCard(contract),
        const SizedBox(height: 12),
        _acceptanceCard(contract),
        if (contract.closureReason != null) ...[
          const SizedBox(height: 12),
          Card(
            child: Padding(
              padding: const EdgeInsets.all(14),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const AppText('سجل الإغلاق',
                      style: TextStyle(fontWeight: FontWeight.w600)),
                  const SizedBox(height: 6),
                  Text(contract.closureReason!),
                ],
              ),
            ),
          ),
        ],
        const SizedBox(height: 12),
        Wrap(
          spacing: 8,
          runSpacing: 8,
          children: [
            EbrokerOutlinedButton.icon(
              onPressed: () =>
                  context.push('/agreements/${contract.propertyAgreementId}'),
              icon: const EbrokerIcon(Icons.handshake_outlined),
              label: const AppText('الاتفاق'),
            ),
            EbrokerOutlinedButton.icon(
              onPressed: () =>
                  context.push('/messages/${contract.messageThreadId}'),
              icon: const EbrokerIcon(Icons.chat_bubble_outline),
              label: const AppText('المحادثة'),
            ),
            EbrokerOutlinedButton.icon(
              onPressed: () => context.push('/properties/${contract.propertyId}'),
              icon: const EbrokerIcon(Icons.home_outlined),
              label: const AppText('العقار'),
            ),
          ],
        ),
        if (contract.canAccept) ...[
          const SizedBox(height: 16),
          EbrokerFilledButton.icon(
            onPressed: _busy || _loading || _error != null ? null : _accept,
            icon: const EbrokerIcon(Icons.verified_outlined),
            label: AppText('أوافق على النسخة ${revision.revisionNumber}', english: 'I agree with the copy ${revision.revisionNumber}'),
          ),
        ],
        if (contract.canRevise) ...[
          const SizedBox(height: 8),
          EbrokerOutlinedButton.icon(
            onPressed: _busy || _loading || _error != null ? null : _revise,
            icon: const EbrokerIcon(Icons.edit_note_outlined),
            label: const AppText('اقتراح بنود جديدة'),
          ),
        ],
        if (contract.canCancel) ...[
          const SizedBox(height: 8),
          TextButton.icon(
            onPressed: _busy || _loading || _error != null ? null : _cancel,
            icon: const EbrokerIcon(Icons.cancel_outlined),
            label: const AppText('إلغاء مسودة العقد'),
          ),
        ],
        if (contract.canTerminate) ...[
          const SizedBox(height: 16),
          EbrokerOutlinedButton.icon(
            onPressed: _busy || _loading || _error != null ? null : _terminate,
            icon: const EbrokerIcon(Icons.event_busy_outlined),
            label: const AppText('تسجيل انتهاء العقد داخل التطبيق'),
          ),
        ],
        if (contract.revisions.isNotEmpty) ...[
          const SizedBox(height: 22),
          AppText('سجل النسخ', style: Theme.of(context).textTheme.titleMedium),
          const SizedBox(height: 8),
          ...contract.revisions.map(
            (item) => ListTile(
              contentPadding: EdgeInsets.zero,
              leading: CircleAvatar(child: Text('${item.revisionNumber}')),
              title: Text(moneyLabel(item.rentAmount, item.currency)),
              subtitle: AppText(
                'أنشأها ${item.createdByName}${item.createdAt == null ? '' : ' • ${_date(item.createdAt!)}'}',
              ),
            ),
          ),
        ],
      ],
    );
  }

  Widget _termsCard(RentalContract contract) {
    final r = contract.currentRevision;
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            AppText('النسخة الحالية ${r.revisionNumber}', english: 'Current version ${r.revisionNumber}',
                style: const TextStyle(fontWeight: FontWeight.w600)),
            const SizedBox(height: 10),
            _row('الإيجار', moneyLabel(r.rentAmount, r.currency)),
            _row('الدورية', r.cadenceLabel),
            _row('البداية', _date(r.startDate)),
            _row('النهاية', _date(r.endDate)),
            if (r.securityDepositAmount != null)
              _row('الضمان المسجل',
                  moneyLabel(r.securityDepositAmount!, r.currency)),
            if (r.paymentDueDay != null)
              _row('يوم الاستحقاق', '${r.paymentDueDay} من الشهر'),
            if (r.additionalTerms != null) ...[
              const Divider(),
              Text(r.additionalTerms!),
            ],
          ],
        ),
      ),
    );
  }

  Widget _acceptanceCard(RentalContract contract) {
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const AppText('قبول النسخة الحالية',
                style: TextStyle(fontWeight: FontWeight.w600)),
            const SizedBox(height: 8),
            _acceptance('المستأجر', contract.tenantAccepted),
            _acceptance('المعلن/المؤجر', contract.advertiserAccepted),
            if (!contract.isActive)
              const Padding(
                padding: EdgeInsets.only(top: 6),
                child: AppText(
                  'لا يصبح سجل العقد فعالاً داخل التطبيق إلا بعد قبول الطرفين لنفس النسخة.',
                ),
              ),
          ],
        ),
      ),
    );
  }

  Widget _acceptance(String label, bool accepted) => Row(
        children: [
          EbrokerIcon(
            accepted ? Icons.check_circle : Icons.radio_button_unchecked,
            size: 20,
          ),
          const SizedBox(width: 8),
          Expanded(child: AppText('$label: ${accepted ? 'وافق' : 'لم يوافق بعد'}')),
        ],
      );

  Widget _row(String label, String value) => Padding(
        padding: const EdgeInsets.only(bottom: 6),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            SizedBox(
              width: 120,
              child: Text(label,
                  style: const TextStyle(fontWeight: FontWeight.w700)),
            ),
            Expanded(child: Text(value)),
          ],
        ),
      );

  String _date(DateTime value) =>
      '${value.year}/${value.month.toString().padLeft(2, '0')}/${value.day.toString().padLeft(2, '0')}';
}
