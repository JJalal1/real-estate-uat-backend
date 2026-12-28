import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../account/data/account_request_scope.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/auth_controller.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../data/development_repository.dart';
import '../domain/development_models.dart';

class DevelopmentAdminScreen extends ConsumerWidget {
  const DevelopmentAdminScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) => ActorScopedPage(
      title: 'إدارة المطورين والمشاريع',
      builder: (_) => _DevelopmentAdminForActor(
          key: ValueKey(Stage6SecureSessionStore.instance.sessionEpoch)));
}

class _DevelopmentAdminForActor extends ConsumerStatefulWidget {
  const _DevelopmentAdminForActor({super.key});
  @override
  ConsumerState<_DevelopmentAdminForActor> createState() =>
      _DevelopmentAdminScreenState();
}

class _DevelopmentAdminScreenState
    extends ConsumerState<_DevelopmentAdminForActor> {
  late final AccountRequestScope _scope;
  late final int _epoch;
  bool get _current =>
      mounted &&
      _scope.isCurrent &&
      _epoch == Stage6SecureSessionStore.instance.sessionEpoch;
  bool _loading = true;
  bool _hasLoaded = false;
  int _generation = 0;
  String? _error;
  List<DeveloperSummary> _developers = const [];
  List<DevelopmentSummary> _projects = const [];

  @override
  void initState() {
    super.initState();
    _scope = ref.read(accountRequestScopeProvider);
    _epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    Future<void>.microtask(_load);
  }

  Future<void> _load() async {
    if (!_current) return;
    final generation = ++_generation;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final repo = ref.read(developmentRepositoryProvider);
      final developers = await repo.adminDevelopers();
      if (!_current || generation != _generation) return;
      final projects = await repo.adminProjects();
      if (!_current || generation != _generation) return;
      setState(() {
        _developers = developers;
        _projects = projects;
        _hasLoaded = true;
        _loading = false;
      });
    } catch (error) {
      if (!_current || generation != _generation) return;
      setState(() {
        _error = friendlyApiError(error);
        _loading = false;
        if (!isTransientApiFailure(error)) {
          _hasLoaded = false;
          _developers = const [];
          _projects = const [];
        }
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(authControllerProvider).valueOrNull;
    final canManage = user?.isPlatformOwner == true ||
        user?.hasPermission('developments.manage') == true;
    final canPublish = user?.isPlatformOwner == true ||
        user?.hasPermission('developments.publish') == true;

    return AppDirectionality(

      child: Scaffold(
        appBar: AppBar(
          title: const AppText('إدارة المطورين والمشاريع'),
          actions: [
            IconButton(
                tooltip: 'تحديث المطورين والمشاريع',
                onPressed: _loading ? null : _load,
                icon: const EbrokerIcon(Icons.refresh)),
          ],
        ),
        floatingActionButton: canManage
            ? EbrokerButton(
                onPressed: _createMenu,
                icon: const EbrokerIcon(Icons.add),
                child: const AppText('إضافة'),
              )
            : null,
        body: _body(canManage: canManage, canPublish: canPublish),
      ),
    );
  }

  Widget _body({required bool canManage, required bool canPublish}) {
    if (_loading && !_hasLoaded) {
      return const AppLoadingState(label: 'جارٍ تحميل المطورين والمشاريع…');
    }
    if (_error != null && !_hasLoaded) {
      return AppErrorState(message: _error!, onRetry: _load);
    }
    if (_developers.isEmpty && _projects.isEmpty) {
      return Column(children: [
        AppRefreshStatus(loading: _loading, error: _error, onRetry: _load),
        Expanded(
            child: AppEmptyState(
                title: 'لا يوجد مطورون أو مشاريع بعد',
                message: canManage
                    ? 'استخدم إضافة لإنشاء أول سجل.'
                    : 'ستظهر السجلات المتاحة هنا.',
                actionLabel: 'تحديث',
                onAction: _load)),
      ]);
    }
    return ListView(
      padding: const EdgeInsets.all(12),
      children: [
        AppRefreshStatus(loading: _loading, error: _error, onRetry: _load),
        AppText(
          'المطورون (${_developers.length})',
          style: Theme.of(context)
              .textTheme
              .titleLarge
              ?.copyWith(fontWeight: FontWeight.w600),
        ),
        const SizedBox(height: 8),
        ..._developers.map(
          (developer) => Card(
            child: ListTile(
              leading: const EbrokerIcon(Icons.business_outlined),
              title: Text(developer.name),
              subtitle: Text(
                  '${developer.status} • ${developer.projectsCount} مشروع'),
            ),
          ),
        ),
        const SizedBox(height: 16),
        Text(
          'المشاريع (${_projects.length})',
          style: Theme.of(context)
              .textTheme
              .titleLarge
              ?.copyWith(fontWeight: FontWeight.w600),
        ),
        const SizedBox(height: 8),
        ..._projects.map(
          (project) => Card(
            child: ExpansionTile(
              leading: const EbrokerIcon(Icons.apartment_outlined),
              title: Text(project.name),
              subtitle: Text('${project.status} • ${project.unitsCount} وحدة'),
              children: [
                Padding(
                  padding: const EdgeInsets.fromLTRB(12, 0, 12, 12),
                  child: Wrap(
                    spacing: 8,
                    runSpacing: 8,
                    children: [
                      if (canManage)
                        EbrokerOutlinedButton.icon(
                          onPressed: () => _addUnit(project),
                          icon: const EbrokerIcon(Icons.add_home_work_outlined),
                          label: const AppText('إضافة وحدة'),
                        ),
                      if (canPublish && project.status != 'published')
                        EbrokerFilledButton.tonalIcon(
                          onPressed: () => _publish(project, true),
                          icon: const EbrokerIcon(Icons.public),
                          label: const AppText('نشر'),
                        ),
                      if (canPublish && project.status == 'published')
                        EbrokerOutlinedButton.icon(
                          onPressed: () => _publish(project, false),
                          icon: const EbrokerIcon(Icons.public_off),
                          label: const AppText('إلغاء النشر'),
                        ),
                    ],
                  ),
                ),
              ],
            ),
          ),
        ),
      ],
    );
  }

  Future<void> _createMenu() async {
    final choice = await showActorModalBottomSheet<String>(
      context: context,
      ref: ref,
      builder: (sheetContext) => SafeArea(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            ListTile(
              leading: const EbrokerIcon(Icons.business),
              title: const AppText('إضافة مطور'),
              onTap: () => Navigator.pop(sheetContext, 'developer'),
            ),
            ListTile(
              leading: const EbrokerIcon(Icons.apartment),
              title: const AppText('إضافة مشروع'),
              onTap: () => Navigator.pop(sheetContext, 'project'),
            ),
          ],
        ),
      ),
    );
    if (!_current || choice == null) {
      return;
    }
    if (choice == 'developer') {
      await _createDeveloper();
    } else {
      await _createProject();
    }
  }

  Future<void> _createDeveloper() async {
    final repo = ref.read(developmentRepositoryProvider);
    final accepted = await showActorDialog<bool>(
        context: context,
        ref: ref,
        barrierDismissible: false,
        builder: (_) => _DevelopmentForm(
            title: 'مطور جديد',
            fields: const {'name': 'الاسم', 'slug': 'slug بالإنجليزية'},
            isCurrent: () => _current,
            submit: (values, _) async {
              _scope.verify();
              await repo.createDeveloper({
                'name': values['name']!,
                'slug': values['slug']!.toLowerCase(),
                'status': 'active'
              });
            }));
    if (!mounted || !_current || accepted != true) return;
    ScaffoldMessenger.of(context)
        .showSnackBar(const SnackBar(content: AppText('تمت إضافة المطور')));
    await _load();
  }

  Future<void> _createProject() async {
    if (_developers.isEmpty) {
      ScaffoldMessenger.of(context)
          .showSnackBar(const SnackBar(content: AppText('أضف مطوراً أولاً')));
      return;
    }
    final repo = ref.read(developmentRepositoryProvider);
    final accepted = await showActorDialog<bool>(
        context: context,
        ref: ref,
        barrierDismissible: false,
        builder: (_) => _DevelopmentForm(
            title: 'مشروع جديد',
            fields: const {'name': 'اسم المشروع', 'slug': 'slug بالإنجليزية'},
            developers: _developers,
            isCurrent: () => _current,
            submit: (values, developer) async {
              _scope.verify();
              await repo.createProject({
                'developer_id': developer,
                'name': values['name']!,
                'slug': values['slug']!.toLowerCase(),
                'completion_status': 'planned'
              });
            }));
    if (!mounted || !_current || accepted != true) return;
    ScaffoldMessenger.of(context)
        .showSnackBar(const SnackBar(content: AppText('تم إنشاء المشروع كمسودة')));
    await _load();
  }

  Future<void> _addUnit(DevelopmentSummary project) async {
    final repo = ref.read(developmentRepositoryProvider);
    final accepted = await showActorDialog<bool>(
        context: context,
        ref: ref,
        barrierDismissible: false,
        builder: (_) => _DevelopmentForm(
            title: 'وحدة في ${project.name}',
            submitLabel: 'إضافة',
            fields: const {
              'code': 'رمز الوحدة',
              'title': 'العنوان',
              'area_m2': 'المساحة م²'
            },
            isCurrent: () => _current,
            submit: (values, _) async {
              _scope.verify();
              await repo.createUnit(project.id, {
                'code': values['code']!,
                'title': values['title']!,
                'unit_type': 'apartment',
                'area_m2': double.parse(values['area_m2']!),
                'currency': 'YER',
                'status': 'available'
              });
            }));
    if (!mounted || !_current || accepted != true) return;
    ScaffoldMessenger.of(context)
        .showSnackBar(const SnackBar(content: AppText('تمت إضافة الوحدة')));
    await _load();
  }

  Future<void> _publish(DevelopmentSummary project, bool publish) async {
    final messenger = ScaffoldMessenger.of(context);
    try {
      final repo = ref.read(developmentRepositoryProvider);
      if (publish) {
        await repo.publish(project.id);
      } else {
        await repo.unpublish(project.id);
      }
      if (!_current) {
        return;
      }
      messenger.showSnackBar(
        SnackBar(content: AppText(publish ? 'تم نشر المشروع' : 'تم إلغاء النشر')),
      );
      await _load();
    } catch (error) {
      if (!_current) {
        return;
      }
      messenger.showSnackBar(
        SnackBar(content: Text(friendlyApiError(error))),
      );
    }
  }
}

