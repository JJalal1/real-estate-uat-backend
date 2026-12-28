import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/auth_controller.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../data/listing_review_repository.dart';
import '../domain/listing_review_models.dart';
import 'review_photo_viewer.dart';

final _ownerListingDocumentsProvider =
    FutureProvider.autoDispose.family<List<ReviewMediaItem>, int>((ref, id) =>
        ref.watch(listingReviewRepositoryProvider).ownerDocuments(id));

class OwnerListingDocumentsScreen extends ConsumerWidget {
  const OwnerListingDocumentsScreen({required this.propertyId, super.key});

  static const title = 'مستندات الإثبات';
  final int propertyId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final provider = _ownerListingDocumentsProvider(propertyId);
    final documents = ref.watch(provider);
    return Scaffold(
      appBar: const AppAppBar(title: title),
      body: documents.when(
        loading: () => const AppLoadingState(),
        error: (error, _) => AppErrorState(
          message: friendlyApiError(error),
          onRetry: () => ref.invalidate(provider),
        ),
        data: (items) => items.isEmpty
            ? const Center(child: AppText('لا توجد مستندات إثبات لهذا الإعلان.'))
            : ListView.builder(
                itemCount: items.length,
                itemBuilder: (context, index) => ListTile(
                  leading: const Icon(Icons.description_outlined),
                  title: Text(items[index].name ?? 'مستند إثبات'),
                  onTap: () => _openDocument(context, ref, items, index),
                ),
              ),
      ),
    );
  }

  void _openDocument(BuildContext context, WidgetRef ref,
      List<ReviewMediaItem> items, int index) {
    final scope = ref.read(accountRequestScopeProvider);
    final actor = ref.read(authControllerProvider).asData?.value?.id;
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    if (actor == null || !scope.isCurrent) return;
    Navigator.of(context).push<void>(MaterialPageRoute<void>(
      builder: (_) => ActorBoundPage(
        title: 'مستند الإثبات',
        actorId: actor,
        sessionEpoch: epoch,
        requestScope: scope,
        builder: (_) => ReviewPhotoViewer(
          photos: items,
          initialIndex: index,
          title: 'مستند الإثبات',
        ),
      ),
    ));
  }
}
