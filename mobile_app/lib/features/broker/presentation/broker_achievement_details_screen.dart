import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../community/data/community_repository.dart';
import '../../community/presentation/community_dialogs.dart';
import '../data/broker_repository.dart';
import '../domain/broker_achievement_details.dart';
import '../domain/broker_models.dart';
import 'broker_activity.dart';

final brokerAchievementRatingsProvider =
    FutureProvider.autoDispose<BrokerRatingSnapshot>((ref) {
  ref.watch(accountRequestScopeProvider);
  return ref.watch(brokerRepositoryProvider).achievementRatings();
});

class BrokerFirstDealScreen extends StatelessWidget {
  const BrokerFirstDealScreen({super.key});
  @override
  Widget build(BuildContext context) => ActorBoundPage(
        title: 'أول صفقة مؤكدة',
        builder: (_) => const _FirstDealBody(),
      );
}

class _FirstDealBody extends ConsumerWidget {
  const _FirstDealBody();
  @override
  Widget build(BuildContext context, WidgetRef ref) => ref
      .watch(brokerWorkspaceProvider)
      .when(
        loading: () => const _AchievementScaffold(
          title: 'أول صفقة مؤكدة',
          child: AppLoadingState(),
        ),
        error: (error, _) => _AchievementScaffold(
          title: 'أول صفقة مؤكدة',
          child: AppErrorState(
            message: friendlyApiError(error),
            onRetry: () => ref.invalidate(brokerWorkspaceProvider),
          ),
        ),
        data: (data) {
          final achievements = brokerMap(data['achievements']);
          final id = brokerInt(
            achievements['first_confirmed_deal_id'],
          );
          if (id > 0) return BrokerDealScreen(id: id);
          final firstDeal = achievements['first_confirmed_deal'];
          final hasRecordedDeal = firstDeal is bool
              ? firstDeal
              : brokerInt(
                      brokerMap(data['customer_activity'])['completed_deals']) >
                  0;
          if (hasRecordedDeal) {
            return _AchievementScaffold(
              title: 'أول صفقة مؤكدة',
              child: AppEmptyState(
                title: 'توجد صفقة مؤكدة سابقة',
                message:
                    'تعذر عرض تفاصيل أول صفقة وتاريخ تأكيدها حاليًا. يمكنك مراجعة سجل الصفقات.',
                icon: Icons.history_rounded,
                actionLabel: 'سجل الصفقات',
                onAction: () => context.push('/broker/activity'),
              ),
            );
          }
          return const _AchievementScaffold(
            title: 'أول صفقة مؤكدة',
            child: AppEmptyState(
              title: 'لم تُؤكّد صفقة بعد',
              message: 'ستظهر هنا أول صفقة بحسب تاريخ تأكيدها.',
              icon: Icons.verified_outlined,
            ),
          );
        },
      );
}

class BrokerAchievementRatingsScreen extends StatelessWidget {
  const BrokerAchievementRatingsScreen({super.key});
  @override
  Widget build(BuildContext context) => ActorBoundPage(
        title: 'تقييمات العملاء',
        builder: (_) => const _RatingsBody(),
      );
}

class _RatingsBody extends ConsumerWidget {
  const _RatingsBody();

