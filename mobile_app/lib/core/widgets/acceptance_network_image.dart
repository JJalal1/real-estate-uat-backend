import 'dart:async';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../network/api_client.dart';
import '../network/private_acceptance.dart';

Widget acceptanceNetworkImage(
  String url, {
  double? width,
  double? height,
  BoxFit? fit,
  int? cacheWidth,
  bool excludeFromSemantics = false,
  ImageFrameBuilder? frameBuilder,
  ImageErrorWidgetBuilder? errorBuilder,
  ImageLoadingBuilder? loadingBuilder,
}) {
  Widget normal() => Image.network(
    url,
    width: width,
    height: height,
    fit: fit,
    cacheWidth: cacheWidth,
    excludeFromSemantics: excludeFromSemantics,
    frameBuilder: frameBuilder,
    errorBuilder: errorBuilder,
    loadingBuilder: loadingBuilder,
  );
  if (!privateAcceptanceEnabled) return normal();
  return Consumer(
    builder: (_, ref, __) {
      final uri = Uri.tryParse(url);
      final transport = ref.watch(privateAcceptanceProvider);
      if (transport == null || uri == null || !transport.allows(uri)) {
        return normal();
      }
      return _AcceptanceImage(
        uri: uri,
        transport: transport,
        width: width,
        height: height,
        fit: fit,
        cacheWidth: cacheWidth,
        excludeFromSemantics: excludeFromSemantics,
        frameBuilder: frameBuilder,
        errorBuilder: errorBuilder,
        loadingBuilder: loadingBuilder,
      );
    },
  );
}

class _AcceptanceImage extends ConsumerStatefulWidget {
  const _AcceptanceImage({
    required this.uri,
    required this.transport,
    this.width,
    this.height,
    this.fit,
    this.cacheWidth,
    required this.excludeFromSemantics,
    this.frameBuilder,
    this.errorBuilder,
    this.loadingBuilder,
  });
  final Uri uri;
  final PrivateAcceptanceTransport transport;
  final double? width, height;
  final BoxFit? fit;
  final int? cacheWidth;
  final bool excludeFromSemantics;
  final ImageFrameBuilder? frameBuilder;
  final ImageErrorWidgetBuilder? errorBuilder;
  final ImageLoadingBuilder? loadingBuilder;

  @override
  ConsumerState<_AcceptanceImage> createState() => _AcceptanceImageState();
}

class _AcceptanceImageState extends ConsumerState<_AcceptanceImage> {
  CancelToken? _request;
  ImageProvider? _image;
  Object? _error;

  @override
  void initState() {
    super.initState();
    widget.transport.addListener(_reload);
    unawaited(_load());
  }

  @override
  void didUpdateWidget(_AcceptanceImage oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.uri != widget.uri ||
        oldWidget.cacheWidth != widget.cacheWidth) {
      _reload();
    }
  }

  void _discard() {
    _request?.cancel();
    final image = _image;
    if (image != null) unawaited(image.evict());
    _image = null;
    _error = null;
  }

  void _reload() {
    if (!mounted) return;
    setState(_discard);
    if (widget.transport.ready) unawaited(_load());
  }

  Future<void> _load() async {
    final token = _request = CancelToken();
    try {
      final Uint8List bytes = await widget.transport.image(
        ref.read(dioProvider),
        widget.uri,
        token,
      );
      if (mounted && !token.isCancelled && widget.transport.ready) {
        setState(
          () => _image = ResizeImage.resizeIfNeeded(
            widget.cacheWidth,
            null,
            MemoryImage(bytes),
          ),
        );
      }
    } catch (error) {
      if (mounted && !token.isCancelled) setState(() => _error = error);
    }
  }

  @override
  void dispose() {
    widget.transport.removeListener(_reload);
    _discard();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final image = _image;
    if (image != null) {
      return Image(
        image: image,
        width: widget.width,
        height: widget.height,
        fit: widget.fit,
        excludeFromSemantics: widget.excludeFromSemantics,
        frameBuilder: widget.frameBuilder,
        errorBuilder: widget.errorBuilder,
      );
    }
    final empty = SizedBox(width: widget.width, height: widget.height);
    if (_error case final error?) {
      return widget.errorBuilder?.call(context, error, null) ?? empty;
    }
    return widget.loadingBuilder?.call(
          context,
          empty,
          const ImageChunkEvent(
            cumulativeBytesLoaded: 0,
            expectedTotalBytes: null,
          ),
        ) ??
        empty;
  }
}
