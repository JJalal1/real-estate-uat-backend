import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import '../data/marketplace_search_session.dart';
import '../data/smart_search_session.dart';
import '../domain/smart_search_filters.dart';

import '../../../core/theme/app_theme.dart';
import '../../../core/theme/ebroker_design.dart';
import '../../../core/widgets/app_components.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'marketplace_category_filter_sheet.dart';
import 'marketplace_section_screen.dart';

const _purposeLabels = {'': 'كل أغراض العرض', 'rent': 'للإيجار', 'sale': 'للبيع'};
const _categoryLabels = {
  'apartment': 'شقق',
  'house': 'منازل',
  'villa': 'فلل',
  'building': 'عمائر',
  'land': 'أراضٍ',
  'farm': 'مزارع',
  'shop': 'محلات',
  'office': 'مكاتب',
};

class MarketplaceCategoriesScreen extends ConsumerStatefulWidget {
  const MarketplaceCategoriesScreen({
    this.initialPurpose = '',
    this.initialType,
    super.key,
  });

  final String initialPurpose;
  final String? initialType;

  @override
  ConsumerState<MarketplaceCategoriesScreen> createState() =>
      _MarketplaceCategoriesScreenState();
}

class _MarketplaceCategoriesScreenState
    extends ConsumerState<MarketplaceCategoriesScreen> {
  final _savedFilters = <(String, String?), Map<String, Object>>{};
  late String _purpose;
  String? _type;
  final _rentalTypes = <String>{};
  bool _restored = false;
  static const _storageKey = 'aqari.categories.selection.v2';
  String? get _filterType => _purpose == 'rent' && _rentalTypes.length > 1 ? 'rental_residential' : _type;
  List<String> get _types => _purpose == 'rent' && _rentalTypes.isNotEmpty
      ? ['apartment', 'house'].where(_rentalTypes.contains).toList() : _type == null ? [] : [_type!];

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_restored) return;
    _restored = true;
    final saved = PageStorage.maybeOf(context)?.readState(context, identifier: _storageKey);
    if (saved is Map && widget.initialPurpose.isEmpty && widget.initialType == null) {
      if (_purposeLabels.containsKey(saved['purpose'])) _purpose = saved['purpose'] as String;
      _type = _categoryLabels.containsKey(saved['type']) ? saved['type'] as String : null;
      _rentalTypes.addAll((saved['rentalTypes'] as List? ?? []).whereType<String>().where((t) => t == 'apartment' || t == 'house'));
    }
  }
  void _remember() => PageStorage.maybeOf(context)?.writeState(context,
    {'purpose': _purpose, 'type': _type, 'rentalTypes': _rentalTypes.toList()}, identifier: _storageKey);
  void _chooseType(String? type) {
    setState(() {
      if (_purpose == 'rent' && (type == 'apartment' || type == 'house')) {
        if (!_rentalTypes.remove(type)) _rentalTypes.add(type!);
        _type = _rentalTypes.length == 1 ? _rentalTypes.single : null;
      } else { _rentalTypes.clear(); _type = type; }
    });
    _remember();
  }
  Map<String, Object> get _query => {
    ...SmartSearchFilters.fromApiFilters({..._filters,
      if (_purpose.isNotEmpty) 'purpose': _purpose,
      if (_types.length == 1) 'type': _types.single,
      if (_types.length > 1) 'types': _types,
    }).apiFilters.map((k, v) => MapEntry(k, v as Object)),
    'ranked_search': 0,
  };
  Future<void> _openMap() async {
    final owner = ref.read(marketplaceSearchControllerProvider.notifier);
    final token = owner.enterMap(filters: SmartSearchFilters.fromApiFilters(_query));
    await context.push('/marketplace-search-map');
    owner.leaveMap(token);
    await Future<void>.delayed(Duration.zero);
    if (!mounted) return;
    final applied = ref.read(homeSearchResultsProvider).filters;
    final selected = applied.selectedTypes;
    setState(() {
      _purpose = applied.values['purpose']?.toString() ?? '';
      _rentalTypes.clear();
      if (_purpose == 'rent') _rentalTypes.addAll(selected.where((t) => t == 'apartment' || t == 'house'));
      _type = selected.length == 1 ? selected.single : null;
      final filters = Map<String, Object>.from(applied.apiFilters)..remove('type')..remove('types')..remove('purpose');
      _savedFilters[(_purpose, _filterType)] = filters;
    });
    _remember();
  }
  Widget _typeChip(String? type, String label) => Padding(
    padding: const EdgeInsetsDirectional.only(end: 6),
    child: EbrokerCategoryCard(key: ValueKey('marketplace-category-type-${type ?? 'all'}'),
      label: label, icon: type == null ? '' : ebrokerCategoryIcon(type),
      iconOverride: type == null ? Icons.grid_view_outlined : null,
      selected: type == null ? _types.isEmpty : _types.contains(type), onTap: () => _chooseType(type)));


  @override
  void initState() {
    super.initState();
    _purpose = _purposeLabels.containsKey(widget.initialPurpose)
        ? widget.initialPurpose
        : '';
    _type = _categoryLabels.containsKey(widget.initialType)
        ? widget.initialType
        : null;
    if (_purpose == 'rent' && (_type == 'apartment' || _type == 'house')) _rentalTypes.add(_type!);
  }

  Map<String, Object> get _filters =>
      _savedFilters[(_purpose, _filterType)] ?? const {};

  Future<void> _editFilters() async {
    final selection = (_purpose, _filterType);
    var openMap = false;
    final filters = await showMarketplaceCategoryFilters(
      context,
      purpose: _purpose,
      type: _filterType,
      typeLabel: _filterType == 'rental_residential' ? 'شقق ومنازل' : _categoryLabels[_type],
      initial: _filters,
      onMap: () => openMap = true,
    );
    if (!mounted || filters == null) return;
    setState(() => _savedFilters[selection] = filters);
    if (openMap && mounted) await _openMap();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final filters = _filters;
    final query = _query;
    final resultsTitle =
        '${_filterType == 'rental_residential' ? 'شقق ومنازل' : _categoryLabels[_type] ?? 'عقارات'}${_purpose.isEmpty ? '' : ' ${_purposeLabels[_purpose]}'}';
    final scaledLabelSize = MediaQuery.textScalerOf(context).scale(13);
    return AppDirectionality(

      child: Scaffold(
        appBar: const AppAppBar(title: 'الأقسام'),
        body: SafeArea(
          top: false,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Padding(
                padding: const EdgeInsets.fromLTRB(
                  AppLayout.compactPageGutter,
                  12,
                  AppLayout.compactPageGutter,
                  12,
                ),
                child: Row(
                  children: [
                    for (final entry in _purposeLabels.entries) ...[
                      if (entry.key.isNotEmpty) const SizedBox(width: 6),
                      Expanded(
                        child: _PurposeButton(
                          key: ValueKey(
                              'marketplace-category-purpose-${entry.key}'),
                          selected: _purpose == entry.key,
                          label: entry.value,
                          icon: entry.key == 'rent'
                              ? Icons.key_outlined
                              : Icons.sell_outlined,
                          onPressed: () { setState(() => _purpose = entry.key); _remember(); },
                        ),
                      ),
                    ],
                  ],
                ),
              ),
              SizedBox(
                height: (48 + (scaledLabelSize - 13) * 2)
                    .clamp(48.0, double.infinity)
                    .toDouble(),
                child: ListView(
                  key: const PageStorageKey('marketplace-category-types'),
                  scrollDirection: Axis.horizontal,
                  padding: const EdgeInsets.symmetric(
                      horizontal: AppLayout.compactPageGutter),
                  children: [
                    _typeChip(null, 'الكل'),
                    if (_purpose == 'rent') Semantics(container: true, explicitChildNodes: true,
                      label: 'مجموعة إيجار الشقق والمنازل', child: Row(children: [
                        _typeChip('apartment', 'شقق'), _typeChip('house', 'منازل'),
                      ])),
                    for (final entry in _categoryLabels.entries)
                      if (_purpose != 'rent' || (entry.key != 'apartment' && entry.key != 'house'))
                        _typeChip(entry.key, entry.value),
                  ],
                ),
              ),
              Padding(
                padding: const EdgeInsets.fromLTRB(
                  AppLayout.compactPageGutter,
                  10,
                  AppLayout.compactPageGutter,
                  0,
                ),
                child: Row(
                  children: [
                    Expanded(
                      child:
                          Text(resultsTitle, style: theme.textTheme.titleLarge),
                    ),
                    const SizedBox(width: 8),
                    OutlinedButton.icon(
                      key: const ValueKey('marketplace-category-filters'),
                      onPressed: _editFilters,
                      style: OutlinedButton.styleFrom(
                        minimumSize: const Size(48, 30),
                        padding: const EdgeInsets.symmetric(
                            horizontal: 8, vertical: 4),
                        textStyle: theme.textTheme.labelSmall,
                        visualDensity: VisualDensity.standard,
                        tapTargetSize: MaterialTapTargetSize.padded,
                        foregroundColor: scheme.primary,
                        backgroundColor: filters.isEmpty
                            ? scheme.surface
                            : scheme.primaryContainer,
                        side: BorderSide(color: scheme.primary),
                        shape: RoundedRectangleBorder(
                          borderRadius: BorderRadius.circular(8),
                        ),
                      ),
                      icon: const Icon(Icons.tune_rounded, size: 14),
                      label: const AppText('تصفية'),
                    ),
                  ],
                ),
              ),
              Expanded(
                child: MarketplaceListingResults(
                  query: query,
                  compactCards: true,
                  bottomPadding: 16,
                  emptyMessage: 'جرّب تغيير النوع أو شروط التصفية.',
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _PurposeButton extends StatelessWidget {
  const _PurposeButton({
    super.key,
    required this.selected,
    required this.label,
    required this.icon,
    required this.onPressed,
  });

  final bool selected;
  final String label;
  final IconData icon;
  final VoidCallback onPressed;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final radius = BorderRadius.circular(AppRadii.control);

    return Semantics(
      selected: selected,
      child: DecoratedBox(
        decoration: BoxDecoration(
          borderRadius: radius,
          gradient:
              selected ? EbrokerDesign.propertyTypeSelectionGradient : null,
        ),
        child: OutlinedButton(
          onPressed: onPressed,
          style: OutlinedButton.styleFrom(
            minimumSize: const Size(0, 48),
            padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 10),
            foregroundColor: selected ? Colors.white : scheme.onSurface,
            backgroundColor: selected ? Colors.transparent : scheme.surface,
            shape: RoundedRectangleBorder(borderRadius: radius),
            side: BorderSide(
              color: selected ? Colors.transparent : scheme.outlineVariant,
            ),
          ),
          child: Row(
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              Icon(icon,
                  color: selected ? Colors.white : scheme.primary, size: 20),
              const SizedBox(width: 6),
              Flexible(child: Text(label, textAlign: TextAlign.center)),
            ],
          ),
        ),
      ),
    );
  }
}
