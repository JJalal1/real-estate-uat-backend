import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'dart:async';
import 'dart:typed_data';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/viewport_media.dart';
import '../../../core/theme/app_theme.dart';
import '../../account/data/auth_controller.dart';
import '../../properties/presentation/listing_draft_photo.dart';
import '../data/listing_review_repository.dart';
import '../domain/listing_review_models.dart';

// Staff evidence remains separate from public media. No disk cache; both
// account/permission changes clear it; leaving the viewport cancels unfinished transfers.
// Documents are private, no-store: share an active transfer only, then evict
// its bytes when the last visible consumer leaves. Reopening rechecks access.
final _reviewPhotoCacheProvider = Provider.family<ListingPhotoCache, bool>((ref, document) {
  ref.watch(authControllerProvider.select((s) => (s.asData?.value?.id,
    s.asData?.value?.isActive, s.asData?.value?.permissions.toString(),
    Stage6SecureSessionStore.instance.sessionEpoch)));
  final cache = ListingPhotoCache(maxEntries: document ? 0 : 6,
    maxBytes: 12 * 1024 * 1024, maxImageBytes: 12 * 1024 * 1024);
  ref.onDispose(cache.clear);
  return cache;
});

class ReviewProtectedPhoto extends StatelessWidget {
  const ReviewProtectedPhoto({required this.url, this.thumbnail = false, super.key});
  final String url;
  final bool thumbnail;
  @override
  Widget build(BuildContext context) => ViewportMedia(builder: (_) => _VisibleEvidence(url: url, thumbnail: thumbnail));
}

class _VisibleEvidence extends ConsumerStatefulWidget {
  const _VisibleEvidence({required this.url, required this.thumbnail});
  final String url;
  final bool thumbnail;
  @override
  ConsumerState<_VisibleEvidence> createState() => _VisibleEvidenceState();
}
class _VisibleEvidenceState extends ConsumerState<_VisibleEvidence> {
  ListingPhotoCache? _cache;
  ListingPhotoLease? _lease;
  Future<Uint8List>? _future;
  String? _url;
  ImageProvider<Object>? _documentImage;
  int _retry = 0;
  bool get _isDocument => Uri.tryParse(widget.url)?.path.contains('/listing-documents/') == true;
  void _release() {
    // Evict the exact resized image key, not just its unresized MemoryImage.
    final image = _documentImage;
    _documentImage = null;
    if (image != null) unawaited(image.evict());
    _lease?.close();
    _lease = null;
  }
  void _reload() { setState(() { _release(); _cache = null; _retry++; }); }
  @override
  void dispose() { _release(); super.dispose(); }
  @override
  Widget build(BuildContext context) {
    final actor = ref.watch(authControllerProvider).asData?.value;
    if (actor == null) {
      _release(); _cache = null; _future = null;
      return Center(child: widget.thumbnail
          ? const Icon(Icons.lock_outline) : const AppText('سجّل الدخول لعرض الصورة.'));
    }
    final cache = ref.watch(_reviewPhotoCacheProvider(_isDocument));
    if (_lease == null || !identical(_cache, cache) || _url != widget.url) {
      _release(); _cache = cache; _url = widget.url;
      _lease = cache.acquire('${widget.url}:$_retry', (cancel) => ref.read(listingReviewRepositoryProvider).protectedImage(widget.url, cancelToken: cancel));
      _future = _lease!.future;
    }
    return FutureBuilder<Uint8List>(future: _future, builder: (_, snapshot) {
      if (snapshot.connectionState != ConnectionState.done) {
        return Center(child: widget.thumbnail
            ? const SizedBox.square(dimension: 20, child: CircularProgressIndicator(strokeWidth: 2))
            : const CircularProgressIndicator());
      }
      Widget retry([Object? error]) => widget.thumbnail
          ? Center(child: Tooltip(message: error == null ? 'تعذر تحميل الصورة.' : friendlyApiError(error),
              child: const Icon(Icons.broken_image_outlined)))
          : Center(child: Column(mainAxisSize: MainAxisSize.min, children: [
        Text(error == null ? 'تعذر تحميل الصورة.' : friendlyApiError(error), textAlign: TextAlign.center),
        TextButton(onPressed: _reload, child: const AppText('إعادة تحميل الصورة')),
      ]));
      if (snapshot.hasError || snapshot.data == null) return retry(snapshot.error);
      final image = ResizeImage.resizeIfNeeded(widget.thumbnail ? 160 : 1200, null, MemoryImage(snapshot.data!));
      if (_isDocument) {
        final previous = _documentImage;
        if (previous != null && previous != image) unawaited(previous.evict());
        _documentImage = image;
      }
      return ClipRRect(borderRadius: BorderRadius.circular(AppRadii.control), child: Image(image: image,
        width: widget.thumbnail ? double.infinity : null,
        height: widget.thumbnail ? double.infinity : null,
        fit: widget.thumbnail ? BoxFit.cover : BoxFit.contain,
        errorBuilder: (_, __, ___) => retry()));
    });
  }
}

class ReviewPhotoPreview extends StatelessWidget {
  const ReviewPhotoPreview({
    super.key,
    required this.photo,
    required this.height,
    required this.onOpen,
    this.showExpand = true,
  });

  final ReviewMediaItem photo;
  final double height;
  final VoidCallback onOpen;
  final bool showExpand;

  @override
  Widget build(BuildContext context) {
    final rejected = photo.relevance == 'unrelated';
    final surface = Theme.of(context).colorScheme.surface;
    return Semantics(
      button: true,
      label: rejected ? 'عرض الصورة المرفوضة' : 'عرض الصورة',
      child: Material(
        color: surface,
        borderRadius: BorderRadius.circular(AppRadii.card),
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          onTap: onOpen,
          child: SizedBox(
            height: height,
            width: double.infinity,
            child: Stack(
              fit: StackFit.expand,
              children: [
                ReviewProtectedPhoto(url: photo.url),
                if (showExpand || rejected)
                  PositionedDirectional(
                    end: 8,
                    top: 8,
                    child: DecoratedBox(
                      decoration: BoxDecoration(
                        color: surface,
                        borderRadius: BorderRadius.circular(AppRadii.control),
                      ),
                      child: Padding(
                        padding: const EdgeInsets.all(5),
                        child: Icon(rejected ? Icons.report_outlined : Icons.fullscreen, size: 20),
                      ),
                    ),
                  ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
