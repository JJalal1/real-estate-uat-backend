import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'dart:async';
import 'package:flutter/services.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:geolocator/geolocator.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:maplibre_gl/maplibre_gl.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/platform/app_permission_settings.dart';
import '../../../core/widgets/app_components.dart';
import '../../discovery/data/marketplace_repository.dart';
import '../../map/domain/map_screen_coordinate_space.dart';
import '../../map/presentation/aqer_map.dart';
import '../../map/presentation/map_address_search_sheet.dart';
import '../../regions/presentation/governorate_picker.dart';
import '../domain/property_location_address.dart';
import '../domain/property_coordinates.dart';
import '../data/property_repository.dart';

typedef PropertyLocationPicker = Future<PropertyLocationSelection?> Function(
  BuildContext context, {double? initialLatitude, double? initialLongitude});

final propertyLocationPickerProvider = Provider<PropertyLocationPicker>((ref) =>
  (context, {initialLatitude, initialLongitude}) {
    final home = ref.read(homeLocationProvider);
    final useSavedPoint = hasValidPropertyCoordinates(initialLatitude, initialLongitude);
    final useGovernorate = !useSavedPoint && home.provinceSearchContext.isNotEmpty &&
        hasValidPropertyCoordinates(home.latitude, home.longitude);
    return Navigator.of(context).push<PropertyLocationSelection>(
      MaterialPageRoute<PropertyLocationSelection>(builder: (_) => PropertyLocationPickerScreen(
        initialLatitude: useGovernorate ? home.latitude : initialLatitude,
        initialLongitude: useGovernorate ? home.longitude : initialLongitude,
        initialZoom: useGovernorate ? 13 : 15,
        reverseLookup: (latitude, longitude) => ref.read(propertyRepositoryProvider)
          .resolveLocationAddress(latitude: latitude, longitude: longitude))));
  });

final propertyLocationSettingsProvider = Provider<Future<bool> Function(String)>((ref) => (code) async {
  try {
    return switch (code) {
      'LOCATION_DISABLED' => await ref.read(locationServiceSettingsProvider)(),
      'LOCATION_DENIED_FOREVER' => await ref.read(appPermissionSettingsProvider)(),
      _ => false,
    };
  } catch (_) {
    return false;
  }
}, dependencies: [locationServiceSettingsProvider, appPermissionSettingsProvider]);

typedef PropertyCurrentLocation = Future<PropertyLocationSelection> Function();
final propertyCurrentLocationProvider = Provider<PropertyCurrentLocation>((ref) => () async {
  if (!await Geolocator.isLocationServiceEnabled()) {
    throw PlatformException(code: 'LOCATION_DISABLED', message: 'فعّل خدمة الموقع أو حدد النقطة على الخريطة.');
  }
  var permission = await Geolocator.checkPermission();
  if (permission == LocationPermission.denied || permission == LocationPermission.unableToDetermine) {
    permission = await Geolocator.requestPermission();
  }
  if (permission != LocationPermission.whileInUse && permission != LocationPermission.always) {
    throw PlatformException(code: permission==LocationPermission.deniedForever ? 'LOCATION_DENIED_FOREVER':'LOCATION_DENIED',
      message: permission==LocationPermission.deniedForever ? 'إذن الموقع مرفوض نهائيًا. افتح الإعدادات أو اختر النقطة يدويًا على الخريطة.' : 'لم يُمنح إذن الموقع. يمكنك تحديد النقطة على الخريطة.');
  }
  final position = await Geolocator.getCurrentPosition(locationSettings:
    const LocationSettings(accuracy: LocationAccuracy.high, timeLimit: Duration(seconds: 12)));
  if (!hasValidPropertyCoordinates(position.latitude, position.longitude)) {
    throw PlatformException(code: 'LOCATION_UNAVAILABLE', message: 'تعذر تحديد نقطة صالحة. اختر موقع العقار يدويًا.');
  }
  LocationAccuracyStatus? status;
  try { status = await Geolocator.getLocationAccuracy(); } catch (_) {}
  return PropertyLocationSelection(latitude: position.latitude, longitude: position.longitude, method: 'gps',
    accuracyMetres: position.accuracy.isFinite && position.accuracy > 0 ? position.accuracy : null,
    reducedAccuracy: status == null ? null : status == LocationAccuracyStatus.reduced);
});

