import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/local/stage6_secure_session_store.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/auth_controller.dart';

typedef ConversationProfileOrigin = ({int actorId, int sessionEpoch});

void openConversationParticipantProfile(
  BuildContext context,
  WidgetRef ref,
  int threadId,
) {
  final actor = ref.read(authControllerProvider).asData?.value;
  if (threadId <= 0 ||
      actor == null ||
      !ref.read(accountRequestScopeProvider).isCurrent) {
    return;
  }

  final ConversationProfileOrigin origin = (
    actorId: actor.id,
    sessionEpoch: Stage6SecureSessionStore.instance.sessionEpoch,
  );
  context.push<void>('/messages/$threadId/profile', extra: origin);
}
