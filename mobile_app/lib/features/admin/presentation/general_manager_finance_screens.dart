import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/formatters/money.dart';
import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../financial/data/financial_repository.dart';
import '../../financial/domain/financial_models.dart';
import '../../properties/domain/property_field_options.dart';
import '../../regions/data/region_repository.dart';
import '../../regions/domain/region_models.dart';
import '../../regions/presentation/governorate_picker.dart';

part 'general_manager_finance_workspace.dart';
part 'general_manager_finance_payment_methods.dart';
part 'general_manager_finance_details.dart';

class ReceivableFollowUpScreen extends ConsumerStatefulWidget {
  const ReceivableFollowUpScreen({
    required this.receivableId,
    this.startAssignment = false,
    super.key,
  });

  final int receivableId;
  final bool startAssignment;

  @override
  ConsumerState<ReceivableFollowUpScreen> createState() =>
      _ReceivableFollowUpScreenState();
}

class _ReceivableFollowUpScreenState
    extends ConsumerState<ReceivableFollowUpScreen> {
  Map<String, dynamic>? _details;
  late final AccountRequestScope _scope;
  String? _error;
  bool _loading = true;
  bool _working = false;
  bool _assignmentPromptShown = false;

  @override
  void initState() {
    super.initState();
    _scope = ref.read(accountRequestScopeProvider);
    Future.microtask(_load);
  }

  Future<void> _load() async {
    if (!mounted || !_scope.isCurrent) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final details = await ref
          .read(financialRepositoryProvider)
          .adminReceivableFollowUp(widget.receivableId);
      if (!mounted || !_scope.isCurrent) return;
      setState(() {
        _details = details;
        _loading = false;
      });
      if (widget.startAssignment && !_assignmentPromptShown) {
        _assignmentPromptShown = true;
        if (details['can_assign'] == true) {
          WidgetsBinding.instance.addPostFrameCallback((_) {
            if (mounted &&
                _scope.isCurrent &&
                ModalRoute.of(context)?.isCurrent == true) {
              _assign();
            }
          });
        }
      }
    } catch (error) {
      if (!mounted || !_scope.isCurrent) return;
      setState(() {
        _details = null;
        _loading = false;
        _error = friendlyApiError(error);
      });
    }
  }

  Future<void> _assign() async {
    if (_working || !_scope.isCurrent) return;
    final candidates =
        (_details?['candidates'] as List? ?? const []).whereType<Map>();
    final repository = ref.read(financialRepositoryProvider);
    setState(() => _working = true);
    try {
      final employeeId = await showActorDialog<int>(
        context: context,
        ref: ref,
        builder: (dialog) => SimpleDialog(
          title: const AppText('إسناد المتابعة'),
          children: [
            for (final employee in candidates)
              SimpleDialogOption(
                onPressed: () => Navigator.pop(dialog, employee['id'] as int),
                child: Text(employee['name'].toString()),
              ),
          ],
        ),
      );
      if (employeeId == null || !mounted || !_scope.isCurrent) return;
      final details = await repository.assignReceivableFollowUp(
          widget.receivableId, employeeId);
      if (!mounted || !_scope.isCurrent) return;
      setState(() => _details = details);
    } catch (error) {
      if (!mounted || !_scope.isCurrent) return;
      _showError(error);
      await _load();
    } finally {
      if (mounted) setState(() => _working = false);
    }
  }

  Future<void> _messageEmployee(int taskId) async {
    if (_working || !_scope.isCurrent) return;
    setState(() => _working = true);
    try {
      final threadId = await ref
          .read(financialRepositoryProvider)
          .openReceivableFollowUpConversation(widget.receivableId);
      if (!mounted || !_scope.isCurrent) return;
      await context.push<void>('/support/internal/$threadId?task=$taskId');
    } catch (error) {
      if (!mounted || !_scope.isCurrent) return;
      _showError(error);
      await _load();
    } finally {
      if (mounted) setState(() => _working = false);
    }
  }

  void _showError(Object error) {
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(friendlyApiError(error))));
  }

  @override
  Widget build(BuildContext context) {
    ref.watch(accountRequestScopeProvider);
    return _FinanceScaffold(
      title: 'متابعة المستحق',
      body: _scope.isCurrent
          ? _body()
          : const Center(child: AppText('أعد فتح الصفحة من حسابك الحالي.')),
    );
  }

  Widget _body() {
    if (_loading) return const Center(child: CircularProgressIndicator());
    if (_error case final error?) {
      return _FinanceError(message: error, retry: _load);
    }
    final details = _details;
    if (details == null) return const SizedBox.shrink();
    final taskId = details['task_id'];
    return RefreshIndicator(
      onRefresh: _working ? () async {} : _load,
      child: _FinanceList(
        children: [
          _FinanceCard(
              child: _FinanceLink(
            icon: Icons.assignment_outlined,
            title: _financeText(details['property_title']) ??
                _financeText(details['reference']) ??
                'مستحق المنصة',
            subtitle:
                _financeJoin([details['debtor_name'], _debtorLabel(details)]),
          )),
          _FinanceCard(
              child: Column(children: [
            _FinanceValue('إجمالي المستحق', _amount(details, 'amount_total')),
            const _FinanceDivider(),
            _FinanceValue('المقبوض المؤكّد', _amount(details, 'amount_paid')),
            const _FinanceDivider(),
            _FinanceValue(
                'المبلغ المتبقي', _amount(details, 'remaining_amount'),
                emphasis: true, prominent: true),
          ])),
          if (details['awaiting_review'] == true)
            const _FinanceCard(
                child: _FinanceLink(
              icon: Icons.hourglass_empty_outlined,
              title: 'دفعة بانتظار الاعتماد',
            ))
          else if (details['status'] == 'paid')
            const _FinanceCard(
                child: _FinanceLink(
              icon: Icons.check_circle_outline,
              title: 'مسدّد بالكامل',
            )),
          _FinanceFields({
            'مسؤول المتابعة':
                _financeText(details['assignee_name']) ?? 'بلا مسؤول',
            'مهمة المتابعة': taskId == null ? null : '#$taskId',
            'تاريخ الاستحقاق': _financeFullDate(context, details['due_at']),
          }),
          if (_working) const LinearProgressIndicator(),
          if (details['can_assign'] == true)
            EbrokerFilledButton.icon(
              onPressed: _working ? null : _assign,
              icon: const EbrokerIcon(Icons.assignment_ind_outlined),
              label: const AppText('إسناد لموظف'),
            )
          else if (details['can_message'] == true && taskId is int)
            EbrokerFilledButton.icon(
              onPressed: _working ? null : () => _messageEmployee(taskId),
              icon: const EbrokerIcon(Icons.chat_bubble_outline),
              label: const AppText('مراسلة المسؤول'),
            )
          else if (details['assignment_unavailable'] == true)
            const ListTile(title: AppText('لا يوجد موظف مخوّل متاح للإسناد.')),
        ],
      ),
    );
  }

  String _amount(Map<String, dynamic> details, String field) {
    return _financeMoney(details[field], details['currency']);
  }
}

class _FinanceError extends StatelessWidget {
  const _FinanceError({required this.message, required this.retry});
  final String message;
  final VoidCallback retry;

  @override
  Widget build(BuildContext context) => Center(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            Text(message, textAlign: TextAlign.center),
            const SizedBox(height: 12),
            EbrokerFilledButton.icon(
                onPressed: retry,
                icon: const EbrokerIcon(Icons.refresh),
                label: const AppText('إعادة المحاولة')),
          ]),
        ),
      );
}
