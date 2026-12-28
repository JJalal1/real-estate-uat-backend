import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_client.dart';
import '../../../core/network/private_acceptance.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../account/data/auth_controller.dart';
import '../data/listing_video_repository.dart';
import '../data/private_acceptance_video.dart';

/// Native video is mounted only on play, then disposed with the route,
/// credentials or lifecycle. The poster is an ordinary bounded network image.
class PropertyVideoSection extends ConsumerStatefulWidget {
  const PropertyVideoSection({
    required this.video,
    this.authenticated = false,
    this.localPath,
    this.onReport,
    super.key,
  });
  final Map<String, dynamic> video;
  final bool authenticated;
  final String? localPath;
  final VoidCallback? onReport;

  @override
  ConsumerState<PropertyVideoSection> createState() =>
      _PropertyVideoSectionState();
}

class _PropertyVideoSectionState extends ConsumerState<PropertyVideoSection>
    with WidgetsBindingObserver {
  Map<String, Object>? _playing;
  bool _waiting = false;
  bool _failed = false;
  int _generation = 0;
  Future<List<int>>? _poster;
  CancelToken? _posterRequest;
  PrivateAcceptanceVideo? _privateVideo;

  bool get _networkPoster => widget.authenticated || ref.read(privateAcceptanceProvider) != null;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _readPoster();
    ref.listenManual(
      authControllerProvider.select((state) => state.asData?.value?.id),
      (before, after) {
        if ((_networkPoster || widget.localPath != null) && before != after) {
          setState(() {
            _release();
            _posterRequest?.cancel();
            _poster = null;
          });
        }
      },
    );
  }

  void _readPoster() {
    _posterRequest?.cancel();
    _poster = null;
    final uri = _approved(widget.video['poster_url']?.toString());
    if (_networkPoster && uri != null) {
      final cancel = _posterRequest = CancelToken();
      _poster = ref.read(listingVideoRepositoryProvider).poster(uri, cancel, authenticated: widget.authenticated);
    }
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (ModalRoute.isCurrentOf(context) == false) _release();
  }

  @override
  void didUpdateWidget(PropertyVideoSection oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.video['id'] != widget.video['id'] ||
        widget.localPath != oldWidget.localPath ||
        widget.authenticated != oldWidget.authenticated) {
      _release();
      _readPoster();
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state != AppLifecycleState.resumed && (_playing != null || _waiting)) {
      setState(_release);
    }
  }

  void _release() {
    _generation++;
    _privateVideo?.close();
    _privateVideo = null;
    _playing = null;
    _waiting = false;
  }

  @override
  void dispose() {
    _release();
    _posterRequest?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  Uri? _approved(String? value) {
    final uri = Uri.tryParse(value ?? '');
    final api = Uri.parse(ApiEnvironmentConfig.resolveBaseUrl());
    if (uri == null ||
        !uri.hasAuthority ||
        uri.scheme != api.scheme ||
        uri.origin != api.origin ||
        uri.userInfo.isNotEmpty ||
        uri.hasQuery ||
        uri.hasFragment) {
      return null;
    }
    final path = RegExp(
      r'^/api/(listing-videos/[0-9a-fA-F-]{36}|admin/workspace/tasks/[0-9]+/reports/[0-9]+/listing/video)/(poster|economy|standard)$',
    );
    return path.hasMatch(uri.path) ? uri : null;
  }

  Future<void> _play(Uri? stream) async {
    _release();
    final generation = _generation;
    setState(() {
      _waiting = true;
      _failed = false;
      _playing = null;
    });
    try {
      final app = ref.read(listingVideoRepositoryProvider);
      final args = <String, Object>{};
      final transport = ref.read(privateAcceptanceProvider);
      if (widget.localPath case final path?) {
        final actor = ref.read(authControllerProvider).asData?.value?.id;
        if (actor == null) throw StateError('Video draft requires an account.');
        args['localPath'] = path;
        args['actor'] = actor;
      } else if (stream != null && transport != null) {
        final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
        final playback = _privateVideo = PrivateAcceptanceVideo(dio: ref.read(dioProvider),
          transport: transport, uri: stream,
          credentials: app.acceptanceCredentials(stream, authenticated: widget.authenticated,
            previewCookie: defaultTargetPlatform == TargetPlatform.iOS),
          isCurrent: () => mounted && _generation == generation &&
              Stage6SecureSessionStore.instance.sessionEpoch == epoch);
        args.addAll(await playback.open());
      } else if (stream != null) {
        args['url'] = stream.toString();
        args['apiOrigin'] = Uri.parse(
          ApiEnvironmentConfig.resolveBaseUrl(),
        ).origin;
        if (widget.authenticated) {
          if (defaultTargetPlatform == TargetPlatform.iOS) {
            final path = stream.path.substring(0, stream.path.lastIndexOf('/'));
            final grant = await app.previewGrant(path);
            args['cookie'] = grant['cookie'] as String;
            args['cookiePath'] = path;
          } else {
            args['headers'] = await app.headers();
          }
        }
      }
      if (mounted && _generation == generation) {
        setState(() {
          _playing = args;
          _waiting = false;
        });
      }
    } catch (_) {
      if (mounted && _generation == generation) {
        setState(() {
          _release();
          _failed = true;
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final supported =
        !kIsWeb &&
        [
          TargetPlatform.android,
          TargetPlatform.iOS,
        ].contains(defaultTargetPlatform);
    final args = _playing;
    final poster = _approved(widget.video['poster_url']?.toString());
    final fallback = const ColoredBox(
      color: Colors.black12,
      child: Center(child: Icon(Icons.videocam_outlined)),
    );
    final rows = (widget.video['renditions'] as List? ?? const [])
        .whereType<Map>();
    final play = widget.localPath != null
        ? [(url: null, title: 'معاينة الفيديو')]
        : [
            for (final row in rows)
              if (_approved(row['url']?.toString()) case final uri?)
                (
                  url: uri,
                  title: row['quality'] == 'economy'
                      ? 'تشغيل بجودة اقتصادية'
                      : 'تشغيل بجودة أعلى',
                ),
          ];
    if (!supported || play.isEmpty) return const SizedBox.shrink();
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (args != null || poster != null)
          AspectRatio(
            aspectRatio: 16 / 9,
            child: ClipRRect(
              borderRadius: BorderRadius.circular(12),
              child: args != null
                  ? defaultTargetPlatform == TargetPlatform.android
                        ? AndroidView(
                            viewType: 'aqer/listing-video',
                            creationParams: args,
                            creationParamsCodec: const StandardMessageCodec(),
                          )
                        : UiKitView(
                            viewType: 'aqer/listing-video',
                            creationParams: args,
                            creationParamsCodec: const StandardMessageCodec(),
                          )
                  : _networkPoster
                  ? FutureBuilder<List<int>>(
                      future: _poster,
                      builder: (_, snapshot) {
                        final bytes = snapshot.data;
                        return bytes == null
                            ? fallback
                            : Image.memory(
                                Uint8List.fromList(bytes),
                                fit: BoxFit.cover,
                                errorBuilder: (_, __, ___) => fallback,
                              );
                      },
                    )
                  : Image.network(
                      poster!.toString(),
                      fit: BoxFit.cover,
                      errorBuilder: (_, __, ___) => fallback,
                    ),
            ),
          ),
        if (_failed) const AppText('تعذّر تشغيل الفيديو. أعد المحاولة.'),
        Wrap(
          spacing: 8,
          children: [
            if (args == null)
              for (final choice in play)
                TextButton.icon(
                  icon: const Icon(Icons.play_arrow),
                  label: Text(choice.title),
                  onPressed: _waiting ? null : () => _play(choice.url),
                ),
            if (args != null || _waiting)
              TextButton(
                onPressed: () => setState(_release),
                child: const AppText('إيقاف الفيديو'),
              ),
            if (widget.onReport != null)
              TextButton(
                onPressed: widget.onReport,
                child: const AppText('أبلغ عن الفيديو'),
              ),
          ],
        ),
      ],
    );
  }
}
