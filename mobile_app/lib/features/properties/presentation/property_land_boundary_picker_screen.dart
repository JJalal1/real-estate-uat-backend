
import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:maplibre_gl/maplibre_gl.dart';

import '../../map/presentation/aqer_map.dart';

class PropertyLandBoundarySelection {
  const PropertyLandBoundarySelection(this.points);

  final List<LatLng> points;

  Map<String, dynamic> get geoJson => <String, dynamic>{
        'type': 'Polygon',
        'coordinates': <dynamic>[
          <dynamic>[
            ...points.map((point) => <double>[point.longitude, point.latitude]),
            if (points.isNotEmpty)
              <double>[points.first.longitude, points.first.latitude],
          ],
        ],
      };
}

class PropertyLandBoundaryPickerScreen extends StatefulWidget {
  const PropertyLandBoundaryPickerScreen({
    super.key,
    required this.initialLatitude,
    required this.initialLongitude,
    this.initialBoundary,
  });

  final double initialLatitude;
  final double initialLongitude;
  final Map<String, dynamic>? initialBoundary;

  @override
  State<PropertyLandBoundaryPickerScreen> createState() =>
      _PropertyLandBoundaryPickerScreenState();
}

class _PropertyLandBoundaryPickerScreenState
    extends State<PropertyLandBoundaryPickerScreen> {
  AqerMapController? _map;
  bool _styleLoaded = false;
  Future<void> _drawing = Future<void>.value();
  int _drawingRevision = 0;
  late final List<LatLng> _points;

  @override
  void initState() {
    super.initState();
    _points = _decode(widget.initialBoundary);
  }

  List<LatLng> _decode(Map<String, dynamic>? value) {
    final coordinates = value?['coordinates'];
    if (coordinates is! List ||
        coordinates.isEmpty ||
        coordinates.first is! List) {
      return <LatLng>[];
    }
    final ring = coordinates.first as List;
    final points = <LatLng>[];
    for (final raw in ring) {
      if (raw is! List || raw.length < 2) continue;
      final lon = (raw[0] as num?)?.toDouble();
      final lat = (raw[1] as num?)?.toDouble();
      if (lat == null || lon == null) continue;
      final point = LatLng(lat, lon);
      if (points.isEmpty ||
          points.last.latitude != point.latitude ||
          points.last.longitude != point.longitude) {
        points.add(point);
      }
    }
    if (points.length > 1 &&
        points.first.latitude == points.last.latitude &&
        points.first.longitude == points.last.longitude) {
      points.removeLast();
    }
    return points;
  }

  void _onMapCreated(AqerMapController controller) {
    _styleLoaded = false;
    _map = controller;
  }

  void _onStyleLoaded() {
    _styleLoaded = true;
    _syncDrawing();
  }

  void _onMapClick(LatLng point) {
    if (!_styleLoaded) return;
    setState(() => _points.add(point));
    _syncDrawing();
  }

  void _syncDrawing() {
    final map = _map;
    if (map == null || !_styleLoaded) return;
    final revision = ++_drawingRevision;
    final points = List<LatLng>.of(_points);
    _drawing = _drawing.then((_) async {
      if (!mounted || _map != map || revision != _drawingRevision) return;
      await _paintDrawing(map, points);
    });
  }

  Future<void> _paintDrawing(AqerMapController map, List<LatLng> points) async {
    try {
      await map.clearFills();
      await map.clearLines();
      await map.clearCircles();
      for (final point in points) {
        await map.addCircle(CircleOptions(
          geometry: point,
          circleRadius: 6,
          circleColor: '#0B8A55',
          circleStrokeColor: '#FFFFFF',
          circleStrokeWidth: 2,
        ));
      }
      if (points.length >= 2) {
        final line =
            points.length >= 3 ? <LatLng>[...points, points.first] : points;
        await map.addLine(LineOptions(
          geometry: line,
          lineColor: '#0B8A55',
          lineWidth: 3,
        ));
      }
      if (points.length >= 3) {
        await map.addFill(FillOptions(
          geometry: <List<LatLng>>[
            <LatLng>[...points, points.first],
          ],
          fillColor: '#95D5B2',
          fillOpacity: 0.30,
        ));
      }
    } catch (_) {
      // Backend geometry validation remains authoritative.
    }
  }

  void _undo() {
    if (_points.isEmpty) return;
    setState(() => _points.removeLast());
    _syncDrawing();
  }

  void _clear() {
    if (_points.isEmpty) return;
    setState(_points.clear);
    _syncDrawing();
  }

  void _confirm() {
    if (_points.length < 3) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: AppText('حدد ثلاث زوايا على الأقل لحدود الأرض.')),
      );
      return;
    }
    Navigator.of(context)
        .pop(PropertyLandBoundarySelection(List.unmodifiable(_points)));
  }

  @override
  Widget build(BuildContext context) {
    final center = LatLng(widget.initialLatitude, widget.initialLongitude);
    return AppDirectionality(

      child: Scaffold(
        appBar: AppBar(
          title: const AppText('رسم حدود الأرض'),
          actions: [
            IconButton(
              tooltip: 'تراجع عن آخر نقطة',
              onPressed: _points.isEmpty ? null : _undo,
              icon: const EbrokerIcon(Icons.undo_rounded),
            ),
            IconButton(
              tooltip: 'مسح الحدود',
              onPressed: _points.isEmpty ? null : _clear,
              icon: const EbrokerIcon(Icons.delete_outline_rounded),
            ),
          ],
        ),
        body: Stack(
          children: [
            Positioned.fill(
              child: AqerMap(
                initialCameraPosition: CameraPosition(target: center, zoom: 17),
                onMapCreated: _onMapCreated,
                onStyleLoadedCallback: _onStyleLoaded,
                onMapClick: _onMapClick,
                rotateGesturesEnabled: false,
                tiltGesturesEnabled: false,
                minMaxZoomPreference: const MinMaxZoomPreference(4, 20),
              ),
            ),
            PositionedDirectional(
              start: 14,
              end: 14,
              top: 14,
              child: Card(
                child: Padding(
                  padding: const EdgeInsets.all(12),
                  child: AppText(
                    _points.isEmpty
                        ? 'اضغط على زوايا الأرض بالترتيب. لا تعتمد على الدبوس وحده.'
                        : 'تم تحديد ${_points.length} نقطة. أكمل محيط الأرض ثم أكد الحدود.',
                    textAlign: TextAlign.center,
                    style: const TextStyle(fontWeight: FontWeight.w700),
                  ),
                ),
              ),
            ),
            PositionedDirectional(
              start: 14,
              end: 14,
              bottom: 18,
              child: SafeArea(
                top: false,
                child: EbrokerFilledButton.icon(
                  onPressed: _points.length >= 3 ? _confirm : null,
                  icon: const EbrokerIcon(Icons.check_circle_outline),
                  label: const Padding(
                    padding: EdgeInsets.symmetric(vertical: 14),
                    child: AppText('اعتماد حدود الأرض'),
                  ),
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