/// Keep the existing fields and domain defaults; a held or rejected write must
/// leave the form open with its original input until the server acknowledges it.
class _DevelopmentForm extends StatefulWidget {
  const _DevelopmentForm(
      {required this.title,
      required this.fields,
      required this.submit,
      required this.isCurrent,
      this.developers = const [],
      this.submitLabel = 'حفظ'});
  final String title, submitLabel;
  final Map<String, String> fields;
  final List<DeveloperSummary> developers;
  final bool Function() isCurrent;
  final Future<void> Function(Map<String, String>, int?) submit;
  @override
  State<_DevelopmentForm> createState() => _DevelopmentFormState();
}

class _DevelopmentFormState extends State<_DevelopmentForm> {
  late final Map<String, TextEditingController> _fields = {
    for (final key in widget.fields.keys) key: TextEditingController()
  };
  late int? _developer = widget.developers.firstOrNull?.id;
  bool _busy = false;
  String? _error;
  @override
  void dispose() {
    for (final field in _fields.values) {
      field.dispose();
    }
    super.dispose();
  }

  Future<void> _save() async {
    if (_busy || !widget.isCurrent()) return;
    final values = {
      for (final field in _fields.entries) field.key: field.value.text.trim()
    };
    final area = values.containsKey('area_m2')
        ? double.tryParse(values['area_m2']!)
        : null;
    if (values.values.any((v) => v.isEmpty) ||
        values.containsKey('area_m2') &&
            (area == null || !area.isFinite || area <= 0)) {
      setState(() => _error = 'أكمل الحقول المطلوبة وتأكد من صحة المساحة.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await widget.submit(values, _developer);
      if (mounted && widget.isCurrent()) Navigator.pop(context, true);
    } catch (error) {
      if (mounted && widget.isCurrent()) {
        setState(() => _error = friendlyApiError(error));
      }
    } finally {
      if (mounted && widget.isCurrent()) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => Directionality(
      textDirection: TextDirection.rtl,
      child: PopScope(
          canPop: !_busy,
          child: AlertDialog(
            scrollable: true,
            insetPadding:
                const EdgeInsets.symmetric(horizontal: 12, vertical: 24),
            title: Text(widget.title),
            content: SizedBox(
                width: 480,
                child: Column(mainAxisSize: MainAxisSize.min, children: [
                  if (_error != null)
                    Padding(
                        padding: const EdgeInsets.only(bottom: 12),
                        child: Text(_error!,
                            style: TextStyle(
                                color: Theme.of(context).colorScheme.error))),
                  if (widget.developers.isNotEmpty)
                    DropdownButtonFormField<int>(
                        // Flutter 3.27 build compatibility; initialValue was added later.
                        // ignore: deprecated_member_use
                        value: _developer,
                        isExpanded: true,
                        decoration: (const InputDecoration(labelText: 'المطور')).localized(context),
                        items: [
                          for (final developer in widget.developers)
                            DropdownMenuItem(
                                value: developer.id,
                                child: Text(developer.name,
                                    overflow: TextOverflow.ellipsis))
                        ],
                        onChanged: _busy
                            ? null
                            : (next) => setState(() => _developer = next)),
                  for (final field in widget.fields.entries)
                    Padding(
                        padding: const EdgeInsets.only(bottom: 12),
                        child: TextField(
                            key: ValueKey('development-field-${field.key}'),
                            controller: _fields[field.key],
                            enabled: !_busy,
                            keyboardType: field.key == 'area_m2'
                                ? const TextInputType.numberWithOptions(
                                    decimal: true)
                                : TextInputType.text,
                            decoration:
                                (InputDecoration(labelText: field.value)).localized(context))),
                ])),
            actions: [
              TextButton(
                  onPressed: _busy ? null : () => Navigator.pop(context, false),
                  child: const AppText('إلغاء')),
              EbrokerFilledButton(
                  onPressed: _busy ? null : _save,
                  child: Text(widget.submitLabel))
            ],
          )));
}
