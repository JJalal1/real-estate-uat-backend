import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../account/data/auth_controller.dart';
import '../data/support_repository.dart';
import '../domain/support_models.dart';

class SupportWorkLogScreen extends ConsumerWidget {
  const SupportWorkLogScreen({super.key});
  @override
  Widget build(BuildContext context, WidgetRef ref) => ActorScopedPage(title: 'سجل عمل الدعم',
    builder: (_) => const _SupportWorkLogBody());
}

class _SupportWorkLogBody extends ConsumerStatefulWidget {
  const _SupportWorkLogBody();
  @override
  ConsumerState<_SupportWorkLogBody> createState() =>
      _SupportWorkLogScreenState();
}

class _SupportWorkLogScreenState extends ConsumerState<_SupportWorkLogBody> {
  bool _loading = true;
  String? _error;
  int? _userId;
  List<SupportAgentItem> _agents = const [];
  List<SupportWorkLogItem> _rows = const [];

  @override
  void initState() {
    super.initState();
    Future.microtask(_load);
  }

  Future<void> _load() async {
    if (!mounted) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final current = ref.read(authControllerProvider).asData?.value;
      var agents = <SupportAgentItem>[];
      if (current?.isPlatformOwner == true ||
          current?.hasPermission('support.view_team_metrics') == true) {
        agents = await ref.read(supportRepositoryProvider).agents();
      }
      if (!mounted) return;
      final rows =
          await ref.read(supportRepositoryProvider).worklog(userId: _userId);
      if (!mounted) return;
      setState(() {
        _agents = agents;
        _rows = rows;
        _loading = false;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _loading = false;
        _error = friendlyApiError(e);
        if (!isTransientApiFailure(e)) { _rows = const []; _agents = const []; }
      });
    }
  }

  @override
  Widget build(BuildContext context) => AppDirectionality(

        child: Scaffold(
          appBar: AppBar(title: const AppText('سجل عمل الدعم'), actions: [
            IconButton(
                onPressed: _loading ? null : _load,
                icon: const EbrokerIcon(Icons.refresh))
          ]),
          body: Column(children: [
            if (_agents.isNotEmpty)
              Padding(
                  padding: const EdgeInsets.all(12),
                  child: DropdownButtonFormField<int?>(
                    value: _userId,
                    decoration: (const InputDecoration(labelText: 'الموظف')).localized(context),
                    items: [
                      const DropdownMenuItem<int?>(
                          value: null, child: AppText('سجلي أنا')),
                      ..._agents.map((a) => DropdownMenuItem<int?>(
                          value: a.id,
                          child: Text('${a.name} (${a.activeCases} ${context.uiText('نشطة')})')))
                    ],
                    onChanged: (value) {
                      setState(() => _userId = value);
                      _load();
                    },
                  )),
            if (_rows.isNotEmpty && (_loading || _error != null))
              AppRefreshStatus(loading: _loading, error: _error, onRetry: _load),
            Expanded(
                child: _loading && _rows.isEmpty ? const AppLoadingState()
                    : _error != null && _rows.isEmpty ? AppErrorState(message: _error!, onRetry: _load)
                    : _rows.isEmpty
                    ? const AppEmptyState(title: 'لا توجد إجراءات', message: 'لا توجد إجراءات في الفترة المحددة.')
                    : ListView.separated(
                        padding: const EdgeInsets.all(12),
                        itemCount: _rows.length,
                        separatorBuilder: (_, __) => const SizedBox(height: 8),
                        itemBuilder: (_, i) {
                          final row = _rows[i];
                          return Card(
                              child: ListTile(
                            leading: const EbrokerIcon(Icons.history),
                            title: Text(_label(row.action),
                                style: const TextStyle(
                                    fontWeight: FontWeight.w700)),
                            subtitle: Text([
                              if (row.actorName != null) row.actorName!,
                              if (row.subjectType != null)
                                '${row.subjectType} #${row.subjectId ?? '-'}',
                              if (row.createdAt != null)
                                row.createdAt!.toLocal().toString()
                            ].join('\n')),
                          ));
                        },
                      )),
          ]),
        ),
      );

  String _label(String action) {
    const labels = {
      'support.case_started': 'بدء معالجة حالة',
      'support.reply_added': 'رد على حالة دعم',
      'support.internal_note_added': 'إضافة ملاحظة داخلية',
      'support.status_changed': 'تغيير حالة',
      'support.case_assigned': 'إسناد حالة',
      'support.case_reopened': 'إعادة فتح حالة',
      'conversations.private_content_opened': 'فتح محتوى محادثة مبلّغ عنها',
    };
    return labels[action] ?? action;
  }
}
