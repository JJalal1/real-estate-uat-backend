import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/local/stage6_secure_session_store.dart';
import '../../account/data/auth_controller.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../data/property_repository.dart';
import '../domain/property_details.dart';

Future<PropertyDetails?> publishListing(
  BuildContext context,
  WidgetRef ref,
  int propertyId,
) async {
  final repository = ref.read(propertyRepositoryProvider);
  final userId = ref.read(authControllerProvider).asData?.value?.id;
  if (userId == null) throw StateError('AUTH_REQUIRED');
  final session = Stage6SecureSessionStore.instance;
  final epoch = session.sessionEpoch;
  bool sameActor() =>
      context.mounted &&
      session.sessionEpoch == epoch &&
      ref.read(authControllerProvider).asData?.value?.id == userId;

  try {
    final listing = await repository.submitListing(propertyId);
    if (!sameActor()) throw StateError('ACCOUNT_CHANGED');
    return listing;
  } on DioException catch (error) {
    final data = error.response?.data;
    if (error.response?.statusCode != 409 ||
        data is! Map ||
        data['code'] != 'broker_upgrade_required') {
      rethrow;
    }
  }
  if (!context.mounted || !sameActor()) throw StateError('ACCOUNT_CHANGED');
  final consent = await showActorDialog<bool>(
    context: context,
    ref: ref,
    builder: (dialogContext) => AppDirectionality(

      child: AlertDialog(
        scrollable: true,
        title: const AppText('ترقية حسابك إلى دلال؟'),
        content: const AppText(
            'بعد الترقية إلى دلال، يُرسل إعلانك إلى الدعم للمراجعة قبل نشره.'),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialogContext, false),
            child: const AppText('ليس الآن'),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(dialogContext, true),
            child: const AppText('ترقية وإرسال للمراجعة'),
          ),
        ],
      ),
    ),
  );
  if (!sameActor()) throw StateError('ACCOUNT_CHANGED');
  if (consent != true) return null;
  final result = await repository.submitWithBrokerUpgrade(propertyId, expectedUserId: userId);
  if (!sameActor()) throw StateError('ACCOUNT_CHANGED');
  final controller = ref.read(authControllerProvider.notifier);
  if (result.user case final user?) {
    controller.acceptSubmissionUser(user);
  } else {
    // An older API returns only the listing after accepting the submission.
    try {
      await controller.refresh();
    } on DioException {
      // The listing has already been sent to the server.
    }
  }
  if (!sameActor()) throw StateError('ACCOUNT_CHANGED');
  return result.listing;
}

String publicationMessage(PropertyDetails listing) =>
    listing.status == 'published'
        ? 'تم نشر إعلانك.'
        : 'أُرسل إعلانك للمراجعة. يمكنك متابعة حالته من إعلاناتي.';
