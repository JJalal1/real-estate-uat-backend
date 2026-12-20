import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/access_control_repository.dart';
import '../../account/data/auth_controller.dart';
import '../../account/domain/access_models.dart';
import '../../account/domain/auth_user.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../data/manager_administration_repository.dart';
import 'manager_administration_widgets.dart';
import 'manager_restrictions_screen.dart';

final _accounts = FutureProvider.autoDispose.family<
    AdministrationPage<AccessUserSummary>, (String, String, String, int)>(
  (ref, filter) => ref.watch(managerAdministrationRepositoryProvider).accounts(
        search: filter.$1,
        type: filter.$2.isEmpty ? null : filter.$2,
        status: filter.$3.isEmpty ? null : filter.$3,
        page: filter.$4,
      ),
);

final _account = FutureProvider.autoDispose.family<AccessUserSummary?, int>(
  (ref, id) async {
    final result = await ref
        .watch(managerAdministrationRepositoryProvider)
        .accounts(userId: id);
    return result.items.where((user) => user.id == id).firstOrNull;
  },
);

final _catalog = FutureProvider.autoDispose(
  (ref) => ref.watch(accessControlRepositoryProvider).catalog(),
);

class GeneralManagerAccountsScreen extends StatelessWidget {
  const GeneralManagerAccountsScreen({super.key});

  @override
  Widget build(BuildContext context) => ActorBoundPage(
        title: 'الحسابات والأدوار',
        builder: (_) => const _AccountsBody(),
      );
}

class _AccountsBody extends ConsumerStatefulWidget {
  const _AccountsBody();

  @override
  ConsumerState<_AccountsBody> createState() => _AccountsBodyState();
}

class _AccountsBodyState extends ConsumerState<_AccountsBody> {
  final _search = TextEditingController();
  var _query = '';
  var _type = '';
  var _status = '';
  var _page = 1;

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  Future<void> _openAccount(AccessUserSummary account) async {
    final actor = ref.read(authControllerProvider).asData?.value;
    if (actor == null) return;
    final scope = ref.read(accountRequestScopeProvider);
    await Navigator.of(context).push<void>(MaterialPageRoute(
      builder: (_) => ActorBoundPage(
        title: 'إدارة الحساب',
        actorId: actor.id,
        requestScope: scope,
        builder: (_) => _ManageAccount(account.id),
      ),
    ));
    if (mounted) ref.invalidate(_accounts);
  }

  @override
  Widget build(BuildContext context) {
    final filter = (_query, _type, _status, _page);
    final result = ref.watch(_accounts(filter));
    return AppDirectionality(

      child: Scaffold(
        backgroundColor: administrationBackground(context),
        appBar: AppAppBar(
          title: 'الحسابات والأدوار',
          centerTitle: true,
          leading: administrationBackButton(context),
        ),
        body: Column(
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 14, 16, 10),
              child: Column(
                children: [
                  AdministrationSearch(
                    controller: _search,
                    hint: 'ابحث بالاسم أو الهاتف أو البريد',
                    onSearch: () => setState(() {
                      _query = _search.text.trim();
                      _page = 1;
                    }),
                  ),
                  const SizedBox(height: 10),
                  Row(
                    children: [
                      Expanded(
                          child: AdministrationFilter(
                        value: _type,
                        options: const {
                          '': 'نوع الحساب',
                          'user': 'مستخدم',
                          'broker': 'دلال',
                          'office': 'مكتب عقاري',
                          'owner': 'مالك عقار',
                          'staff': 'الإداريون وموظفو الدعم',
                        },
                        onChanged: (value) => setState(() {
                          _type = value;
                          _page = 1;
                        }),
                      )),
                      const SizedBox(width: 10),
                      Expanded(
                          child: AdministrationFilter(
                        value: _status,
                        options: const {
                          '': 'الحالة',
                          ...administrationAccountStatuses
                        },
                        onChanged: (value) => setState(() {
                          _status = value;
                          _page = 1;
                        }),
                      )),
                    ],
                  ),
                ],
              ),
            ),
            Expanded(
                child: result.when(
              loading: () => const Center(child: CircularProgressIndicator()),
              error: (error, _) => AppErrorState(
                message: friendlyApiError(error),
                onRetry: () => ref.invalidate(_accounts(filter)),
              ),
              data: (data) => data.items.isEmpty && _page == 1
                  ? const AppEmptyState(
                      title: 'لا توجد حسابات مطابقة',
                      message: 'يمكنك تعديل البحث أو اختيار فلتر آخر.',
                      icon: Icons.people_outline,
                    )
                  : RefreshIndicator(
                      onRefresh: () async {
                        ref.invalidate(_accounts(filter));
                        await ref.read(_accounts(filter).future).then<void>(
                            (_) {},
                            onError: (Object _, StackTrace __) {});
                      },
                      child: ListView(
                        physics: const AlwaysScrollableScrollPhysics(),
                        padding: const EdgeInsets.fromLTRB(16, 0, 16, 24),
                        children: [
                          if (data.items.isNotEmpty)
                            AdministrationCard(
                                child: Column(
                              children: [
                                for (final (index, account)
                                    in data.items.indexed) ...[
                                  if (index > 0)
                                    const Divider(
                                        height: 1, indent: 11, endIndent: 11),
                                  _AccountIdentity(account,
                                      onTap: () => _openAccount(account)),
                                ],
                              ],
                            )),
                          AdministrationPagination(
                            page: _page,
                            hasNext: data.hasNext,
                            onChanged: (page) => setState(() => _page = page),
                          ),
                        ],
                      ),
                    ),
            )),
          ],
        ),
      ),
    );
  }
}

