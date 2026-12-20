import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'dart:math' as math;

import 'package:flutter/material.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../../core/widgets/app_components.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:maplibre_gl/maplibre_gl.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/theme/app_theme.dart';
import '../../account/data/auth_controller.dart';
import '../data/region_repository.dart';
import '../domain/region_models.dart';
import 'governorate_picker.dart';

class RegionsManagementScreen extends ConsumerWidget {
  const RegionsManagementScreen({super.key});
  @override
  Widget build(BuildContext context, WidgetRef ref) => ActorBoundPage(
    title: 'المحافظات والمربعات', builder: (_) => const _RegionsManagementScreenBody());
}

class _RegionsManagementScreenBody extends ConsumerStatefulWidget {
  const _RegionsManagementScreenBody();
  @override
  ConsumerState<_RegionsManagementScreenBody> createState() => _RegionsManagementScreenState();
}

class _RegionsManagementScreenState
    extends ConsumerState<_RegionsManagementScreenBody> {
  static const _style = 'https://tiles.openfreemap.org/styles/liberty';
  static const _fallback = LatLng(15.3694, 44.1910);

  MapLibreMapController? _map;
  bool _styleLoaded = false;
  bool _loading = true;
  String? _error;
  List<GovernorateModel> _governorates = const [];
  List<RegionCell> _cells = const [];
  final _searchController = TextEditingController();
  int? _selectedGovernorateId;
  bool _drawing = false;
  RegionCell? _editingCell;
  final List<LatLng> _draft = [];

  bool get _canRegions {
    final user = ref.read(authControllerProvider).asData?.value;
    return user?.isPlatformOwner == true ||
        user?.hasPermission('regions.manage') == true;
  }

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
    try {
      final repo = ref.read(regionRepositoryProvider);
      final govs =
          _canRegions ? await repo.governorates() : <GovernorateModel>[];
      if (!mounted) return;
      final selected =
          _selectedGovernorateId ?? (govs.isEmpty ? null : govs.first.id);
      final cells = _canRegions
          ? await repo.cells(
              governorateId: selected,
              search: _searchController.text,
            )
          : <RegionCell>[];
      if (!mounted) {
        return;
      }
      setState(() {
        _governorates = govs;
        _selectedGovernorateId = selected;
        _cells = cells;
        _loading = false;
      });
      await _syncMap();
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

  void _onMapCreated(MapLibreMapController controller) => _map = controller;

  Future<void> _onStyleLoaded() async {
    _styleLoaded = true;
    await _syncMap();
  }

  void _onMapClick(math.Point<double> _, LatLng point) {
    if (!_drawing || !_canRegions) {
      return;
    }
    setState(() => _draft.add(point));
    _syncMap();
  }

  Future<void> _syncMap() async {
    final map = _map;
    if (map == null || !_styleLoaded) {
      return;
    }
    try {
      await map.clearFills();
      await map.clearLines();
      await map.clearCircles();
      for (final cell in _cells.where((cell) => cell.boundary.length >= 3)) {
        final ring = [...cell.boundary, cell.boundary.first];
        await map.addFill(FillOptions(
          geometry: [ring],
          fillColor: '#E5E7EB',
          fillOpacity: cell.isActive ? 0.42 : 0.18,
        ));
        await map.addLine(LineOptions(
          geometry: ring,
          lineColor: '#6B7280',
          lineWidth: 2.0,
        ));
      }
      if (_draft.isNotEmpty) {
        for (final point in _draft) {
          await map.addCircle(CircleOptions(
            geometry: point,
            circleRadius: 6,
            circleColor: '#0B8A55',
            circleStrokeColor: '#FFFFFF',
            circleStrokeWidth: 2,
          ));
        }
        if (_draft.length >= 2) {
          await map.addLine(LineOptions(
            geometry: _draft.length >= 3 ? [..._draft, _draft.first] : _draft,
            lineColor: '#0B8A55',
            lineWidth: 3,
          ));
        }
        if (_draft.length >= 3) {
          await map.addFill(FillOptions(
            geometry: [
              [..._draft, _draft.first]
            ],
            fillColor: '#95D5B2',
            fillOpacity: 0.28,
          ));
        }
      }
    } catch (_) {
      // Map drawing is visual assistance only; server validation remains authoritative.
    }
  }

  void _startNewCell() {
    if (_selectedGovernorateId == null) {
      _message('أنشئ محافظة أو اختر محافظة أولاً.');
      return;
    }
    setState(() {
      _drawing = true;
      _editingCell = null;
      _draft.clear();
    });
    _syncMap();
  }

  void _startRedraw(RegionCell cell) {
    setState(() {
      _drawing = true;
      _editingCell = cell;
      _draft
        ..clear()
        ..addAll(cell.boundary);
    });
    _syncMap();
  }

  void _undoPoint() {
    if (_draft.isEmpty) {
      return;
    }
    setState(() => _draft.removeLast());
    _syncMap();
  }

  void _cancelDrawing() {
    setState(() {
      _drawing = false;
      _editingCell = null;
      _draft.clear();
    });
    _syncMap();
  }

  Future<void> _saveDraft() async {
    if (_draft.length < 3) {
      _message('حدد ثلاث نقاط على الأقل لرسم الخلية.');
      return;
    }
    try {
      final repo = ref.read(regionRepositoryProvider);
      if (_editingCell != null) {
        await repo.updateCellBoundary(cell: _editingCell!, points: _draft);
      } else {
        final details = await _cellDetailsDialog();
        if (details == null || _selectedGovernorateId == null) {
          return;
        }
        await repo.createCell(
          governorateId: _selectedGovernorateId!,
          code: details.$1,
          nameAr: details.$2,
          nameEn: details.$3,
          points: _draft,
        );
      }
      _cancelDrawing();
      await _load();
      _message('تم حفظ حدود الخلية بنجاح.');
    } catch (error) {
      _message(friendlyApiError(error));
    }
  }

  Future<(String, String, String?)?> _cellDetailsDialog() async {
    final code = TextEditingController();
    final nameAr = TextEditingController();
    final nameEn = TextEditingController();
    final accepted = await showActorDialog<bool>(
      context: context, ref: ref,
      builder: (context) => AppDirectionality(

        child: AlertDialog(
          title: const AppText('بيانات الخلية'),
          content: Column(mainAxisSize: MainAxisSize.min, children: [
            TextField(
                controller: code,
                textDirection: TextDirection.ltr,
                decoration:
                    const InputDecoration(label: AppText('رمز الخلية مثل SANA_A1'))),
            TextField(
                controller: nameAr,
                decoration:
                    const InputDecoration(label: AppText('اسم الخلية بالعربية'))),
            TextField(
                controller: nameEn,
                decoration: const InputDecoration(
                    label: AppText('الاسم الإنجليزي - اختياري'))),
          ]),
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
    if (!mounted || accepted != true ||
        code.text.trim().isEmpty ||
        nameAr.text.trim().isEmpty) {
      return null;
    }
    final en = nameEn.text.trim();
    return (code.text.trim(), nameAr.text.trim(), en.isEmpty ? null : en);
  }

  Future<void> _createGovernorate() async {
    final code = TextEditingController();
    final ar = TextEditingController();
    final en = TextEditingController();
    final accepted = await showActorDialog<bool>(
      context: context, ref: ref,
      builder: (context) => AppDirectionality(

        child: AlertDialog(
          title: const AppText('إضافة محافظة'),
          content: Column(mainAxisSize: MainAxisSize.min, children: [
            TextField(
                controller: code,
                textDirection: TextDirection.ltr,
                decoration: const InputDecoration(label: AppText('الرمز'))),
            TextField(
                controller: ar,
                decoration: const InputDecoration(label: AppText('الاسم بالعربية'))),
            TextField(
                controller: en,
                decoration: const InputDecoration(
                    label: AppText('الاسم بالإنجليزية - اختياري'))),
          ]),
          actions: [
            TextButton(
                onPressed: () => Navigator.pop(context, false),
                child: const AppText('إلغاء')),
            EbrokerFilledButton(
                onPressed: () => Navigator.pop(context, true),
                child: const AppText('إضافة')),
          ],
        ),
      ),
    );
    if (!mounted || accepted != true ||
        code.text.trim().isEmpty ||
        ar.text.trim().isEmpty) {
      return;
    }
    try {
      await ref.read(regionRepositoryProvider).createGovernorate(
            code: code.text.trim(),
            nameAr: ar.text.trim(),
            nameEn: en.text.trim().isEmpty ? null : en.text.trim(),
          );
      await _load();
    } catch (error) {
      _message(friendlyApiError(error));
    }
  }

  void _message(String text) {
    if (!mounted) {
      return;
    }
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(text)));
  }

  Future<void> _showProperties(RegionCell cell) async {
    try {
      final properties =
          await ref.read(regionRepositoryProvider).cellProperties(cell.id);
      await _syncMap();
      final map = _map;
      if (map != null && _styleLoaded) {
        for (final property in properties) {
          if (property.latitude == null || property.longitude == null) continue;
          await map.addCircle(CircleOptions(
            geometry: LatLng(property.latitude!, property.longitude!),
            circleRadius: 6,
            circleColor: '#0B8A55',
            circleStrokeColor: '#FFFFFF',
            circleStrokeWidth: 2,
          ));
        }
      }
      if (!mounted) return;
      await showActorModalBottomSheet<void>(
        context: context, ref: ref,
        isScrollControlled: true,
        builder: (context) => AppDirectionality(

          child: SafeArea(
            child: SizedBox(
              height: MediaQuery.of(context).size.height * .62,
              child: Column(children: [
                ListTile(
                  title: AppText('العقارات داخل ${cell.nameAr}', english: 'Real estate inside ${cell.nameAr}',
                      style: const TextStyle(fontWeight: FontWeight.w600)),
                  subtitle: AppText(
                      '${properties.length} عقار • الأخضر على الخريطة يمثل موقع العقار', english: '${properties.length} Green drug on the map represents the real estate site'),
                  trailing: IconButton(
                      onPressed: () => Navigator.pop(context),
                      icon: const EbrokerIcon(Icons.close)),
                ),
                const Divider(height: 1),
                Expanded(
                  child: properties.isEmpty
                      ? const Center(
                          child: AppText('لا توجد عقارات مرتبطة بهذه المنطقة.'))
                      : ListView.builder(
                          itemCount: properties.length,
                          itemBuilder: (_, index) {
                            final property = properties[index];
                            return ListTile(
                              leading: const EbrokerIcon(Icons.home_work_outlined),
                              title: Text(property.title,
                                  style: const TextStyle(
                                      fontWeight: FontWeight.w700)),
                              subtitle: AppText(
                                  '${property.ownerName ?? 'مستخدم'} • ${property.status} • ${property.address}'),
                              trailing: Text(property.price.toStringAsFixed(0)),
                            );
                          },
                        ),
                ),
              ]),
            ),
          ),
        ),
      );
    } catch (error) {
      _message(friendlyApiError(error));
    }
  }

  @override
  Widget build(BuildContext context) {
    return AppDirectionality(

      child: Scaffold(
        appBar: AppBar(
          title: const AppText('المحافظات والمربعات'),
          actions: [
            IconButton(onPressed: _load, icon: const EbrokerIcon(Icons.refresh))
          ],
        ),
        body: _loading
            ? const Center(child: CircularProgressIndicator())
            : _error != null
                ? AppErrorState(message: _error!, onRetry: _load)
                : CustomScrollView(slivers: [
                    SliverToBoxAdapter(child: Column(children: [
                    Padding(
                      padding: const EdgeInsets.fromLTRB(12, 8, 12, 8),
                      child: Row(children: [
                        Expanded(
                          child: GovernorateField<int>(
                            value: _selectedGovernorateId,
                            options: {
                              for (final governorate in _governorates)
                                governorate.id: governorate.nameAr,
                            },
                            onChanged: (value) async {
                              setState(() => _selectedGovernorateId = value);
                              await _load();
                            },
                          ),
                        ),
                        if (_canRegions) ...[
                          const SizedBox(width: 8),
                          IconButton.filledTonal(
                              onPressed: _createGovernorate,
                              icon: const EbrokerIcon(Icons.add_location_alt_outlined),
                              tooltip: 'إضافة محافظة'),
                        ],
                      ]),
                    ),
                    Padding(
                      padding: const EdgeInsets.fromLTRB(12, 0, 12, 8),
                      child: AppText(
                        'هذه المناطق لإدارة البيانات الجغرافية والعناوين فقط، ولا يتم تعيين دلال لمنطقة أو مربع.',
                        style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant),
                      ),
                    ),
                    Padding(
                      padding: const EdgeInsets.fromLTRB(12, 0, 12, 8),
                      child: TextField(
                        controller: _searchController,
                        textInputAction: TextInputAction.search,
                        onSubmitted: (_) => _load(),
                        decoration: InputDecoration(
                          label: AppText('بحث عن منطقة بالاسم أو الرمز'),
                          prefixIcon: const EbrokerIcon(Icons.search),
                          suffixIcon: IconButton(
                              onPressed: _load,
                              icon: const EbrokerIcon(Icons.arrow_forward)),
                        ),
                      ),
                    ),
                    SizedBox(
                      height: 300,
                      child: Stack(children: [
                        MapLibreMap(
                          styleString: _style,
                          initialCameraPosition:
                              const CameraPosition(target: _fallback, zoom: 11),
                          onMapCreated: _onMapCreated,
                          onStyleLoadedCallback: _onStyleLoaded,
                          onMapClick: _onMapClick,
                          compassEnabled: true,
                          myLocationEnabled: false,
                        ),
                      ]),
                    ),
                    if (_canRegions)
                      Padding(
                        padding: const EdgeInsets.all(10),
                        child: _drawing
                            ? Wrap(spacing: 8, runSpacing: 8, children: [
                                EbrokerFilledButton.icon(
                                    onPressed: _saveDraft,
                                    icon: const EbrokerIcon(Icons.save_outlined),
                                    label: AppText(_editingCell == null
                                        ? 'حفظ الخلية'
                                        : 'حفظ الحدود الجديدة')),
                                EbrokerOutlinedButton.icon(
                                    onPressed: _undoPoint,
                                    icon: const EbrokerIcon(Icons.undo),
                                    label: const AppText('تراجع نقطة')),
                                TextButton.icon(
                                    onPressed: _cancelDrawing,
                                    icon: const EbrokerIcon(Icons.close),
                                    label: const AppText('إلغاء الرسم')),
                                Chip(label: AppText('${_draft.length} نقطة', english: '${_draft.length} Point')),
                              ])
                            : EbrokerFilledButton.icon(
                                onPressed: _startNewCell,
                                icon: const EbrokerIcon(Icons.draw_outlined),
                                label:
                                    const AppText('رسم خلية جديدة على الخريطة')),
                      ),
                    ])),
                    if (_cells.isEmpty)
                      const SliverToBoxAdapter(child: Padding(padding: EdgeInsets.all(24),
                        child: AppText('لا توجد خلايا في هذه المحافظة بعد.')))
                    else
                      SliverPadding(padding: const EdgeInsets.fromLTRB(10, 0, 10, 24),
                        sliver: SliverList.builder(
                              itemCount: _cells.length,
                              itemBuilder: (context, index) {
                                final cell = _cells[index];
                                return Card(
                                  child: ExpansionTile(
                                    leading: const CircleAvatar(
                                      backgroundColor: Color(0xFFE5E7EB),
                                      child: EbrokerIcon(Icons.grid_view_outlined,
                                          color: AppTheme.brandStrong),
                                    ),
                                    title: Text(cell.nameAr,
                                        style: const TextStyle(
                                            fontWeight: FontWeight.w600)),
                                    subtitle: AppText(
                                        '${cell.code} • ${cell.propertiesCount} عقار • ${cell.publishedPropertiesCount} منشور', english: '${cell.code} • ${cell.propertiesCount} Realisation • ${cell.publishedPropertiesCount}'),
                                    children: [
                                      Padding(
                                        padding: const EdgeInsets.fromLTRB(
                                            12, 0, 12, 12),
                                        child: Wrap(
                                            spacing: 8,
                                            runSpacing: 8,
                                            children: [
                                              EbrokerOutlinedButton.icon(
                                                  onPressed: () =>
                                                      _showProperties(cell),
                                                  icon: const EbrokerIcon(
                                                      Icons.home_work_outlined),
                                                  label: const AppText(
                                                      'العقارات داخل المنطقة')),
                                              if (_canRegions)
                                                EbrokerOutlinedButton.icon(
                                                    onPressed: () =>
                                                        _startRedraw(cell),
                                                    icon: const EbrokerIcon(Icons
                                                        .edit_location_alt_outlined),
                                                    label: const AppText(
                                                        'إعادة رسم الحدود')),
                                            ]),
                                      ),
                                    ],
                                  ),
                                );
                              },
                            )),
                  ]),
      ),
    );
  }

  @override
  void dispose() {
    _searchController.dispose();
    super.dispose();
  }
}
