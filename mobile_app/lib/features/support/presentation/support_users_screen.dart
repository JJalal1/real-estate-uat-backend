import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../account/data/access_control_repository.dart';
import '../../account/domain/access_models.dart';
import '../data/support_repository.dart';
import '../domain/support_models.dart';

import 'support_customer_chat_screen.dart';

class SupportUsersScreen extends ConsumerWidget {
  const SupportUsersScreen({super.key});
  @override
  Widget build(BuildContext context, WidgetRef ref) => ActorScopedPage(title: 'المستخدمون - الدعم',
    builder: (_) => const _SupportUsersBody());
}

class _SupportUsersBody extends ConsumerStatefulWidget {
  const _SupportUsersBody();
  @override
  ConsumerState<_SupportUsersBody> createState() => _SupportUsersScreenState();
}

class _SupportUsersScreenState extends ConsumerState<_SupportUsersBody> {
  final _search = TextEditingController();
  bool _loading = false;
  String? _error;
  List<AccessUserSummary> _users = const [];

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
      final rows = await ref
          .read(accessControlRepositoryProvider)
          .users(search: _search.text);
      if (!mounted) {
        return;
      }
      setState(() {
        _users = rows;
        _loading = false;
      });
    } catch (e) {
      if (!mounted) {
        return;
      }
      setState(() {
        _loading = false;
        _error = friendlyApiError(e);
        if (!isTransientApiFailure(e)) _users = const [];
      });
    }
  }

  Future<void> _open(AccessUserSummary user) async {
    try {
      final data =
          await ref.read(supportRepositoryProvider).userContext(user.id);
      if (!mounted) {
        return;
      }
      final caseId = await showActorDialog<int>(
        context: context, ref: ref,
        builder: (_) => _UserContextDialog(contextData: data),
      );
      if (mounted && caseId != null) {
        await Navigator.of(context).push(MaterialPageRoute<void>(
          builder: (_) => SupportCustomerChatScreen(caseId: caseId),
        ));
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(friendlyApiError(e))),
        );
      }
    }
  }

  @override
  Widget build(BuildContext context) => AppDirectionality(

        child: Scaffold(
          appBar: AppBar(title: const AppText('المستخدمون - الدعم')),
          body: Column(children: [
            Padding(
                padding: const EdgeInsets.all(12),
                child: TextField(
                  controller: _search,
                  textInputAction: TextInputAction.search,
                  onSubmitted: (_) => _load(),
                  decoration: (InputDecoration(
                      labelText: 'بحث بالاسم أو الهاتف أو البريد',
                      prefixIcon: const EbrokerIcon(Icons.search),
                      suffixIcon: IconButton(
                          onPressed: _load,
                          icon: const EbrokerIcon(Icons.arrow_forward)))).localized(context),
                )),
            if (_users.isNotEmpty && (_loading || _error != null))
              AppRefreshStatus(loading: _loading, error: _error, onRetry: _load),
            Expanded(
                child: _loading && _users.isEmpty ? const AppLoadingState()
                    : _error != null && _users.isEmpty ? AppErrorState(message: _error!, onRetry: _load)
                    : _users.isEmpty
                    ? const AppEmptyState(title: 'لا توجد نتائج', message: 'جرّب اسمًا أو رقمًا آخر.')
                    : ListView.builder(
                        padding: const EdgeInsets.fromLTRB(12, 0, 12, 20),
                        itemCount: _users.length,
                        itemBuilder: (_, i) {
                          final user = _users[i];
                          return Card(
                              child: ListTile(
                            leading: const CircleAvatar(
                                child: EbrokerIcon(Icons.person_outline)),
                            title: Text(user.name,
                                style: const TextStyle(
                                    fontWeight: FontWeight.w700)),
                            subtitle: AppText([
                              if (user.phone != null) user.phone!,
                              user.email,
                              'الحالة: ${user.accountStatus}'
                            ].join('\n')),
                            trailing: const EbrokerIcon(Icons.chevron_left),
                            onTap: () => _open(user),
                          ));
                        },
                      )),
          ]),
        ),
      );

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }
}

class _UserContextDialog extends StatelessWidget {
  const _UserContextDialog({required this.contextData});
  final SupportUserContext contextData;
  @override
  Widget build(BuildContext context) {
    final user = contextData.user;
    return AlertDialog(
      title: Text(user['name']?.toString() ?? context.uiText('المستخدم')),
      content: SizedBox(
          width: 600,
          child: SingleChildScrollView(
              child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                AppText('الهاتف: ${user['phone'] ?? '-'}'),
                AppText('البريد: ${user['email'] ?? '-'}'),
                AppText('الحالة: ${user['account_status'] ?? '-'}'),
                AppText('نوع الحساب: ${user['account_type'] ?? '-'}'),
                if (user['has_outstanding_dues'] == true)
                  const AppText('على الحساب مستحقات للمنصة'),
                const Divider(height: 24),
                AppText(
                    'محادثات دعم: ${contextData.counts['tickets'] ?? 0} • مفتوحة: ${contextData.counts['open'] ?? 0}',
                    style: const TextStyle(fontWeight: FontWeight.w700)),
                const SizedBox(height: 8),
                if (contextData.cases.isNotEmpty)
                  const AppText(
                    'اختر محادثة الدعم للاطلاع على تفاصيلها.',
                  ),
                ...contextData.cases.map((item) => ListTile(
                    contentPadding: EdgeInsets.zero,
                    title: Text(item.subject),
                    subtitle: Text('${item.reference} • ${item.status}'),
                    trailing: const EbrokerIcon(Icons.chevron_left),
                    onTap: () => Navigator.pop(context, item.id))),
              ]))),
      actions: [
        EbrokerFilledButton(
            onPressed: () => Navigator.pop(context), child: const AppText('إغلاق'))
      ],
    );
  }
}
