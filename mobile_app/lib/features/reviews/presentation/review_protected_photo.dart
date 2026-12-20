import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'dart:typed_data';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../../../core/widgets/viewport_media.dart';
import '../../../core/theme/app_theme.dart';
import '../../account/data/auth_controller.dart';
import '../../properties/presentation/listing_draft_photo.dart';
import '../data/listing_review_repository.dart';
import '../domain/listing_review_models.dart';

// Staff evidence remains separate from public media. No disk cache; both
// account/permission changes clear it; leaving the viewport cancels unfinished transfers.
final _reviewPhotoCacheProvider = Provider<ListingPhotoCache>((ref) {
  ref.watch(authControllerProvider.select((s) => (s.asData?.value?.id,
    s.asData?.value?.isActive, s.asData?.value?.permissions.toString())));
  final cache = ListingPhotoCache(maxEntries: 6, maxBytes: 12 * 1024 * 1024, maxImageBytes: 12 * 1024 * 1024);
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
  int _retry = 0;
  void _reload() { setState(() { _lease?.close(); _lease = null; _cache = null; _retry++; }); }
  @override
  void dispose() { _lease?.close(); super.dispose(); }
  @override
  Widget build(BuildContext context) {
    final actor = ref.watch(authControllerProvider).asData?.value;
    if (actor == null) {
      _lease?.close(); _lease = null; _cache = null; _future = null;
      return Center(child: widget.thumbnail
          ? const Icon(Icons.lock_outline) : const AppText('سجّل الدخول لعرض الصورة.'));
    }
    final cache = ref.watch(_reviewPhotoCacheProvider);
    if (_lease == null || !identical(_cache, cache) || _url != widget.url) {
      _lease?.close(); _cache = cache; _url = widget.url;
      _lease = cache.acquire('${widget.url}:$_retry', (cancel) => ref.read(listingReviewRepositoryProvider).protectedImage(widget.url, cancelToken: cancel));
      _future = _lease!.future;
    }
    return FutureBuilder<Uint8List>(future: _future, builder: (_, snapshot) {
      if (snapshot.connectionState != ConnectionState.done) {
        return Center(child: widget.thumbnail
            ? const SizedBox.square(dimension: 20, child: CircularProgressIndicator(strokeWidth: 2))
            : const CircularProgressIndicator());
      }
      Widget retry() => widget.thumbnail
          ? const Center(child: Icon(Icons.broken_image_outlined))
          : Center(child: Column(mainAxisSize: MainAxisSize.min, children: [
        const AppText('تعذر تحميل الصورة.'),
        TextButton(onPressed: _reload, child: const AppText('إعادة تحميل الصورة')),
      ]));
      if (snapshot.hasError || snapshot.data == null) return retry();
      return ClipRRect(borderRadius: BorderRadius.circular(AppRadii.control), child: Image.memory(snapshot.data!,
        width: widget.thumbnail ? double.infinity : null,
        height: widget.thumbnail ? double.infinity : null,
        fit: widget.thumbnail ? BoxFit.cover : BoxFit.contain,
        cacheWidth: widget.thumbnail ? 160 : 1200, errorBuilder: (_, __, ___) => retry()));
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