  Future<void> _report(BuildContext context, WidgetRef ref, int id) async {
    final scope = ref.read(accountRequestScopeProvider);
    final repository = ref.read(communityRepositoryProvider);
    final input = await showCommunityReportDialog(context, ref: ref, label: 'التقييم');
    if (input == null) return;
    try {
      if (!context.mounted || !scope.isCurrent) return;
      final receipt = await repository.report(targetType: 'rating', targetId: id,
        reason: input.reason, details: input.details, attachment: input.attachment);
      if (context.mounted && scope.isCurrent) showReportReceipt(context, ref, receipt);
    } catch (error) {
      if (context.mounted && scope.isCurrent) {
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(friendlyApiError(error))));
      }
    } finally {
      await clearReportEvidence(input.attachment);
    }
  }
  @override
  Widget build(BuildContext context, WidgetRef ref) {
    Future<void> refresh() async {
      ref.invalidate(brokerAchievementRatingsProvider);
      try {
        await ref.read(brokerAchievementRatingsProvider.future);
      } catch (_) {}
    }

    return _AchievementScaffold(
      title: 'تقييمات العملاء',
      child: ref.watch(brokerAchievementRatingsProvider).when(
            loading: () => const AppLoadingState(),
            error: (error, _) => AppErrorState(
              message: friendlyApiError(error),
              onRetry: refresh,
            ),
            data: (ratings) => RefreshIndicator(
              onRefresh: refresh,
              child: ListView(
                padding: const EdgeInsets.all(16),
                physics: const AlwaysScrollableScrollPhysics(),
                children: [
                  AppSurface(
                    child: Column(
                      children: [
                        Text(
                          '${ratings.average.toStringAsFixed(1)} من 5',
                          style: Theme.of(context).textTheme.headlineSmall,
                        ),
                        const SizedBox(height: 6),
                        Text(
                          '${ratings.count} تقييم',
                          key: const ValueKey('achievement-ratings-count'),
                        ),
                      ],
                    ),
                  ),
                  const SizedBox(height: 16),
                  AppText(
                    'أحدث التقييمات',
                    style: Theme.of(context).textTheme.titleMedium,
                  ),
                  const SizedBox(height: 8),
                  if (ratings.latest.isEmpty)
                    const AppEmptyState(
                      title: 'لا توجد تقييمات بعد',
                      message:
                          'تظهر هنا تقييمات العملاء المتاحة وفق قواعد المنصة.',
                      icon: Icons.star_outline,
                    ),
                  for (final item in ratings.latest)
                    Padding(
                      padding: const EdgeInsets.only(bottom: 10),
                      child: AppSurface(
                        key: ValueKey('achievement-rating-${item.id}'),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.stretch,
                          children: [
                            Row(
                              children: [
                                Expanded(
                                  child: Text(
                                    item.customerName,
                                    style: Theme.of(
                                      context,
                                    ).textTheme.titleSmall,
                                  ),
                                ),
                                Semantics(
                                  label: 'التقييم ${item.rating} من 5',
                                  child: ExcludeSemantics(
                                    child: Row(
                                      mainAxisSize: MainAxisSize.min,
                                      children: List.generate(
                                        5,
                                        (i) => Icon(
                                          i < item.rating
                                              ? Icons.star
                                              : Icons.star_outline,
                                          size: 16,
                                          color: Theme.of(
                                            context,
                                          ).colorScheme.tertiary,
                                        ),
                                      ),
                                    ),
                                  ),
                                ),
                              ],
                            ),
                            if (item.comment?.trim().isNotEmpty == true) ...[
                              const SizedBox(height: 6),
                              Text(item.comment!),
                            ],
                            if (item.createdAt != null) ...[
                              const SizedBox(height: 4),
                              Text(
                                _date(context, item.createdAt!),
                                style: Theme.of(context).textTheme.bodySmall,
                              ),
                            ],
                            if (item.id > 0)
                              Align(
                                alignment: AlignmentDirectional.centerStart,
                                child: TextButton.icon(
                                  onPressed: () => _report(context, ref, item.id),
                                  icon: const Icon(Icons.flag_outlined),
                                  label: const AppText('أبلغ عن التقييم'),
                                ),
                              ),
                          ],
                        ),
                      ),
                    ),
                ],
              ),
            ),
          ),
    );
  }
}

class BrokerAchievementInquiriesScreen extends StatelessWidget {
  const BrokerAchievementInquiriesScreen({this.month, super.key});
  final String? month;
  @override
  Widget build(BuildContext context) => ActorBoundPage(
        title: 'استفسارات على إعلاناتك',
        builder: (_) => _InquiriesBody(key: ValueKey(month), month: month),
      );
}

class _InquiriesBody extends ConsumerStatefulWidget {
  const _InquiriesBody({required this.month, super.key});
  final String? month;
  @override
  ConsumerState<_InquiriesBody> createState() => _InquiriesBodyState();
}

class _InquiriesBodyState extends ConsumerState<_InquiriesBody> {
  late final AccountRequestScope _scope;
  List<BrokerInquiry> _items = const [];
  BrokerInquiriesPage? _page;
  bool _loading = true, _loadingMore = false;
  Object? _error, _pageError;
  int _request = 0;
  bool get _valid => mounted && _scope.isCurrent;

  @override
  void initState() {
    super.initState();
    _scope = ref.read(accountRequestScopeProvider);
    Future.microtask(_load);
  }

