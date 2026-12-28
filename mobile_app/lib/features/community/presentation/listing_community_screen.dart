import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/auth_controller.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../data/community_repository.dart';
import '../domain/community_models.dart';
import 'community_dialogs.dart';

class ListingCommunityScreen extends ConsumerWidget {
  const ListingCommunityScreen({required this.propertyId, required this.advertiserId, required this.advertiserName, super.key});
  final int propertyId;
  final int advertiserId;
  final String advertiserName;
  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final actor=ref.watch(authControllerProvider).asData?.value?.id;
    return _ListingCommunityBody(key:ValueKey((propertyId,advertiserId,actor,Stage6SecureSessionStore.instance.sessionEpoch)),
      propertyId:propertyId,advertiserId:advertiserId,advertiserName:advertiserName);
  }
}
class _ListingCommunityBody extends ConsumerStatefulWidget {
  const _ListingCommunityBody({required this.propertyId,required this.advertiserId,required this.advertiserName,super.key});
  final int propertyId;
  final int advertiserId;
  final String advertiserName;
  @override
  ConsumerState<_ListingCommunityBody> createState()=>_ListingCommunityScreenState();
}

class _ListingCommunityScreenState
    extends ConsumerState<_ListingCommunityBody> {
  bool _loading = true;
  String? _error;
  List<ListingCommentItem> _comments = const [];
  AdvertiserRatingSummary? _rating;

  @override
  void initState() {
    super.initState();
    Future<void>.microtask(_load);
  }

  Future<void> _load() async {
    if (mounted) {
      setState(() {
        _loading = true;
        _error = null;
      });
    }
    try {
      final repository = ref.read(communityRepositoryProvider);
      final comments = await repository.comments(widget.propertyId);
      if (!mounted) return;
      final rating = await repository.ratingSummary(widget.advertiserId);
      if (!mounted) {
        return;
      }
      setState(() {
        _comments = comments;
        _rating = rating;
        _loading = false;
      });
    } catch (error) {
      if (!mounted) {
        return;
      }
      setState(() {
        _error = friendlyApiError(error);
        _loading = false;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final auth = ref.watch(authControllerProvider);
    final user = auth.asData?.value;
    final canReport = user?.isActive == true;

    return AppDirectionality(

      child: Scaffold(
        appBar: AppBar(title: const AppText('التعليقات وتقييم المعلن')),
        floatingActionButton: user == null
            ? null
            : EbrokerButton(
                onPressed: _addComment,
                icon: const EbrokerIcon(Icons.add_comment_outlined),
                child: const AppText('تعليق'),
              ),
        body: RefreshIndicator(
          onRefresh: _load,
          child: ListView(
            physics: const AlwaysScrollableScrollPhysics(),
            padding: const EdgeInsets.fromLTRB(16, 12, 16, 96),
            children: [
              if (_loading)
                const Padding(
                  padding: EdgeInsets.all(40),
                  child: Center(child: CircularProgressIndicator()),
                )
              else if (_error != null)
                _ErrorCard(message: _error!, onRetry: _load)
              else ...[
                _ratingCard(user?.id, canReport: canReport),
                const SizedBox(height: 14),
                if (user == null)
                  Card(
                    child: ListTile(
                      leading: const EbrokerIcon(Icons.login),
                      title: const AppText('سجّل الدخول للمشاركة'),
                      subtitle: const AppText(
                        'التعليقات والتقييم والبلاغات تحتاج حساباً فعالاً.',
                      ),
                      trailing: const EbrokerIcon(Icons.chevron_left),
                      onTap: () => context.push('/auth'),
                    ),
                  ),
                const SizedBox(height: 18),
                AppText(
                  'التعليقات (${_comments.length})',
                  style: Theme.of(context).textTheme.titleLarge?.copyWith(
                    fontWeight: FontWeight.w600,
                  ),
                ),
                const SizedBox(height: 8),
                if (_comments.isEmpty)
                  const Card(
                    child: Padding(
                      padding: EdgeInsets.all(20),
                      child: AppText('لا توجد تعليقات بعد.'),
                    ),
                  )
                else
                  ..._comments.map(
                    (comment) => _CommentCard(
                      comment: comment,
                      onEdit:
                          comment.isOwner ? () => _editComment(comment) : null,
                      onDelete: comment.isOwner
                          ? () => _deleteComment(comment)
                          : null,
                      onReport: canReport && !comment.isOwner
                          ? () => _report('comment', comment.id, 'التعليق')
                          : null,
                    ),
                  ),
              ],
            ],
          ),
        ),
      ),
    );
  }

  Widget _ratingCard(int? currentUserId, {required bool canReport}) {
    final rating = _rating;
    if (rating == null) {
      return const SizedBox.shrink();
    }
    final canRate =
        currentUserId != null && currentUserId != widget.advertiserId;
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                const EbrokerIcon(Icons.verified_user_outlined),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    widget.advertiserName,
                    style: const TextStyle(
                      fontWeight: FontWeight.w600,
                      fontSize: 17,
                    ),
                  ),
                ),
                Flexible(child: AppText(
                  rating.count == 0
                      ? 'لا تقييمات'
                      : '${rating.average.toStringAsFixed(1)} / 5 (${rating.count})',
                  style: const TextStyle(fontWeight: FontWeight.w600),
                )),
              ],
            ),
            const SizedBox(height: 10),
            Row(
              children: List.generate(
                5,
                (index) => EbrokerIcon(
                  index < rating.average.round()
                      ? Icons.star
                      : Icons.star_border,
                ),
              ),
            ),
            if (rating.myRating != null) ...[
              const SizedBox(height: 8),
              Text(
                'تقييمك الحالي: ${rating.myRating!.rating}/5'
                '${rating.myRating!.status == 'hidden' ? ' (مخفي بالمراجعة)' : ''}',
              ),
            ],
            const SizedBox(height: 10),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                if (canRate)
                  EbrokerFilledButton.tonalIcon(
                    onPressed: _rateAdvertiser,
                    icon: const EbrokerIcon(Icons.star_outline),
                    label: AppText(
                      rating.myRating == null ? 'قيّم المعلن' : 'عدّل تقييمك',
                    ),
                  ),
                if (canReport && currentUserId != widget.advertiserId)
                  EbrokerOutlinedButton.icon(
                    onPressed: () => _report(
                      'advertiser',
                      widget.advertiserId,
                      'المعلن',
                    ),
                    icon: const EbrokerIcon(Icons.flag_outlined),
                    label: const AppText('بلاغ عن المعلن'),
                  ),
                if (rating.myRating != null)
                  TextButton.icon(
                    onPressed: _deleteRating,
                    icon: const EbrokerIcon(Icons.delete_outline),
                    label: const AppText('حذف تقييمي'),
                  ),
              ],
            ),
          ],
        ),
      ),
    );
  }

  Future<void> _addComment() async {
    final repository = ref.read(communityRepositoryProvider);
    final scope = ref.read(accountRequestScopeProvider);
    final body = await showCommunityTextDialog(context, ref: ref,
      title: 'إضافة تعليق',
      hint: 'اكتب تعليقاً واضحاً ومحترماً',
      onSubmit: (value) async {
        scope.verify();
        await repository.addComment(widget.propertyId, value);
      },
    );
    if (body == null || !mounted || !scope.isCurrent) return;
    ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: AppText('تمت إضافة التعليق.')));
    await _load();
  }

  Future<void> _editComment(ListingCommentItem comment) async {
    final repository = ref.read(communityRepositoryProvider);
    final scope = ref.read(accountRequestScopeProvider);
    final body = await showCommunityTextDialog(context, ref: ref,
      title: 'تعديل التعليق',
      hint: 'التعليق',
      initial: comment.body,
      onSubmit: (value) async {
        scope.verify();
        await repository.updateComment(comment.id, value);
      },
    );
    if (body == null || !mounted || !scope.isCurrent) return;
    await _load();
  }

  Future<void> _deleteComment(ListingCommentItem comment) async {
    final confirmed = await showActorDialog<bool>(
          context: context,
          ref: ref,
          builder: (dialogContext) => AlertDialog(
            title: const AppText('حذف التعليق؟'),
            content: const AppText('سيختفي التعليق من العرض العام.'),
            actions: [
              TextButton(
                onPressed: () => Navigator.pop(dialogContext, false),
                child: const AppText('إلغاء'),
              ),
              EbrokerFilledButton(
                onPressed: () => Navigator.pop(dialogContext, true),
                child: const AppText('حذف'),
              ),
            ],
          ),
        ) ??
        false;
    if (!confirmed) {
      return;
    }
    await _run(() async {
      await ref.read(communityRepositoryProvider).deleteComment(comment.id);
    });
  }

  Future<void> _rateAdvertiser() async {
    final repository = ref.read(communityRepositoryProvider);
    final scope = ref.read(accountRequestScopeProvider);
    final result = await showAdvertiserRatingDialog(
      context,
      ref: ref,
      initialRating: _rating?.myRating?.rating ?? 5,
      initialComment: _rating?.myRating?.comment ?? '',
      onSubmit: (value) async {
        scope.verify();
        await repository.rateAdvertiser(advertiserId: widget.advertiserId,
          rating: value.rating, propertyId: widget.propertyId, comment: value.comment);
      },
    );
    if (result == null || !mounted || !scope.isCurrent) return;
    await _load();
  }

  Future<void> _deleteRating() async {
    await _run(() async {
      await ref
          .read(communityRepositoryProvider)
          .deleteRating(widget.advertiserId);
    });
  }

  Future<void> _report(String targetType, int targetId, String label) async {
    final repository = ref.read(communityRepositoryProvider);
    final scope = ref.read(accountRequestScopeProvider);
    final result = await showCommunityReportDialog(context, ref: ref, label: label,
      target: targetType == 'advertiser' ? widget.advertiserName : null);
    if (result == null) return;
    try {
      if (!mounted || !scope.isCurrent) return;
      await _run(() async {
      final receipt = await repository.report(
            targetType: targetType,
            targetId: targetId,
            reason: result.reason,
            details: result.details,
            attachment: result.attachment,
            propertyId: targetType == 'advertiser' ? widget.propertyId : null,
          );
      if (mounted && scope.isCurrent) {
        showReportReceipt(context, ref, receipt);
      }
      });
    } finally {
      await clearReportEvidence(result.attachment);
    }
  }

  Future<void> _run(
    Future<void> Function() action, {
    String? success,
  }) async {
    final scope = ref.read(accountRequestScopeProvider);
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    bool current() => mounted && scope.isCurrent && epoch == Stage6SecureSessionStore.instance.sessionEpoch;
    try {
      scope.verify();
      await action();
      if (!mounted || !current()) {
        return;
      }
      if (success != null) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(success)),
        );
      }
      await _load();
    } catch (error) {
      if (!mounted || !current()) {
        return;
      }
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(friendlyApiError(error))),
      );
    }
  }
}

