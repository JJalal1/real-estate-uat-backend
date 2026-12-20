import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/app_components.dart';
import '../../account/data/account_request_scope.dart';
import '../../discovery/data/marketplace_repository.dart';
import '../../discovery/presentation/marketplace_search_panel.dart';
import '../../regions/domain/sanaa_region.dart';
import '../../regions/presentation/governorate_picker.dart';
import '../data/support_workspace_repository.dart';

final _supportMapCodesProvider = FutureProvider.autoDispose.family<Set<String>, bool>(
  (ref, actingAsAgent) async {
    ref.watch(accountRequestScopeProvider);
    ref.watch(supportWorkspaceRevisionProvider);
    final repository = ref.watch(supportWorkspaceRepositoryProvider);
    final dashboard = await (actingAsAgent ? repository.agentDashboard() : repository.dashboard());
    return dashboard.governorateCodes.map(SanaaRegion.code).whereType<String>().toSet();
  },
);

class SupportMapScreen extends ConsumerStatefulWidget {
  const SupportMapScreen({this.actingAsAgent = false, this.embedded = true, super.key});
  final bool actingAsAgent;
  final bool embedded;

  @override
  ConsumerState<SupportMapScreen> createState() => _SupportMapScreenState();
}

class _SupportMapScreenState extends ConsumerState<SupportMapScreen> {
  String? _selectedCode;

  @override
  Widget build(BuildContext context) {
    final scopeProvider = _supportMapCodesProvider(widget.actingAsAgent);
    final scope = ref.watch(scopeProvider);
    final locations = ref.watch(homeLocationsProvider);
    final error = scope.asError?.error ?? locations.asError?.error;
    final codes = scope.asData?.value;
    final locationsData = locations.asData?.value;
    final allowed = locationsData
        ?.where((row) => codes?.contains(SanaaRegion.code(row.governorateCode)) ?? false)
        .toList() ?? const <HomeLocation>[];
    final selected = allowed.isEmpty
        ? null
        : allowed.firstWhere(
            (row) => row.governorateCode == _selectedCode,
            orElse: () => allowed.first,
          );

    if (selected != null && error == null) {
      final code = SanaaRegion.code(selected.governorateCode)!;
      return MarketplaceSearchMapScreen(
        key: ValueKey(code),
        embedded: widget.embedded,
        allowListingCreation: false,
        lockedGovernorateCode: code,
        scopeControl: allowed.length > 1
            ? GovernorateField<String>(
                key: const ValueKey('support-map-governorate'),
                value: selected.governorateCode,
                options: {
                  for (final location in allowed)
                    if (location.governorateCode != null)
                      location.governorateCode!: location.label,
                },
                onChanged: (code) => setState(() => _selectedCode = code),
              )
            : null,
      );
    }

    return Scaffold(
      appBar: AppBar(title: const AppText('الخريطة')),
      body: error != null
          ? AppErrorState(
              message: friendlyApiError(error),
              onRetry: () {
                ref.invalidate(scopeProvider);
                ref.invalidate(homeLocationsProvider);
              },
            )
          : codes == null || locationsData == null
              ? const AppLoadingState(label: 'جارٍ تحميل المحافظات…')
              : const Center(child: AppText('لا توجد محافظات متاحة الآن.')),
    );
  }
}