class _ManageAccount extends ConsumerStatefulWidget {
  const _ManageAccount(this.userId);

  final int userId;

  @override
  ConsumerState<_ManageAccount> createState() => _ManageAccountState();
}

class _ManageAccountState extends ConsumerState<_ManageAccount> {
  var _saving = false;

  @override
  Widget build(BuildContext context) {
    final provider = _account(widget.userId);
    final loaded = ref.watch(provider);
    return AppDirectionality(

      child: Scaffold(
        backgroundColor: administrationBackground(context),
        appBar: AppAppBar(
          title: 'إدارة الحساب',
          centerTitle: true,
          leading: administrationBackButton(context),
        ),
        body: loaded.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => AppErrorState(
            message: friendlyApiError(error),
            onRetry: () => ref.invalidate(provider),
          ),
          data: (user) => user == null
              ? const AppEmptyState(
                  title: 'الحساب غير متاح',
                  message: 'قد يكون الحساب حُذف مؤخرًا.',
                  icon: Icons.person_off_outlined,
                )
              : _details(user, isRefreshing: loaded.isLoading),
        ),
      ),
    );
  }

  Widget _details(AccessUserSummary user, {required bool isRefreshing}) {
    final actor = ref.watch(authControllerProvider).asData?.value;
    final catalog = ref.watch(_catalog).valueOrNull;
    final canEdit = !_saving && !isRefreshing;
    final roles = user.roles
        .where((key) => key != 'registered_user' && key != 'broker')
        .map((key) =>
            administrationRoleLabel(key) ??
            catalog?.roles.where((role) => role.key == key).firstOrNull?.nameAr)
        .whereType<String>()
        .join('، ');
    final labels = MaterialLocalizations.of(context);
    return ListView(
      padding: const EdgeInsets.fromLTRB(16, 14, 16, 24),
      children: [
        if (_saving || isRefreshing) const LinearProgressIndicator(),
        AdministrationCard(child: _AccountIdentity(user)),
        const SizedBox(height: 16),
        AdministrationCard(
          child: Column(
            children: [
              _detailTile(
                icon: Icons.admin_panel_settings_outlined,
                title: 'الدور الإداري',
                subtitle: roles.isEmpty ? 'بدون دور إداري' : roles,
                onTap: canEdit &&
                        actor != null &&
                        actor.hasPermission('users.manage_roles') &&
                        (!user.isPlatformOwner || actor.isPlatformOwner)
                    ? () => _editRoles(user, actor)
                    : null,
              ),
              const Divider(height: 1, indent: 14, endIndent: 14),
              _detailTile(
                icon: Icons.key_outlined,
                title: 'الصلاحيات المباشرة',
                subtitle: user.permissionOverrides.isEmpty
                    ? 'حسب الدور'
                    : '${labels.formatDecimal(user.permissionOverrides.length)} صلاحيات مباشرة',
                onTap: canEdit &&
                        !user.isPlatformOwner &&
                        actor?.hasPermission('users.manage_permissions') == true
                    ? () => _editPermissions(user)
                    : null,
              ),
              const Divider(height: 1, indent: 14, endIndent: 14),
              _detailTile(
                icon: Icons.tune,
                title: 'حالة الحساب والقيود',
                onTap: canEdit ? () => _openRestrictions(user) : null,
              ),
            ],
          ),
        ),
        const SizedBox(height: 16),
        AdministrationCard(
          child: _detailTile(
            icon: Icons.contact_phone_outlined,
            title: 'بيانات التواصل',
            onTap: () => _contact(user),
          ),
        ),
      ],
    );
  }

  Widget _detailTile({
    required IconData icon,
    required String title,
    String? subtitle,
    VoidCallback? onTap,
  }) =>
      ListTile(
        contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 4),
        leading:
            Icon(icon, color: Theme.of(context).colorScheme.primary, size: 27),
        title: Text(title, style: Theme.of(context).textTheme.titleSmall),
        subtitle: subtitle == null
            ? null
            : Text(subtitle,
                style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                      color: Theme.of(context).colorScheme.onSurfaceVariant,
                    )),
        trailing: onTap == null
            ? null
            : const Icon(Icons.chevron_left, textDirection: TextDirection.ltr),
        onTap: onTap,
      );

  Future<void> _openRestrictions(AccessUserSummary user) async {
    final actor = ref.read(authControllerProvider).asData?.value;
    if (actor == null) return;
    final scope = ref.read(accountRequestScopeProvider);
    await Navigator.of(context).push<void>(MaterialPageRoute(
      builder: (_) => ActorBoundPage(
        title: 'حالة الحساب والقيود',
        actorId: actor.id,
        requestScope: scope,
        builder: (_) => ManagerAccountRestrictionsScreen(user: user),
      ),
    ));
    if (mounted) ref.invalidate(_account(user.id));
  }

  Future<void> _contact(AccessUserSummary user) => showActorDialog<void>(
        context: context,
        ref: ref,
        builder: (dialog) => AlertDialog(
          title: const AppText('بيانات التواصل'),
          content: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              const AppText('الهاتف'),
              SelectableText(
                  user.phone?.trim().isNotEmpty == true
                      ? user.phone!
                      : 'غير مسجل',
                  textDirection: TextDirection.ltr),
              const SizedBox(height: 12),
              const AppText('البريد الإلكتروني'),
              SelectableText(user.email.isNotEmpty ? user.email : 'غير مسجل',
                  textDirection: TextDirection.ltr),
            ],
          ),
          actions: [
            TextButton(
                onPressed: () => Navigator.pop(dialog),
                child: const AppText('إغلاق'))
          ],
        ),
      );

  Future<void> _editRoles(AccessUserSummary user, AuthUser actor) async {
    final catalog = await _loadCatalog();
    if (!mounted || catalog == null) return;
    final selected = user.roles.toSet();
    final accepted = await showActorDialog<bool>(
      context: context,
      ref: ref,
      builder: (_) => StatefulBuilder(
          builder: (dialog, setLocal) => AlertDialog(
                title: const AppText('الدور الإداري'),
                content: SizedBox(
                  width: 360,
                  child: ListView(
                    shrinkWrap: true,
                    children: [
                      for (final role in catalog.roles)
                        CheckboxListTile(
                          title: Text(
                              administrationRoleLabel(role.key) ?? role.nameAr),
                          value: selected.contains(role.key),
                          onChanged: role.key == 'registered_user' ||
                                  (role.key == 'super_admin' &&
                                      (!actor.isPlatformOwner ||
                                          user.isPlatformOwner))
                              ? null
                              : (value) => setLocal(() {
                                    if (value == true) {
                                      selected.add(role.key);
                                    } else {
                                      selected.remove(role.key);
                                    }
                                  }),
                        ),
                    ],
                  ),
                ),
                actions: _editActions(dialog),
              )),
    );
    if (accepted != true || !mounted) return;
    if (selected.length == user.roles.length &&
        selected.containsAll(user.roles)) {
      return;
    }
    await _mutate(
        user.id, (repo) => repo.updateRoles(user.id, selected.toList()));
  }

  Future<void> _editPermissions(AccessUserSummary user) async {
    final catalog = await _loadCatalog();
    if (!mounted || catalog == null) return;
    final original = {
      for (final item in user.permissionOverrides)
        item.permissionKey: item.effect
    };
    final effects = Map<String, String>.of(original);
    final accepted = await showActorDialog<bool>(
      context: context,
      ref: ref,
      builder: (_) => StatefulBuilder(
          builder: (dialog, setLocal) => AlertDialog(
                title: const AppText('الصلاحيات المباشرة'),
                content: SizedBox(
                  width: 390,
                  height: 440,
                  child: ListView(
                    children: [
                      for (final permission in catalog.permissions)
                        Padding(
                          padding: const EdgeInsets.symmetric(vertical: 6),
                          child: AdministrationFilter(
                            value: effects[permission.key] ?? 'inherit',
                            icon: Icons.key_outlined,
                            options: {
                              'inherit': '${permission.nameAr} · حسب الدور',
                              'allow': '${permission.nameAr} · سماح مباشر',
                              'deny': '${permission.nameAr} · منع مباشر',
                            },
                            onChanged: (value) => setLocal(() {
                              if (value == 'inherit') {
                                effects.remove(permission.key);
                              } else {
                                effects[permission.key] = value;
                              }
                            }),
                          ),
                        ),
                    ],
                  ),
                ),
                actions: _editActions(dialog),
              )),
    );
    if (accepted != true || !mounted) return;
    if (effects.length == original.length &&
        effects.entries.every((entry) => original[entry.key] == entry.value)) {
      return;
    }
    await _mutate(
        user.id, (repo) => repo.updatePermissionOverrides(user.id, effects));
  }

  List<Widget> _editActions(BuildContext dialog) => [
        TextButton(
            onPressed: () => Navigator.pop(dialog, false),
            child: const AppText('إلغاء')),
        FilledButton(
            onPressed: () => Navigator.pop(dialog, true),
            child: const AppText('حفظ')),
      ];

  Future<AccessCatalog?> _loadCatalog() async {
    try {
      if (ref.read(_catalog).hasError) ref.invalidate(_catalog);
      return await ref.read(_catalog.future);
    } catch (error) {
      if (mounted) _notify(friendlyApiError(error));
      return null;
    }
  }

  Future<void> _mutate(
      int userId, Future<void> Function(AccessControlRepository) save) async {
    if (_saving) return;
    final scope = ref.read(accountRequestScopeProvider);
    final actor = ref.read(authControllerProvider).asData?.value;
    setState(() => _saving = true);
    try {
      await save(ref.read(accessControlRepositoryProvider));
      if (!mounted || !scope.isCurrent) return;
      ref.invalidate(_account(userId));
      _notify('تم حفظ التغيير وتسجيله.');
      if (actor?.id == userId) {
        await ref.read(authControllerProvider.notifier).refresh();
      }
    } catch (error) {
      if (mounted && scope.isCurrent) _notify(friendlyApiError(error));
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  void _notify(String message) => ScaffoldMessenger.of(context)
      .showSnackBar(SnackBar(content: Text(message)));
}

class _AccountIdentity extends StatelessWidget {
  const _AccountIdentity(this.account, {this.onTap});

  final AccessUserSummary account;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final accountStatus =
        account.effectiveAccountStatus ?? account.accountStatus;
    final status = AdministrationBadge(
      administrationStatusLabel(accountStatus),
      tone: switch (accountStatus) {
        'active' => 'success',
        'pending_verification' || 'suspended' => 'warning',
        'banned' => 'error',
        _ => null,
      },
    );
    final label = account.isPlatformOwner
        ? 'المدير العام'
        : account.roles
                .where((key) => key != 'broker' && key != 'registered_user')
                .map(administrationRoleLabel)
                .whereType<String>()
                .firstOrNull ??
            switch (account.accountCategory ?? account.verificationType) {
              'owner' => 'مالك عقار',
              'broker' =>
                account.verificationStatus == 'approved' ? 'دلال موثق' : 'دلال',
              'office' => 'مكتب عقاري',
              _ => account.accountType == 'broker' ? 'دلال' : 'مستخدم',
            };
    final icon = account.isPlatformOwner
        ? Icons.admin_panel_settings_outlined
        : Icons.person_outline;
    if (onTap == null) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 16),
          child: Column(
            children: [
              AdministrationIcon(icon, size: 60),
              const SizedBox(height: 7),
              Text(account.name,
                  textAlign: TextAlign.center,
                  style: Theme.of(context).textTheme.headlineSmall),
              const SizedBox(height: 8),
              status,
            ],
          ),
        ),
      );
    }
    return InkWell(
      onTap: onTap,
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
        child: Row(
          children: [
            Icon(icon, size: 27, color: Theme.of(context).colorScheme.primary),
            const SizedBox(width: 10),
            Expanded(
                flex: 2,
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(account.name,
                        style: Theme.of(context).textTheme.titleMedium),
                    Text(label, style: Theme.of(context).textTheme.bodySmall),
                  ],
                )),
            const SizedBox(width: 6),
            Expanded(
                child: Align(
                    alignment: AlignmentDirectional.centerEnd, child: status)),
            const SizedBox(width: 4),
            const Icon(Icons.chevron_left,
                size: 20, textDirection: TextDirection.ltr),
          ],
        ),
      ),
    );
  }
}
