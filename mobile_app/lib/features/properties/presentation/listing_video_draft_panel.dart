import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'dart:async';
import 'dart:io';
import 'dart:math' as math;

import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/auth_controller.dart';
import '../data/listing_video_repository.dart';
import '../domain/listing_account_draft.dart';
import 'property_video_section.dart';

class ListingVideoDraftPanel extends ConsumerStatefulWidget {
  const ListingVideoDraftPanel({
    super.key,
    required this.draftKey,
    required this.limits,
    required this.local,
    required this.remote,
    required this.offline,
    required this.disabled,
    required this.onLocal,
    required this.onRemote,
  });

  final String draftKey;
  final Map<String, dynamic> limits;
  final Map<String, dynamic>? local, remote;
  final bool offline, disabled;
  final Future<bool> Function(Map<String, dynamic>?) onLocal;
  final ValueChanged<Map<String, dynamic>?> onRemote;

  @override
  ConsumerState<ListingVideoDraftPanel> createState() =>
      _ListingVideoDraftPanelState();
}

class _ListingVideoDraftPanelState extends ConsumerState<ListingVideoDraftPanel>
    with WidgetsBindingObserver {
  static const _native = MethodChannel('real_estate/video');
  late final int? _actor = ref.read(authControllerProvider).asData?.value?.id;
  late final int _epoch = Stage6SecureSessionStore.instance.sessionEpoch;
  Timer? _poll;
  CancelToken? _transfer;
  String? _operation, _error;
  double? _progress;
  RangeValues? _range;
  bool _foreground = true;
  bool _refreshing = false;

  bool get _valid =>
      mounted &&
      _actor != null &&
      _epoch == Stage6SecureSessionStore.instance.sessionEpoch;
  int get _maxBytes => (widget.limits['max_bytes'] as num).toInt();
  int get _maxMs => (widget.limits['max_seconds'] as num).toInt() * 1000;
  ListingVideoRepository get _repository =>
      ref.read(listingVideoRepositoryProvider);
  bool get _processing =>
      ['received', 'processing'].contains(widget.remote?['state']);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _native.setMethodCallHandler((call) async {
      if (_valid &&
          call.method == 'progress' &&
          _operation == 'prepare' &&
          call.arguments is num) {
        setState(
          () => _progress = (call.arguments as num).toDouble().clamp(0.0, 1.0),
        );
      }
    });
    _schedulePoll();
  }

  @override
  void didUpdateWidget(ListingVideoDraftPanel oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.local?['key'] != widget.local?['key']) _range = null;
    if (oldWidget.remote?['state'] != widget.remote?['state'] ||
        oldWidget.offline != widget.offline) {
      _schedulePoll();
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    _foreground = state == AppLifecycleState.resumed;
    if (state == AppLifecycleState.paused) {
      _transfer?.cancel();
      if (_operation == 'prepare') unawaited(_cancelPreparation());
    }
    _schedulePoll();
  }

  Future<void> _cancelPreparation() async {
    try {
      await _native.invokeMethod<void>('cancelPrepare');
    } on PlatformException {
      /* Source retained. */
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _poll?.cancel();
    _transfer?.cancel();
    if (_operation == 'prepare') unawaited(_cancelPreparation());
    _native.setMethodCallHandler(null);
    super.dispose();
  }

  void _schedulePoll() {
    _poll?.cancel();
    if (_foreground && !widget.offline && _processing) {
      _poll = Timer(const Duration(seconds: 8), () => unawaited(_refresh()));
    }
  }

  Future<void> _refresh() async {
    if (!_valid || _refreshing || widget.offline) return;
    _refreshing = true;
    try {
      final row = await _repository.status(widget.draftKey);
      if (_valid) widget.onRemote(row);
    } catch (_) {
      // Preserve the last private draft checkpoint while offline.
    } finally {
      _refreshing = false;
      if (_valid) _schedulePoll();
    }
  }

  void _start(String operation) => setState(() {
    _operation = operation;
    _error = null;
    _progress = null;
  });

  void _finish() {
    if (_valid) setState(() => _operation = null);
  }

  Future<void> _store(Map<String, dynamic>? clip) async {
    final oldPath = widget.local?['path'];
    final saved = await widget.onLocal(clip);
    if (!_valid) return;
    if (!saved) {
      setState(
        () => _error =
            'بقي الملف على الجهاز. تعذّر حفظ مرجع المسودة؛ حاول حفظ المسودة من جديد.',
      );
    } else if (oldPath is String && oldPath != clip?['path']) {
      try {
        await _native.invokeMethod<void>('deleteVideo', {
          'path': oldPath,
          'actor': _actor,
        });
      } on PlatformException {
        /* Private scratch expires. */
      }
    }
  }

  Future<void> _pick({bool record = false}) async {
    _start('pick');
    try {
      final result = await _native.invokeMapMethod<String, dynamic>(
        record ? 'recordVideo' : 'pickVideo',
        {'seconds': _maxMs ~/ 1000, 'actor': _actor},
      );
      if (_valid && result != null) {
        await _store({...result, 'key': newListingDraftKey()});
      }
    } on PlatformException catch (error) {
      if (_valid) {
        setState(() => _error = error.code == 'VIDEO_PERMISSION_DENIED'
            ? 'لم يُتح التصوير. يمكنك اختيار فيديو من الجهاز.'
            : 'تعذّر فتح الفيديو أو نسخه. تحقق من مساحة الجهاز أو اختر ملفًا آخر.');
      }
    } on MissingPluginException {
      if (_valid) setState(() => _error = 'تعذّر فتح منتقي الفيديو على هذا الجهاز.');
    } finally {
      _finish();
    }
  }

  Future<void> _prepare(Map<String, dynamic> clip, RangeValues range) async {
    _start('prepare');
    try {
      final result = await _native
          .invokeMapMethod<String, dynamic>('prepareVideo', {
            'path': clip['path'],
            'actor': _actor,
            'start_ms': range.start.round(),
            'end_ms': range.end.round(),
            'max_bytes': _maxBytes,
          });
      if (_valid && result != null) {
        await _store({...result, 'key': newListingDraftKey()});
      }
    } catch (_) {
      if (_valid) {
        setState(
          () => _error =
              'تعذّر تجهيز المقطع. بقي الأصل في المسودة ويمكنك المحاولة أو اختيار ملف مناسب.',
        );
      }
    } finally {
      _finish();
    }
  }

  Future<void> _upload(Map<String, dynamic> clip) async {
    _start('upload');
    final transfer = _transfer = CancelToken();
    try {
      var key = clip['key'] as String;
      if (widget.remote?['state'] == 'expired' &&
          widget.remote?['file_key'] == key) {
        key = newListingDraftKey();
        await _store({...clip, 'key': key});
        if (!_valid || transfer.isCancelled) return;
      }
      final row = await _repository.upload(
        widget.draftKey,
        key,
        File(clip['path'] as String),
        clip['mime'] as String,
        clip['duration_ms'] as int,
        transfer,
        (sent, total) {
          if (_valid && total > 0) {
            setState(() => _progress = (sent / total).clamp(0.0, 1.0));
          }
        },
      );
      if (!_valid) return;
      widget.onRemote(row);
      await _store(null);
    } catch (_) {
      if (_valid) {
        setState(
          () => _error = transfer.isCancelled
              ? 'أُوقف الرفع. يمكنك استئنافه من المسودة.'
              : 'تعذّر استكمال الرفع. احتفظنا بالمقطع؛ أعد المحاولة لاستئنافه.',
        );
        await _refresh();
      }
    } finally {
      _transfer = null;
      _finish();
    }
  }

  Future<void> _remoteAction(String id, {required bool retry}) async {
    _start(retry ? 'retry' : 'remove');
    try {
      if (retry) {
        final row = await _repository.retry(widget.draftKey, id);
        if (_valid) widget.onRemote(row);
      } else {
        await _repository.remove(widget.draftKey, id);
        if (_valid) await _refresh();
      }
    } catch (_) {
      if (_valid) {
        setState(
          () => _error =
              'تعذّر تعديل الفيديو. تحقق من الاتصال أو اختر فيديو بديلًا.',
        );
      }
    } finally {
      _finish();
    }
  }

  String _size(int bytes) =>
      '${(bytes / (1024 * 1024)).toStringAsFixed(1)} MiB';

  @override
  Widget build(BuildContext context) {
    if (kIsWeb ||
        ![
          TargetPlatform.android,
          TargetPlatform.iOS,
        ].contains(defaultTargetPlatform)) {
      return const SizedBox.shrink();
    }
    final clip = widget.local, remote = widget.remote;
    final length = (clip?['duration_ms'] as num?)?.toInt() ?? 0;
    final bytes = (clip?['bytes'] as num?)?.toInt() ?? 0;
    final dimensions = [
      (clip?['width'] as num?)?.toInt() ?? 0,
      (clip?['height'] as num?)?.toInt() ?? 0,
    ]..sort();
    final wanted =
        _range ?? RangeValues(0, math.min(length, _maxMs).toDouble());
    final cut = wanted.start > 0 || wanted.end < length;
    final canUpload =
        clip != null &&
        (widget.limits['types'] as List? ?? const []).contains(clip['mime']) &&
        length >= 250 &&
        length <= _maxMs &&
        bytes > 0 &&
        bytes <= _maxBytes &&
        !cut;
    final recommend =
        dimensions.first > 720 ||
        dimensions.last > 1280 ||
        bytes > 16 * 1024 * 1024;
    final idle = _operation == null && !widget.disabled;
    return AppSurface(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          AppText('فيديو الإعلان', style: Theme.of(context).textTheme.titleMedium),
          Text(
            'مقطع واحد حتى ${_maxMs ~/ 1000} ثانية و${_size(_maxBytes)} بعد التجهيز.',
          ),
          Wrap(
            spacing: 8,
            children: [
              TextButton(
                onPressed: idle ? () => _pick() : null,
                child: Text(
                  clip != null || remote != null
                      ? 'استبدال الفيديو'
                      : 'اختر فيديو',
                ),
              ),
              TextButton(
                onPressed: idle ? () => _pick(record: true) : null,
                child: const AppText('صوّر فيديو'),
              ),
            ],
          ),
          if (clip != null) ...[
            Text(
              '${(length / 1000).toStringAsFixed(1)} ثانية · ${_size(bytes)}',
            ),
            PropertyVideoSection(
              video: const {},
              localPath: clip['path'] as String?,
            ),
            if (length > 1000)
              RangeSlider(
                min: 0,
                max: length.toDouble(),
                values: wanted,
                labels: RangeLabels(
                  '${(wanted.start / 1000).round()} ث',
                  '${(wanted.end / 1000).round()} ث',
                ),
                onChanged: idle
                    ? (range) => setState(() => _range = range)
                    : null,
              ),
            if (cut)
              Text(
                'المدة المختارة ${((wanted.end - wanted.start) / 1000).toStringAsFixed(1)} ثانية',
              ),
            if (recommend && canUpload)
              const AppText(
                'تجهيز نسخة أخف يقلّل بيانات الرفع. يمكنك أيضًا رفع الأصل بالحجم الموضّح.',
              ),
            Wrap(
              spacing: 8,
              children: [
                TextButton(
                  onPressed:
                      idle &&
                          wanted.end - wanted.start >= 250 &&
                          wanted.end - wanted.start <= _maxMs
                      ? () => _prepare(clip, wanted)
                      : null,
                  child: Text(cut ? 'قص المقطع وتجهيزه' : 'تجهيز نسخة أخف'),
                ),
                TextButton(
                  onPressed: idle && canUpload && !widget.offline
                      ? () => _upload(clip)
                      : null,
                  child: Text(
                    remote?['file_key'] == clip['key']
                        ? 'استئناف رفع ${_size(bytes)}'
                        : 'رفع ${_size(bytes)}',
                  ),
                ),
                TextButton(
                  onPressed: idle ? () => _store(null) : null,
                  child: const AppText('إزالة المقطع من الجهاز'),
                ),
              ],
            ),
          ],
          if (_operation == 'prepare' || _operation == 'upload') ...[
            Text(
              _operation == 'prepare'
                  ? 'جارٍ تجهيز المقطع'
                  : 'جارٍ رفع الفيديو',
            ),
            LinearProgressIndicator(value: _progress),
            TextButton(
              onPressed: () => _operation == 'prepare'
                  ? _cancelPreparation()
                  : _transfer?.cancel(),
              child: const AppText('إيقاف وحفظ المسودة'),
            ),
          ],
          if (remote != null) ...[
            Text(switch (remote['state']) {
              'issued' => 'رفع الفيديو غير مكتمل',
              'received' || 'processing' => 'جارٍ تجهيز نسخة المشاهدة',
              'ready' => switch (remote['review']) {
                'approved' => 'معتمد للمشاهدة',
                'rejected' => 'أُعيد الفيديو للتصحيح',
                _ => 'جاهز للإرسال للمراجعة',
              },
              'failed' => 'تعذّرت معالجة الفيديو',
              _ => 'حالة الفيديو غير متاحة',
            }),
            if (remote['state'] == 'ready' && clip == null)
              PropertyVideoSection(video: remote, authenticated: true),
            Wrap(
              spacing: 8,
              children: [
                if (_processing)
                  TextButton(
                    onPressed: idle && !widget.offline ? _refresh : null,
                    child: const AppText('حدّث الحالة'),
                  ),
                if (remote['state'] == 'failed')
                  TextButton(
                    onPressed: idle && !widget.offline
                        ? () =>
                              _remoteAction(remote['id'] as String, retry: true)
                        : null,
                    child: const AppText('أعد المعالجة'),
                  ),
                TextButton(
                  onPressed: idle && !widget.offline
                      ? () =>
                            _remoteAction(remote['id'] as String, retry: false)
                      : null,
                  child: const AppText('إزالة الفيديو المرفوع'),
                ),
              ],
            ),
          ],
          if (_error != null) Semantics(liveRegion: true, child: Text(_error!)),
        ],
      ),
    );
  }
}