class PropertyLocationSelection {
  const PropertyLocationSelection({
    required this.latitude,
    required this.longitude,
    this.address = const PropertyLocationAddress(), this.accuracyMetres, this.reducedAccuracy, this.method = 'manual',
  });

  final double latitude;
  final double longitude;
  final PropertyLocationAddress address;
  final double? accuracyMetres;
  final bool? reducedAccuracy;
  final String method;
  String get accuracyLabel => propertyLocationAccuracyLabel(accuracyMetres, reducedAccuracy);
}

String propertyLocationAccuracyLabel(double? metres, bool? reduced) {
  final accuracy = metres != null && metres.isFinite && metres > 0 ? 'دقة الهاتف المبلّغ عنها: ±${metres.ceil()} متر' : 'لم يبلّغ الهاتف عن دقة الموقع';
  return '$accuracy${reduced == true ? ' · الإذن يعطي موقعًا تقريبيًا' : ''}. راجع الدبوس قبل اعتماد موقع العقار.';
}

class PropertyLocationPickerScreen extends ConsumerStatefulWidget {
  const PropertyLocationPickerScreen({
    super.key,
    this.initialLatitude,
    this.initialLongitude,
    this.initialZoom = 15,
    this.reverseLookup,
    this.title = 'تحديد موقع العقار',
  });

  final double? initialLatitude;
  final double? initialLongitude;
  final double initialZoom;
  final String title;
  final Future<PropertyLocationAddress> Function(
    double latitude,
    double longitude,
  )? reverseLookup;

  @override
  ConsumerState<PropertyLocationPickerScreen> createState() =>
      _PropertyLocationPickerScreenState();
}

