import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'actor_scoped_page.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../data/access_control_repository.dart';
import '../data/auth_controller.dart';
import '../domain/access_models.dart';
import '../domain/auth_user.dart';

class AccessControlScreen extends ConsumerWidget {
  const AccessControlScreen({super.key});
  @override
  Widget build(BuildContext context, WidgetRef ref) => ActorBoundPage(
    title: 'إدارة الوصول', builder: (_) => const _AccessControlScreenBody());
}
class _AccessControlScreenBody extends ConsumerStatefulWidget {
  const _AccessControlScreenBody();
  @override
  ConsumerState<_AccessControlScreenBody> createState() => _AccessControlScreenState();
}

class _AccessControlScreenState extends ConsumerState<_AccessControlScreenBody> {
  final _searchController = TextEditingController();
  AccessCatalog? _catalog;
  List<AccessUserSummary> _users = const [];
  List<AuditEntry> _audit = const [];
  bool _loading = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    Future.microtask(_load);
  }

  Future<void> _load() async {
    if (!mounted) {
      return;
    }
    setState(() {
      _loading = true;
      _error = null;
    });
    final current = ref.read(authControllerProvider).asData?.value;
    if (current == null || !current.canAccessAdminPanel) {
      setState(() {
        _loading = false;
        _error = 'ليس لديك صلاحية لفتح لوحة الإدارة.';
      });
      return;
    }
    try {
      final repo = ref.read(accessControlRepositoryProvider);
      final catalog = current.hasPermission('users.view')
          ? await repo.catalog()
          : const AccessCatalog(roles: [], permissions: []);
      final users = current.hasPermission('users.view')
          ? await repo.users(search: _searchController.text)
          : <AccessUserSummary>[];
      final audit = current.hasPermission('audit.view')
          ? await repo.auditLogs()
          : <AuditEntry>[];
      if (!mounted) {
        return;
      }
      setState(() {
        _catalog = catalog;
        _users = users;
        _audit = audit;
        _loading = false;
      });
    } catch (error) {
      if (!mounted) {
        return;
      }
      setState(() {
        _loading = false;
        _error = friendlyApiError(error);
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final current = ref.watch(authControllerProvider).asData?.value;
    return AppDirectionality(

      child: Scaffold(
        appBar: AppBar(
          title: const AppText('الأدوار والصلاحيات'),
          actions: [
            IconButton(
                onPressed: _loading ? null : _load,
                icon: const EbrokerIcon(Icons.refresh)),
          ],
        ),
        body: _loading
            ? const Center(child: CircularProgressIndicator())
            : _error != null
                ? Center(
                    child: Padding(
                      padding: const EdgeInsets.all(24),
                      child: Column(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          const EbrokerIcon(Icons.lock_outline, size: 48),
                          const SizedBox(height: 12),
                          Text(_error!, textAlign: TextAlign.center),
                          const SizedBox(height: 12),
                          EbrokerFilledButton(
                              onPressed: _load,
                              child: const AppText('إعادة المحاولة')),
                        ],
                      ),
                    ),
                  )
                : RefreshIndicator(
                    onRefresh: _load,
                    child: ListView(
                      padding: const EdgeInsets.fromLTRB(16, 12, 16, 28),
                      children: [
                        _CurrentAccessCard(user: current, catalog: _catalog),
                        if (current?.hasPermission('users.view') == true) ...[
                          const SizedBox(height: 18),
                          AppText('المستخدمون',
                              style: Theme.of(context)
                                  .textTheme
                                  .titleLarge
                                  ?.copyWith(fontWeight: FontWeight.w600)),
                          const SizedBox(height: 8),
                          TextField(
                            controller: _searchController,
                            textInputAction: TextInputAction.search,
                            onSubmitted: (_) => _load(),
                            decoration: InputDecoration(
                              label: AppText('بحث بالاسم أو الهاتف أو البريد'),
                              prefixIcon: const EbrokerIcon(Icons.search),
                              suffixIcon: IconButton(
                                onPressed: _load,
                                icon: const EbrokerIcon(Icons.arrow_forward),
                              ),
                            ),
                          ),
                          const SizedBox(height: 8),
                          ..._users.map((user) => _userCard(current!, user)),
                        ],
                        if (current?.hasPermission('audit.view') == true) ...[
                          const SizedBox(height: 18),
                          AppText('آخر سجل النشاط',
                              style: Theme.of(context)
                                  .textTheme
                                  .titleLarge
                                  ?.copyWith(fontWeight: FontWeight.w600)),
                          const SizedBox(height: 8),
                          if (_audit.isEmpty)
                            const Card(
                                child: ListTile(
                                    title: AppText('لا توجد أحداث مسجلة بعد.'))),
                          ..._audit.take(25).map(_auditTile),
                        ],
                      ],
                    ),
                  ),
      ),
    );
  }

  @override
  void dispose() {
    _searchController.dispose();
    super.dispose();
  }

  Widget _userCard(AuthUser current, AccessUserSummary user) {
    final canManageTarget = !user.isPlatformOwner || current.isPlatformOwner;
    final canRoles =
        canManageTarget && current.hasPermission('users.manage_roles');
    final canPermissions =
        canManageTarget && current.hasPermission('users.manage_permissions');
    final canStatus = !user.isPlatformOwner &&
        canManageTarget &&
        current.hasPermission('users.manage_status');
    return Card(
      margin: const EdgeInsets.only(bottom: 10),
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              children: [
                CircleAvatar(
                    child: EbrokerIcon(user.isPlatformOwner
                        ? Icons.shield
                        : Icons.person_outline)),
                const SizedBox(width: 10),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(user.name,
                          style: const TextStyle(fontWeight: FontWeight.w600)),
                      Text(user.email,
                          style: Theme.of(context).textTheme.bodySmall),
                      if ((user.phone ?? '').trim().isNotEmpty)
                        Text(user.phone!,
                            style: Theme.of(context).textTheme.bodySmall),
                      AppText(
                        'نوع الحساب العام: ${_publicAccountTypeLabel(user.verificationType)} • التحقق: ${_verificationStatusLabel(user.verificationStatus)}',
                        style: Theme.of(context).textTheme.bodySmall,
                      ),
                    ],
                  ),
                ),
                _StatusChip(status: user.accountStatus),
              ],
            ),
            const SizedBox(height: 6),
            AppText('الصلاحيات الفعالة: ${user.permissions.length}',
                style: Theme.of(context).textTheme.bodySmall),
            if (user.roles.isNotEmpty) ...[
              const SizedBox(height: 10),
              Wrap(
                  spacing: 6,
                  runSpacing: 6,
                  children: user.roles
                      .map((role) => Chip(label: Text(_roleName(role))))
                      .toList()),
            ],
            if (canRoles || canPermissions || canStatus) ...[
              const Divider(height: 22),
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  if (canRoles)
                    EbrokerOutlinedButton.icon(
                      onPressed: () => _editRoles(user),
                      icon: const EbrokerIcon(Icons.badge_outlined),
                      label: const AppText('الأدوار'),
                    ),
                  if (canPermissions)
                    EbrokerOutlinedButton.icon(
                      onPressed: () => _editPermissions(user),
                      icon: const EbrokerIcon(Icons.key_outlined),
                      label: const AppText('الصلاحيات'),
                    ),
                  if (canStatus)
                    EbrokerOutlinedButton.icon(
                      onPressed: () => _editStatus(user),
                      icon: const EbrokerIcon(Icons.manage_accounts_outlined),
                      label: const AppText('الحالة'),
                    ),
                ],
              ),
            ],
          ],
        ),
      ),
    );
  }

  Widget _auditTile(AuditEntry entry) => Card(
        margin: const EdgeInsets.only(bottom: 8),
        child: ListTile(
          leading: const EbrokerIcon(Icons.history),
          title: Text(_actionName(entry.action),
              style: const TextStyle(fontWeight: FontWeight.w700)),
          subtitle: AppText([
            if ((entry.actorName ?? '').isNotEmpty)
              'بواسطة: ${entry.actorName}',
            if (entry.createdAt != null) entry.createdAt!.toLocal().toString(),
          ].join('\n')),
        ),
      );

  Future<void> _editRoles(AccessUserSummary user) async {
    final catalog = _catalog;
    if (catalog == null) {
      return;
    }
    final current = ref.read(authControllerProvider).asData?.value;
    final selected = user.roles.toSet();
    final accepted = await showActorDialog<bool>(
      context: context, ref: ref,
      builder: (context) => StatefulBuilder(
        builder: (context, setLocal) => AlertDialog(
          title: AppText('أدوار ${user.name}', english: 'Roles ${user.name}'),
          content: SizedBox(
            width: 420,
            child: ListView(
              shrinkWrap: true,
              children: catalog.roles
                  .map((role) => CheckboxListTile(
                        value: selected.contains(role.key),
                        title: Text(role.nameAr),
                        subtitle: Text(role.key),
                        onChanged: role.key == 'registered_user' ||
                                (role.key == 'super_admin' &&
                                    current?.isPlatformOwner != true) ||
                                (user.isPlatformOwner &&
                                    role.key == 'super_admin')
                            ? null
                            : (value) => setLocal(() => value == true
                                ? selected.add(role.key)
                                : selected.remove(role.key)),
                      ))
                  .toList(),
            ),
          ),
          actions: [
            TextButton(
                onPressed: () => Navigator.pop(context, false),
                child: const AppText('إلغاء')),
            EbrokerFilledButton(
                onPressed: () => Navigator.pop(context, true),
                child: const AppText('حفظ')),
          ],
        ),
      ),
    );
    if (accepted != true) {
      return;
    }
    await _runMutation(() => ref
        .read(accessControlRepositoryProvider)
        .updateRoles(user.id, selected.toList()));
  }

  Future<void> _editPermissions(AccessUserSummary user) async {
    final catalog = _catalog;
    if (catalog == null) {
      return;
    }
    final effects = <String, String>{
      for (final permission in catalog.permissions) permission.key: 'inherit',
    };
    for (final override in user.permissionOverrides) {
      effects[override.permissionKey] = override.effect;
    }
    final accepted = await showActorDialog<bool>(
      context: context, ref: ref,
      builder: (context) => StatefulBuilder(
        builder: (context, setLocal) => AlertDialog(
          title: AppText('صلاحيات ${user.name}', english: 'Powers ${user.name}'),
          content: SizedBox(
            width: 520,
            height: 460,
            child: ListView(
              children: catalog.permissions
                  .map((permission) => ListTile(
                        title: Text(permission.nameAr),
                        subtitle: Text(permission.key),
                        trailing: DropdownButton<String>(
                          value: effects[permission.key],
                          items: const [
                            DropdownMenuItem(
                                value: 'inherit', child: AppText('حسب الدور')),
                            DropdownMenuItem(
                                value: 'allow', child: AppText('سماح مباشر')),
                            DropdownMenuItem(
                                value: 'deny', child: AppText('منع مباشر')),
                          ],
                          onChanged: user.isPlatformOwner
                              ? null
                              : (value) => setLocal(() =>
                                  effects[permission.key] = value ?? 'inherit'),
                        ),
                      ))
                  .toList(),
            ),
          ),
          actions: [
            TextButton(
                onPressed: () => Navigator.pop(context, false),
                child: const AppText('إلغاء')),
            EbrokerFilledButton(
                onPressed: () => Navigator.pop(context, true),
                child: const AppText('حفظ')),
          ],
        ),
      ),
    );
    if (accepted != true) {
      return;
    }
    await _runMutation(() => ref
        .read(accessControlRepositoryProvider)
        .updatePermissionOverrides(user.id, effects));
  }

  Future<void> _editStatus(AccessUserSummary user) async {
    var status = user.accountStatus;
    final accepted = await showActorDialog<bool>(
      context: context, ref: ref,
      builder: (context) => StatefulBuilder(
        builder: (context, setLocal) => AlertDialog(
          title: AppText('حالة ${user.name}', english: 'Case ${user.name}'),
          content: DropdownButtonFormField<String>(
            value: status,
            decoration: const InputDecoration(label: AppText('حالة الحساب')),
            items: const [
              DropdownMenuItem(value: 'active', child: AppText('نشط')),
              DropdownMenuItem(
                  value: 'pending_verification', child: AppText('قيد التحقق')),
              DropdownMenuItem(value: 'suspended', child: AppText('موقوف')),
              DropdownMenuItem(value: 'banned', child: AppText('محظور')),
            ],
            onChanged: user.isPlatformOwner
                ? null
                : (value) => setLocal(() => status = value ?? status),
          ),
          actions: [
            TextButton(
                onPressed: () => Navigator.pop(context, false),
                child: const AppText('إلغاء')),
            EbrokerFilledButton(
                onPressed: () => Navigator.pop(context, true),
                child: const AppText('حفظ')),
          ],
        ),
      ),
    );
    if (accepted != true) {
      return;
    }
    await _runMutation(() => ref
        .read(accessControlRepositoryProvider)
        .updateStatus(user.id, status));
  }

  Future<void> _runMutation(Future<void> Function() action) async {
    if (!mounted) return;
    try {
      await action();
      await ref.read(authControllerProvider.notifier).refresh();
      await _load();
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
              content: AppText('تم حفظ التغيير وتسجيله في سجل النشاط.')),
        );
      }
    } catch (error) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(friendlyApiError(error))),
        );
      }
    }
  }

  String _roleName(String key) {
    for (final role in _catalog?.roles ?? const <AccessRole>[]) {
      if (role.key == key) {
        return role.nameAr;
      }
    }
    return key;
  }

  String _publicAccountTypeLabel(String? value) => switch (value) {
        'owner' => 'مالك',
        'broker' => 'دلال',
        'office' => 'مكتب عقارات',
        _ => 'باحث / متصفح / مشتري',
      };

  String _verificationStatusLabel(String value) => switch (value) {
        'approved' => 'موثق',
        'pending' => 'قيد المراجعة',
        'needs_more_info' => 'يحتاج معلومات إضافية',
        'rejected' => 'مرفوض',
        _ => 'غير موثق',
      };


  String _actionName(String action) => switch (action) {
        'auth.login_succeeded' => 'تسجيل دخول ناجح',
        'auth.login_failed' => 'محاولة دخول فاشلة',
        'auth.logout' => 'تسجيل خروج',
        'access.roles_changed' => 'تغيير الأدوار',
        'access.permission_overrides_changed' => 'تغيير الصلاحيات',
        'account.status_changed' => 'تغيير حالة حساب',
        'listing.created' => 'إنشاء إعلان',
        'listing.updated' => 'تعديل إعلان',
        'listing.deleted' => 'حذف إعلان',
        'regions.governorate_created' => 'إنشاء محافظة',
        'regions.governorate_updated' => 'تعديل محافظة',
        'regions.cell_created' => 'إنشاء خلية جغرافية',
        'regions.cell_updated' => 'تعديل خلية جغرافية',
        _ => action,
      };
}