class _CommentCard extends StatelessWidget {
  const _CommentCard({
    required this.comment,
    this.onEdit,
    this.onDelete,
    this.onReport,
  });

  final ListingCommentItem comment;
  final VoidCallback? onEdit;
  final VoidCallback? onDelete;
  final VoidCallback? onReport;

  @override
  Widget build(BuildContext context) {
    return Card(
      margin: const EdgeInsets.only(bottom: 8),
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                const CircleAvatar(child: EbrokerIcon(Icons.person_outline)),
                const SizedBox(width: 10),
                Expanded(
                  child: Text(
                    comment.authorName,
                    style: const TextStyle(fontWeight: FontWeight.w600),
                  ),
                ),
                if (comment.isOwner)
                  PopupMenuButton<String>(
                    onSelected: (value) {
                      if (value == 'edit') {
                        onEdit?.call();
                      } else if (value == 'delete') {
                        onDelete?.call();
                      }
                    },
                    itemBuilder: (_) => const [
                      PopupMenuItem(value: 'edit', child: AppText('تعديل')),
                      PopupMenuItem(value: 'delete', child: AppText('حذف')),
                    ],
                  )
                else if (onReport != null)
                  PopupMenuButton<String>(
                    tooltip: 'خيارات التعليق',
                    onSelected: (_) => onReport!(),
                    itemBuilder: (_) => const [
                      PopupMenuItem(
                        value: 'report',
                        child: AppText('الإبلاغ عن التعليق'),
                      ),
                    ],
                  ),
              ],
            ),
            const SizedBox(height: 8),
            Text(comment.body),
            if (comment.editedAt != null) ...[
              const SizedBox(height: 5),
              const AppText(
                'تم التعديل',
                style: TextStyle(fontSize: 12, color: Colors.black54),
              ),
            ],
          ],
        ),
      ),
    );
  }
}

class _ErrorCard extends StatelessWidget {
  const _ErrorCard({required this.message, required this.onRetry});

  final String message;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(20),
        child: Column(
          children: [
            Text(message),
            const SizedBox(height: 10),
            EbrokerFilledButton.icon(
              onPressed: onRetry,
              icon: const EbrokerIcon(Icons.refresh),
              label: const AppText('إعادة المحاولة'),
            ),
          ],
        ),
      ),
    );
  }
}
