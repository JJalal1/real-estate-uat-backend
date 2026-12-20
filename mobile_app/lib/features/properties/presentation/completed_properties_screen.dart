import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../data/my_listings_pages.dart';
import 'property_summary_card.dart';

class CompletedPropertiesScreen extends StatelessWidget {
  const CompletedPropertiesScreen({super.key});

  @override
  Widget build(BuildContext context) => ActorBoundPage(
    title: 'العقارات المكتملة',
    builder: (_) => const _CompletedPropertiesBody(),
  );
}

class _CompletedPropertiesBody extends ConsumerStatefulWidget {
  const _CompletedPropertiesBody();
  @override
  ConsumerState<_CompletedPropertiesBody> createState() =>
      _CompletedPropertiesBodyState();
}

class _CompletedPropertiesBodyState
    extends ConsumerState<_CompletedPropertiesBody> {
  String _completion = 'all';

  @override
  Widget build(BuildContext context) {
    final state = ref.watch(completedListingsPagesProvider(_completion));
    final controller = ref.read(
      completedListingsPagesProvider(_completion).notifier,
    );
    return AppDirectionality(

      child: Scaffold(
        appBar: const AppAppBar(title: 'العقارات المكتملة'),
        body: Column(
          children: [
            Padding(
              padding: const EdgeInsets.all(12),
              child: Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  for (final filter in const {
                    'all': 'الكل',
                    'sold': 'تم البيع',
                    'rented': 'تم التأجير',
                  }.entries)
                    AppFilterChip(
                      key: ValueKey('completed-filter-${filter.key}'),
                      label: filter.value,
                      selected: _completion == filter.key,
                      onSelected: (_) =>
                          setState(() => _completion = filter.key),
                    ),
                ],
              ),
            ),
            Expanded(
              child: state.page == null && state.loading
                  ? const AppLoadingState()
                  : state.page == null && state.error != null
                  ? AppErrorState(
                      message: friendlyApiError(state.error!),
                      onRetry: controller.refresh,
                    )
                  : RefreshIndicator(
                      onRefresh: controller.refresh,
                      child: ListView(
                        key: ValueKey((
                          'completed-properties',
                          _completion,
                          controller,
                        )),
                        padding: const EdgeInsets.fromLTRB(16, 0, 16, 24),
                        physics: const AlwaysScrollableScrollPhysics(),
                        children: [
                          if (state.loading || state.error != null)
                            AppRefreshStatus(
                              loading: state.loading,
                              error: state.error == null
                                  ? null
                                  : friendlyApiError(state.error!),
                              onRetry: controller.refresh,
                            ),
                          if (state.items.isEmpty)
                            const AppEmptyState(
                              title: 'لا توجد عقارات مكتملة في هذه التصفية',
                              message:
                                  'تظهر هنا العقارات بعد تأكيد بيعها أو تأجيرها.',
                              icon: Icons.inventory_2_outlined,
                            ),
                          for (final item in state.items)
                            Padding(
                              padding: const EdgeInsets.only(bottom: 12),
                              child: ListingPropertyCard(
                                key: ValueKey('completed-property-${item.id}'),
                                property: item.toSummary(),
                                price: item.price.toString(),
                                authenticatedImages: true,
                                badge: AppStatusBadge(
                                  label: item.availabilityStatus == 'rented'
                                      ? 'تم التأجير'
                                      : 'تم البيع',
                                  tone: AppStatusTone.success,
                                ),
                                onTap: () =>
                                    context.push('/properties/${item.id}'),
                              ),
                            ),
                          if (state.loadingMore)
                            const AppRefreshStatus(loading: true)
                          else if (state.pageError != null)
                            AppRefreshStatus(
                              error: friendlyApiError(state.pageError!),
                              onRetry: controller.loadMore,
                            )
                          else if (state.page?.hasMore == true)
                            AppButton(
                              key: const ValueKey('completed-properties-more'),
                              label: 'تحميل المزيد',
                              onPressed: state.loading || state.error != null
                                  ? null
                                  : controller.loadMore,
                            ),
                        ],
                      ),
                    ),
            ),
          ],
        ),
      ),
    );
  }
}