class _CurrentAccessCard extends StatelessWidget {
  const _CurrentAccessCard({required this.user, required this.catalog});
  final AuthUser? user;
  final AccessCatalog? catalog;

  String _roleLabel(String key) {
    for (final role in catalog?.roles ?? const <AccessRole>[]) {
      if (role.key == key) return role.nameAr;
    }
    return switch (key) {
      'super_admin' => 'المدير العام',
      'platform_admin' => 'مدير',
      'support_agent' => 'موظف الدعم',
      'content_moderator' => 'مشرف المحتوى',
      'broker' => 'دلال',
      'registered_user' => 'مستخدم عادي',
      _ => key,
    };
  }

  @override
  Widget build(BuildContext context) {
    if (user == null) {
      return const SizedBox.shrink();
    }
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            AppText(
                user!.isPlatformOwner
                    ? 'المدير العام / صاحب النظام'
                    : 'صلاحيات حسابك',
                style: Theme.of(context)
                    .textTheme
                    .titleMedium
                    ?.copyWith(fontWeight: FontWeight.w600)),
            const SizedBox(height: 10),
            Wrap(
                spacing: 6,
                runSpacing: 6,
                children: user!.roles
                    .map((role) => Chip(label: Text(_roleLabel(role))))
                    .toList()),
            const SizedBox(height: 8),
            AppText('${user!.permissions.length} صلاحية فعالة',
                style: Theme.of(context).textTheme.bodySmall),
          ],
        ),
      ),
    );
  }
}

class _StatusChip extends StatelessWidget {
  const _StatusChip({required this.status});
  final String status;
  @override
  Widget build(BuildContext context) => Chip(
          label: AppText(switch (status) {
        'active' => 'نشط',
        'pending_verification' => 'قيد التحقق',
        'suspended' => 'موقوف',
        'banned' => 'محظور',
        _ => status,
      }));
}