class _PropertyLocationPickerScreenState
    extends ConsumerState<PropertyLocationPickerScreen> {
  static const _fallback = LatLng(15.3694, 44.1910);
  final GlobalKey _mapStackKey = GlobalKey();
  AqerMapController? _controller;
  late LatLng _selection;
  Offset? _pinOffset;
  bool _styleLoaded = false;
  bool _draggingPin = false;
  bool _panningMap = false;
  bool _previewingAddress = false, _googleAddressUsed = false;
  bool _resolving = false;
  bool _styleFailed = false, _locating = false;
  int _mapAttempt = 0, _pointVersion = 0;
  double? _accuracyMetres;
  bool? _reducedAccuracy;
  String _pointMethod = 'manual';
  String? _lastPreviewGovernorate;
  Timer? _mapTimeout;
  String? _message;

  @override
  void initState() {
    super.initState();
    final latitude = widget.initialLatitude;
    final longitude = widget.initialLongitude;
    _selection = hasValidPropertyCoordinates(latitude, longitude)
        ? LatLng(latitude!, longitude!)
        : _fallback;
    _startMapTimeout();
  }

  void _startMapTimeout() {
    _mapTimeout?.cancel();
    _mapTimeout=Timer(const Duration(seconds:25),() {
      if(mounted && !_styleLoaded) setState(()=>_styleFailed=true);
    });
  }
  void _retryMap() {
    setState(() { _mapAttempt++;_styleLoaded=false;_styleFailed=false;_controller=null; });
    _startMapTimeout();
  }
  @override
  void dispose() { _mapTimeout?.cancel();super.dispose(); }

  void _onMapCreated(AqerMapController controller) {
    if (_controller != null) {
      setState(() {
        _styleLoaded = false;
        _draggingPin = false;
        _panningMap = false;
        _previewingAddress = false;
      });
      _startMapTimeout();
    }
    _controller = controller;
  }

  void _onStyleLoaded() {
    if (!mounted) return;
    _mapTimeout?.cancel();
    setState(() {
      _styleLoaded = true;
      _styleFailed = false;
      _message = null;
    });
    WidgetsBinding.instance.addPostFrameCallback((_) => _syncPinToSelection());
  }

  Future<void> _syncPinToSelection() async {
    final controller = _controller;
    final box = _mapStackKey.currentContext?.findRenderObject();
    if (!_styleLoaded || _previewingAddress || controller == null || box is! RenderBox) return;
    try {
      final version = _pointVersion;
      final point = await controller.toScreenLocation(_selection);
      if (!mounted || version != _pointVersion || _controller != controller) return;
      final size = box.size;
      final logicalPoint = MapScreenCoordinateSpace.platformPixelsToLogical(
        point,
        MediaQuery.devicePixelRatioOf(context),
      );
      setState(() {
        _pinOffset = Offset(
          logicalPoint.dx.clamp(30.0, size.width - 30.0).toDouble(),
          logicalPoint.dy.clamp(64.0, size.height - 132.0).toDouble(),
        );
      });
    } catch (_) {
      if (!mounted || _controller != controller) return;
      setState(() => _pinOffset = null);
    }
  }

  void _onCameraIdle() {
    if (_draggingPin || _resolving || !_styleLoaded) return;
    if (!_panningMap) {
      unawaited(_syncPinToSelection());
      return;
    }
    _panningMap = false;
    final camera = _controller?.cameraPosition;
    if (!mounted || camera == null) return;
    setState(() {
      _selection = camera.target;
      _pinOffset = null;
      if (_previewingAddress) _message = 'راجع موقع الدبوس ثم أكد النقطة.';
      _previewingAddress = false;
    });
  }

  Offset _pinForSize(Size size) {
    return _pinOffset ?? Offset(size.width / 2, size.height / 2);
  }

  void _manualPointInteraction() {
    if (_resolving) return;
    ++_pointVersion;
    if (_pointMethod == 'gps') setState(() => _message = 'عدلت الدبوس يدويًا؛ دقة الهاتف لا تصف موضعه الجديد.');
    _pointMethod = 'manual'; _accuracyMetres = null; _reducedAccuracy = null;
  }

  void _onMapPan(PointerEvent _) {
    if (_resolving) return;
    _panningMap = true;
    _manualPointInteraction();
  }

  void _moveDraggedPin(DragUpdateDetails details, Size size) {
    if (_resolving) return;
    _manualPointInteraction();
    final box = _mapStackKey.currentContext?.findRenderObject();
    if (box is! RenderBox) return;
    final local = box.globalToLocal(details.globalPosition);
    setState(() {
      _draggingPin = true;
      _pinOffset = Offset(
        local.dx.clamp(30.0, size.width - 30.0).toDouble(),
        local.dy.clamp(64.0, size.height - 132.0).toDouble(),
      );
    });
  }

  Future<void> _commitDraggedPin(Size size) async {
    final controller = _controller;
    final pin = _pinForSize(size);
    if (controller == null) return;
    try {
      final version = _pointVersion;
      final location = await controller.toLatLng(
        MapScreenCoordinateSpace.logicalToPlatformPixels(
          pin,
          MediaQuery.devicePixelRatioOf(context),
        ),
      );
      if (!mounted || version != _pointVersion || _controller != controller) return;
      setState(() {
        _selection = location;
        _draggingPin = false;
        _previewingAddress = false;
        _message = 'تم نقل الدبوس. يمكنك سحبه مرة أخرى أو تحريك الخريطة.';
      });
    } catch (_) {
      if (!mounted || _controller != controller) return;
      setState(() {
        _draggingPin = false;
        _message = 'تعذر تثبيت الدبوس في هذا الموضع. حاول مرة أخرى.';
      });
    }
  }

  Future<void> _moveToCurrentLocation() async {
    if (_locating || _resolving || _draggingPin) return;
    final version = ++_pointVersion;
    setState(() => _locating = true);
    try {
      final position = await ref.read(propertyCurrentLocationProvider)();
      final location = LatLng(position.latitude, position.longitude);
      if (!mounted || version != _pointVersion) return;
      setState(() {
        _panningMap = false;
        _previewingAddress = false;
        _pointMethod = 'gps'; _accuracyMetres = position.accuracyMetres; _reducedAccuracy = position.reducedAccuracy;
        _selection = location;
        _pinOffset = null;
        _message = position.accuracyLabel;
      });
      await _controller
          ?.animateCamera(CameraUpdate.newLatLngZoom(location, 16));
    } on PlatformException catch (error) {
      if (!mounted || version != _pointVersion) return;
      final opened = await ref.read(propertyLocationSettingsProvider)(error.code);
      if (!mounted || version != _pointVersion) return;
      setState(() => _message = opened
        ? 'بعد تفعيل الموقع، اضغط على زر موقعي الحالي مجددًا.'
        : error.message ?? 'تعذر تحديد الموقع. يمكنك اختيار النقطة يدويًا.');
    } catch (_) {
      if (mounted) {
        setState(() => _message = 'تعذر الحصول على موقع الهاتف الآن.');
      }
    } finally { if(mounted)setState(()=>_locating=false); }
  }

  Future<void> _selectGovernorate() async {
    final controller = _controller;
    final version = _pointVersion;
    if (controller == null || !_styleLoaded || _locating || _resolving || _draggingPin) return;
    final area = await AppBottomSheet.show<Object>(
      context,
      builder: (sheetContext) => Consumer(builder: (context, ref, child) {
        final locations = ref.watch(homeLocationsProvider);
        final choices = <String, HomeLocation>{
          for (final row in locations.asData?.value ?? const <HomeLocation>[])
            if (hasValidPropertyCoordinates(row.latitude, row.longitude))
              (row.governorateCode ?? row.label): row,
        };
        return GovernoratePickerSheet<String>(
          optionKeyPrefix: 'listing-map-area',
          options: {for (final entry in choices.entries) entry.key: entry.value.label},
          value: _lastPreviewGovernorate,
          otherAction: ListTile(
            key: const ValueKey('listing-map-find-address'),
            leading: const Icon(Icons.search),
            title: const AppText('انتقل إلى حي أو عنوان'),
            onTap: () => Navigator.of(sheetContext).pop('address'),
          ),
          unavailable: locations.when(
            loading: () => const Center(child: CircularProgressIndicator()),
            error: (_, __) => Center(child: TextButton(
              onPressed: () => ref.invalidate(homeLocationsProvider),
              child: const AppText('إعادة تحميل المحافظات'),
            )),
            data: (_) => null,
          ),
          onApply: (selected) => Navigator.of(sheetContext).pop(choices[selected]),
        );
      }),
    );
    if (!mounted || area == null || version != _pointVersion || _controller != controller) return;
    if (area == 'address') {
      await _findAddress();
      return;
    }
    if (area is! HomeLocation) return;

    final changeVersion = ++_pointVersion;
    setState(() {
      _previewingAddress = true;
      _panningMap = false;
      _pinOffset = null;
      _message = 'حرّك الدبوس على موقع العقار لتأكيده.';
    });
    try {
      await controller.animateCamera(CameraUpdate.newLatLngZoom(
        LatLng(area.latitude, area.longitude), 13,
      ));
      if (mounted && _controller == controller && changeVersion == _pointVersion) {
        _lastPreviewGovernorate = area.governorateCode ?? area.label;
      }
    } catch (_) {
      if (!mounted || _controller != controller || changeVersion != _pointVersion) return;
      setState(() {
        _previewingAddress = false;
        _message = 'تعذّر فتح المحافظة على الخريطة. حاول مرة أخرى.';
      });
      await _syncPinToSelection();
    }
  }

  Future<void> _findAddress() async {
    final controller = _controller;
    if (controller == null || !_styleLoaded || _locating || _resolving || _draggingPin) return;
    final version = _pointVersion;
    final address = await showMapAddressSearch(context, useGoogle: controller.usesGoogle);
    if (address == null || !mounted || _controller != controller || version != _pointVersion) return;
    setState(() {
      _previewingAddress = true;
      _panningMap = false;
      _pinOffset = null;
      _googleAddressUsed = _googleAddressUsed || address.google;
      _message = 'حرّك الدبوس على موقع العقار لتأكيده.';
    });
    try {
      await controller.animateCamera(CameraUpdate.newLatLngZoom(
        LatLng(address.latitude, address.longitude), address.zoom + 1,
      ));
    } catch (_) {
      if (!mounted || _controller != controller || version != _pointVersion) return;
      setState(() {
        _previewingAddress = false;
        _message = 'تعذّر فتح المكان على الخريطة. حاول مرة أخرى.';
      });
      await _syncPinToSelection();
    }
  }

  Future<void> _confirm() async {
    if (_resolving || _locating || _draggingPin || _previewingAddress) return;
    final needsProjection = _panningMap;
    var selection = _selection;
    setState(() {
      _resolving = true;
      _message = needsProjection
          ? 'جارٍ تثبيت الدبوس…'
          : 'ثبّتنا النقطة. نجلب اقتراح العنوان…';
    });

    if (needsProjection) {
      // Native camera idle may arrive after the tap. Read the coordinates
      // under the visible pin from the renderer before using the saved point.
      final controller = _controller;
      final box = _mapStackKey.currentContext?.findRenderObject();
      try {
        if (controller == null || box is! RenderBox || !box.hasSize) {
          throw StateError('Map pin projection is unavailable.');
        }
        selection = await controller
            .toLatLng(MapScreenCoordinateSpace.logicalToPlatformPixels(
              _pinForSize(box.size),
              MediaQuery.devicePixelRatioOf(context),
            ))
            .timeout(const Duration(seconds: 2));
        if (!mounted) return;
        if (_controller != controller ||
            !hasValidPropertyCoordinates(
                selection.latitude, selection.longitude)) {
          throw StateError('Map pin changed while confirming.');
        }
        setState(() => _message = 'ثبّتنا النقطة. نجلب اقتراح العنوان…');
      } catch (_) {
        if (mounted) {
          setState(() {
            _resolving = false;
            _message = 'تعذر تثبيت الدبوس في هذا الموضع. حاول مرة أخرى.';
          });
        }
        return;
      }
    }

    var address = const PropertyLocationAddress();
    final lookup = widget.reverseLookup;
    if (lookup != null) {
      try {
        address = await lookup(selection.latitude, selection.longitude)
          .timeout(const Duration(seconds: 8));
      } catch (_) {
        address = const PropertyLocationAddress();
      }
    }

    if (!mounted) return;
    Navigator.of(context).pop(
      PropertyLocationSelection(
        latitude: selection.latitude,
        longitude: selection.longitude,
        address: address, accuracyMetres: _accuracyMetres, reducedAccuracy: _reducedAccuracy, method: _pointMethod,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return AppDirectionality(

      child: Scaffold(
        appBar: AppBar(
          title: Text(widget.title),
          centerTitle: true,
        ),
        body: LayoutBuilder(
          builder: (context, constraints) {
            final size = Size(constraints.maxWidth, constraints.maxHeight);
            final pin = _pinForSize(size);
            return Stack(
              key: _mapStackKey,
              children: [
                Positioned.fill(
                  child: Listener(
                    onPointerMove: _onMapPan,
                    onPointerPanZoomUpdate: _onMapPan,
                    onPointerSignal: _onMapPan,
                    child: IgnorePointer(ignoring: _resolving || _draggingPin, child: AqerMap(
                    key:ValueKey(_mapAttempt),
                    initialCameraPosition:
                        CameraPosition(target: _selection, zoom: widget.initialZoom),
                    onMapCreated: _onMapCreated,
                    onStyleLoadedCallback: _onStyleLoaded,
                    onCameraIdle: _onCameraIdle,
                    rememberCameraAcrossRenderers: !_googleAddressUsed,
                    minMaxZoomPreference: const MinMaxZoomPreference(3, 19),
                    rotateGesturesEnabled: true,
                    tiltGesturesEnabled: true,
                  ))),
                ),
                PositionedDirectional(
                  start: 14,
                  end: 14,
                  top: 14,
                  child: IgnorePointer(
                    child: Card(
                      elevation: 3,
                      child: Padding(
                        padding: const EdgeInsets.symmetric(
                          horizontal: 14,
                          vertical: 12,
                        ),
                        child: Row(
                          children: [
                            const EbrokerIcon(Icons.pin_drop_outlined, color: AppTheme.brand),
                            const SizedBox(width: 10),
                            Expanded(
                              child: AppText(
                                _styleLoaded
                                    ? 'اسحب الدبوس أو حرّك الخريطة حتى يشير إلى موقع العقار.'
                                    : _styleFailed ? 'تعذر تحميل الخريطة. أعد المحاولة عند توفر الشبكة.' : 'جارٍ تحميل الخريطة…',
                                style: const TextStyle(
                                  fontWeight: FontWeight.w700,
                                ),
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                  ),
                ),
                if (_styleFailed) Positioned.fill(child:Center(child:SingleChildScrollView(padding:const EdgeInsets.all(24),
                  child:Card(child:Padding(padding:const EdgeInsets.all(20),child:Column(mainAxisSize:MainAxisSize.min,children:[
                    const AppText('لن يتغير موقع العقار حتى تؤكد اختيارك. يمكنك الرجوع أو إعادة تحميل الخريطة.'),
                    TextButton.icon(onPressed:_retryMap,icon:const Icon(Icons.refresh),label:const AppText('إعادة تحميل الخريطة')),
                  ])))))),
                if (_styleLoaded) ...[
                  Positioned(
                    left: pin.dx - 24,
                    top: pin.dy - 24,
                    child: IgnorePointer(
                      child: EbrokerIcon(
                        Icons.center_focus_strong,
                        size: 48,
                        color: AppTheme.brand.withValues(alpha: 0.38),
                      ),
                    ),
                  ),
                  Positioned(
                    left: pin.dx - 31,
                    top: pin.dy - 62,
                    child: GestureDetector(
                      behavior: HitTestBehavior.opaque,
                      onPanStart: _resolving ? null : (_) => setState(() => _draggingPin = true),
                      onPanUpdate: (details) => _moveDraggedPin(details, size),
                      onPanEnd: (_) => _commitDraggedPin(size),
                      onPanCancel: () {
                        setState(() => _draggingPin = false);
                        unawaited(_syncPinToSelection());
                      },
                      child: Container(
                        width: 62,
                        height: 68,
                        alignment: Alignment.topCenter,
                        decoration: BoxDecoration(
                          color: Colors.white.withValues(alpha: 0.96),
                          shape: BoxShape.circle,
                          boxShadow: const [
                            BoxShadow(
                              blurRadius: 10,
                              offset: Offset(0, 4),
                              color: Color(0x33000000),
                            ),
                          ],
                        ),
                        child: const Padding(
                          padding: EdgeInsets.only(top: 5),
                          child: EbrokerIcon(
                            Icons.location_on_rounded,
                            size: 52,
                            color: AppTheme.brand,
                          ),
                        ),
                      ),
                    ),
                  ),
                ],
                PositionedDirectional(
                  start: 14,
                  end: 14,
                  bottom: 18,
                  child: PropertyLocationPickerControls(
                    maxHeight: (constraints.maxHeight - 36).clamp(0.0, double.infinity).toDouble(),
                    onChooseGovernorate: _mapControlsEnabled ? _selectGovernorate : null,
                    onLocate: _mapControlsEnabled ? _moveToCurrentLocation : null,
                    mapLayers: AqerMapLayerButton(
                      key: const ValueKey('listing-map-layers'),
                      enabled: _mapControlsEnabled && _controller?.usesGoogle == true,
                    ),
                    onConfirm: _mapControlsEnabled && !_previewingAddress ? _confirm : null,
                    message: _message,
                    resolving: _resolving,
                  ),
                ),
              ],
            );
          },
        ),
      ),
    );
  }

  bool get _mapControlsEnabled => _styleLoaded && !_resolving && !_locating && !_draggingPin;
}


/// Keeps the location action above its intrinsic confirmation card. Large text
/// can scroll the bounded panel instead of covering either action.
class PropertyLocationPickerControls extends StatelessWidget {
  const PropertyLocationPickerControls({
    required this.maxHeight,
    this.onChooseGovernorate,
    this.onLocate,
    this.onConfirm,
    this.mapLayers,
    this.message,
    this.resolving = false,
    super.key,
  });

  final double maxHeight;
  final VoidCallback? onChooseGovernorate;
  final VoidCallback? onLocate;
  final VoidCallback? onConfirm;
  final Widget? mapLayers;
  final String? message;
  final bool resolving;

  @override
  Widget build(BuildContext context) => ConstrainedBox(
    constraints: BoxConstraints(maxHeight: maxHeight),
    child: SingleChildScrollView(
      key: const ValueKey('property-picker-controls-scroll'),
      reverse: true,
      child: SafeArea(top: false, child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Align(alignment: Alignment.centerLeft, child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              AqerMapControlSurface(child: IconButton(
                key: const ValueKey('listing-map-governorate'),
                tooltip: 'تغيير المحافظة',
                onPressed: onChooseGovernorate,
                icon: const Icon(Icons.language),
              )),
              const SizedBox(height: 8),
              AqerMapControlSurface(child: Semantics(
                label: 'موقعي الحالي', button: true,
                enabled: onLocate != null, onTap: onLocate,
                excludeSemantics: true,
                child: IconButton(
                  key: const ValueKey('property-picker-current-location'),
                  tooltip: 'موقعي الحالي',
                  onPressed: onLocate,
                  icon: const Icon(Icons.near_me_outlined),
                ),
              )),
              if (mapLayers != null) ...[
                const SizedBox(height: 8),
                AqerMapControlSurface(child: mapLayers!),
              ],
            ],
          )),
          const SizedBox(height: 12),
          Card(
            key: const ValueKey('property-picker-confirmation-card'),
            elevation: 5, margin: EdgeInsets.zero,
            child: Padding(padding: const EdgeInsets.all(12), child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (message != null) ...[
                  Text(message!, textAlign: TextAlign.center,
                    style: const TextStyle(fontWeight: FontWeight.w700)),
                  const SizedBox(height: 8),
                ] else
                  const AppText('أكد النقطة ثم راجع اقتراح المحافظة والمدينة والمديرية والحي والشارع. تبقى الحقول قابلة للتعديل.',
                    textAlign: TextAlign.center),
                EbrokerFilledButton.icon(
                  onPressed: onConfirm,
                  icon: resolving
                    ? const SizedBox.square(dimension: 18,
                        child: CircularProgressIndicator(strokeWidth: 2))
                    : const EbrokerIcon(Icons.check_circle_outline),
                  label: Padding(padding: const EdgeInsets.symmetric(vertical: 12),
                    child: AppText(resolving ? 'جارٍ قراءة العنوان…' : 'تأكيد هذا الموقع')),
                ),
              ],
            )),
          ),
        ],
      )),
    ),
  );
}