  Future<void> _load({bool more = false}) async {
    if (!_valid ||
        (more && (_loading || _loadingMore || !(_page?.hasMore ?? false)))) {
      return;
    }
    final request = ++_request;
    setState(() {
      _loading = !more;
      _loadingMore = more;
      _error = null;
      _pageError = null;
    });
    try {
      final result =
          await ref.read(brokerRepositoryProvider).achievementInquiries(
                month: widget.month ?? _page?.month,
                page: more ? _page!.currentPage + 1 : 1,
              );
      if (!_valid || request != _request) return;
      setState(() {
        _items = {
          if (more)
            for (final item in _items) item.threadId: item,
          for (final item in result.items) item.threadId: item,
        }.values.toList(growable: false);
        _page = result;
      });
    } catch (error) {
      if (!_valid || request != _request) return;
      setState(() {
        if (!isTransientApiFailure(error)) {
          _items = const [];
          _page = null;
        }
        if (more && _page != null) {
          _pageError = error;
        } else {
          _error = error;
        }
      });
    } finally {
      if (_valid && request == _request) {
        setState(() {
          _loading = false;
          _loadingMore = false;
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) => _AchievementScaffold(
        title: 'استفسارات على إعلاناتك',
        child: _page == null && _loading
            ? const AppLoadingState()
            : _page == null && _error != null
                ? AppErrorState(
                    message: friendlyApiError(_error!), onRetry: _load)
                : RefreshIndicator(
                    onRefresh: _load,
                    child: ListView(
                      padding: const EdgeInsets.all(16),
                      physics: const AlwaysScrollableScrollPhysics(),
                      children: [
                        Text(
                          'الفترة: ${_page?.month ?? widget.month ?? ''}',
                          key: const ValueKey('achievement-inquiries-period'),
                          style: Theme.of(context).textTheme.titleSmall,
                        ),
                        const SizedBox(height: 12),
                        if (_loading || _error != null)
                          AppRefreshStatus(
                            loading: _loading,
                            error: _error == null
                                ? null
                                : friendlyApiError(_error!),
                            onRetry: _load,
                          ),
                        if (_items.isEmpty)
                          const AppEmptyState(
                            title: 'لا توجد استفسارات في هذه الفترة',
                            message:
                                'تظهر الاستفسارات الجديدة على إعلاناتك في الفترة المعروضة.',
                            icon: Icons.forum_outlined,
                          ),
                        for (final item in _items)
                          Padding(
                            padding: const EdgeInsets.only(bottom: 12),
                            child: AppSurface(
                              key: ValueKey(
                                  'achievement-inquiry-${item.threadId}'),
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.stretch,
                                children: [
                                  Text(
                                    item.propertyTitle,
                                    style:
                                        Theme.of(context).textTheme.titleSmall,
                                  ),
                                  const SizedBox(height: 4),
                                  Text(
                                    '${item.customerName}${item.createdAt == null ? '' : ' · ${_date(context, item.createdAt!)}'}',
                                    style:
                                        Theme.of(context).textTheme.bodySmall,
                                  ),
                                  const SizedBox(height: 8),
                                  Text(item.body),
                                  TextButton.icon(
                                    key: ValueKey(
                                      'achievement-open-conversation-${item.threadId}',
                                    ),
                                    onPressed: () {
                                      if (_valid) {
                                        context
                                            .push('/messages/${item.threadId}');
                                      }
                                    },
                                    icon: const Icon(Icons.chat_bubble_outline),
                                    label: const AppText('فتح المحادثة'),
                                  ),
                                ],
                              ),
                            ),
                          ),
                        if (_loadingMore)
                          const AppRefreshStatus(loading: true)
                        else if (_pageError != null)
                          AppRefreshStatus(
                            error: friendlyApiError(_pageError!),
                            onRetry: () => _load(more: true),
                          )
                        else if (_page?.hasMore == true)
                          AppButton(
                            label: 'تحميل المزيد',
                            onPressed: _loading || _error != null
                                ? null
                                : () => _load(more: true),
                          ),
                      ],
                    ),
                  ),
      );
}

class _AchievementScaffold extends StatelessWidget {
  const _AchievementScaffold({required this.title, required this.child});
  final String title;
  final Widget child;
  @override
  Widget build(BuildContext context) => Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(
          appBar: AppAppBar(title: title),
          body: child,
        ),
      );
}

String _date(BuildContext context, DateTime date) => MaterialLocalizations.of(
      context,
    ).formatCompactDate(date.toUtc().add(const Duration(hours: 3)));
