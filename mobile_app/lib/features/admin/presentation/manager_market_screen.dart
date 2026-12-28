import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/network/api_error_message.dart';
import '../../../core/widgets/acceptance_network_image.dart';
import '../../../core/widgets/app_components.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import '../../../core/widgets/viewport_media.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/data/private_collection.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../broker/data/broker_repository.dart';
import '../../broker/domain/broker_models.dart';
import '../../broker/presentation/broker_contact_button.dart';
import '../../broker/presentation/broker_public_profile.dart'
    show brokerGovernorates;
import '../../discovery/presentation/marketplace_search_panel.dart';
import '../../properties/data/property_repository.dart';
import '../../regions/presentation/governorate_picker.dart';
import '../data/general_manager_repository.dart';
import '../domain/general_manager_insights.dart';

part 'manager_market_professional_pages.dart';

const _navy = Color(0xFF0C1D36);
const _canvas = Color(0xFFEEF2FB);
const _border = Color(0xFFD5DDF0);
const _teal = Color(0xFF008674);
const _mint = Color(0xFFD7F1EB);
const _amber = Color(0xFFFFEDCD);
const _muted = Color(0xFF48566C);
const _periods = {'day': 'اليوم', '7d': 'آخر ٧ أيام', '30d': 'آخر ٣٠ يومًا'};

const _propertyTypes = {
  'apartment': 'شقق',
  'villa': 'فلل',
  'house': 'منازل',
  'building': 'عمائر',
  'office': 'مكاتب',
  'farm': 'مزارع',
  'land': 'أراضٍ',
  'shop': 'محلات',
  'floor': 'أدوار',
};

final _market = FutureProvider.autoDispose
    .family<GeneralManagerInsights, (String, int?)>((ref, filter) {
  ref.watch(propertyDataRevisionProvider);
  return ref.watch(generalManagerRepositoryProvider).filteredMarket(
        filter.$1,
        governorateId: filter.$2,
      );
});

class ManagerMarketScreen extends ConsumerStatefulWidget {
  const ManagerMarketScreen({super.key});

  @override
  ConsumerState<ManagerMarketScreen> createState() =>
      _ManagerMarketScreenState();
}

class _ManagerMarketScreenState extends ConsumerState<ManagerMarketScreen> {
  String _period = '7d';
  int? _province;
  Map<int, String> _provinceNames = {};

  void _open(String title, Widget Function() page) {
    final scope = ref.read(accountRequestScopeProvider);
    if (!scope.isCurrent) return;
    Navigator.of(context).push<void>(MaterialPageRoute(
      builder: (_) => ActorBoundPage(
        title: title,
        requestScope: scope,
        builder: (_) => page(),
      ),
    ));
  }

  @override
  Widget build(BuildContext context) {
    final provider = _market((_period, _province));
    final result = ref.watch(provider);
    final data = result.asData?.value;
    if (data != null) {
      _provinceNames = {
        for (final province in data.marketList('governorates'))
          if (province['id'] is num && province['name'] is String)
            (province['id'] as num).toInt(): province['name'] as String,
      };
    }

    Future<void> refresh() async {
      try {
        ref.invalidate(provider);
        await ref.read(provider.future);
      } catch (_) {
        // The watched request shows the error and retry action.
      }
    }

    return _MarketScaffold(
      title: 'السوق',
      body: Column(children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 12),
          child: Row(children: [
            Expanded(
              flex: 11,
              child: GovernorateField<int>(
                value: _province,
                decoration: const InputDecoration(isDense: true),
                options: {null: 'كل المحافظات', ..._provinceNames},
                onChanged: (province) => setState(() => _province = province),
              ),
            ),
            const SizedBox(width: 10),
            Expanded(
              flex: 9,
              child: _MarketFilter<String>(
                label: _periods[_period]!,
                icon: Icons.calendar_today_outlined,
                selected: _period,
                options: _periods,
                onSelected: (period) => setState(() => _period = period),
              ),
            ),
          ]),
        ),
        Expanded(
            child: RefreshIndicator(
          onRefresh: refresh,
          child: ListView(
            physics: const AlwaysScrollableScrollPhysics(),
            padding: const EdgeInsets.fromLTRB(16, 3, 16, 20),
            children: [
              ...result.when(
                loading: () => const <Widget>[AppLoadingState()],
                error: (error, _) => [
                  AppErrorState(
                    message: friendlyApiError(error),
                    onRetry: () => ref.invalidate(provider),
                  ),
                ],
                data: _sections,
              ),
              const SizedBox(height: 6),
              _MarketLink(
                label: 'خريطة العقارات',
                icon: Icons.map_outlined,
                onTap: () => _open(
                    'خريطة العقارات',
                    () => const MarketplaceSearchMapScreen(
                        allowListingCreation: false)),
              ),
              const SizedBox(height: 8),
              Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Expanded(
                  child: _MarketLink(
                    label: 'دليل الدلالين والمكاتب',
                    icon: Icons.groups_outlined,
                    onTap: () => _open('دليل الدلالين والمكاتب',
                        () => const _ManagerBrokerDirectoryScreen()),
                  ),
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: _MarketLink(
                    label: 'التحقق المهني',
                    icon: Icons.verified_user_outlined,
                    onTap: () {
                      final province = _province;
                      _open(
                          'طلبات التوثيق المهني',
                          () => _ManagerVerificationScreen(
                              governorateId: province));
                    },
                  ),
                ),
              ]),
            ],
          ),
        )),
      ]),
    );
  }

  List<Widget> _sections(GeneralManagerInsights data) {
    final deals = _map(data.market['deals']);
    final dealsByGovernorate = _rows(deals['by_governorate'])
        .where((row) => _province != null || data.value(row, 'total') > 0)
        .toList();
    final registrations = _map(data.market['registrations']);
    final registrationsByGovernorate = _rows(registrations['by_governorate']);
    final typeTotals = {
      for (final item in data.marketList('by_type'))
        item['type'].toString(): data.value(item, 'total'),
    };
    final typeOrder = [
      for (final type in _propertyTypes.keys)
        if (type != 'floor' || typeTotals.containsKey(type)) type,
      for (final type in typeTotals.keys)
        if (!_propertyTypes.containsKey(type)) type,
    ];
    return [
      _DealSummary(
        total: data.value(deals, 'total'),
        sale: data.value(deals, 'sale'),
        rent: data.value(deals, 'rent'),
      ),
      const SizedBox(height: 12),
      _ProvinceTable(
        title: 'الصفقات حسب المحافظة',
        headers: const ['المحافظة', 'المكتملة', 'بيع', 'إيجار'],
        rows: [
          for (final row in dealsByGovernorate)
            [
              row['name']?.toString() ?? 'غير محدد',
              _number(data.value(row, 'total')),
              _number(data.value(row, 'sale')),
              _number(data.value(row, 'rent')),
            ],
        ],
        emptyLabel: 'لا توجد صفقات مكتملة خلال الفترة.',
      ),
      const SizedBox(height: 16),
      const _MarketHeading('الإعلانات الآن'),
      const SizedBox(height: 8),
      Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Expanded(
          child: _ListingTotal(
            label: 'منشورة الآن',
            total: data.marketCount('published_properties'),
            color: _mint,
          ),
        ),
        const SizedBox(width: 8),
        Expanded(
          child: _ListingTotal(
            label: 'بانتظار المراجعة',
            total: data.marketCount('pending_listing_reviews'),
            color: _amber,
          ),
        ),
      ]),
      const SizedBox(height: 16),
      const _MarketHeading('المنشور حسب نوع العقار'),
      const SizedBox(height: 8),
      _Panel(
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 3),
        child: Table(
          border: const TableBorder(
            horizontalInside: BorderSide(color: _border, width: .6),
            verticalInside: BorderSide(color: _border, width: .6),
          ),
          children: [
            for (var i = 0; i < typeOrder.length; i += 2)
              TableRow(children: [
                _PropertyTotal(typeOrder[i], typeTotals[typeOrder[i]] ?? 0),
                if (i + 1 < typeOrder.length)
                  _PropertyTotal(
                      typeOrder[i + 1], typeTotals[typeOrder[i + 1]] ?? 0)
                else
                  const SizedBox.shrink(),
              ]),
          ],
        ),
      ),
      const SizedBox(height: 9),
      Row(children: [
        const Expanded(child: _MarketHeading('التسجيلات الجديدة')),
        TextButton(
          onPressed: () => _open(
              'التسجيلات حسب المحافظة',
              () => _MarketScaffold(
                    title: 'التسجيلات حسب المحافظة',
                    centerTitle: true,
                    body:
                        ListView(padding: const EdgeInsets.all(16), children: [
                      _ProvinceTable(
                        title: _provinceNames[_province] ?? 'كل المحافظات',
                        subtitle: _periods[_period],
                        headers: const [
                          'المحافظة',
                          'مستخدمون',
                          'دلالون',
                          'مكاتب'
                        ],
                        rows: [
                          for (final row in registrationsByGovernorate)
                            [
                              row['name']?.toString() ?? 'غير محدد',
                              _number(data.value(row, 'users')),
                              _number(data.value(row, 'brokers')),
                              _number(data.value(row, 'offices')),
                            ],
                        ],
                        emptyLabel: 'لا توجد تسجيلات جديدة خلال الفترة.',
                      ),
                    ]),
                  )),
          style: TextButton.styleFrom(foregroundColor: _teal),
          child: const AppText('حسب المحافظة'),
        ),
      ]),
      const SizedBox(height: 4),
      _Panel(
        padding: const EdgeInsets.symmetric(vertical: 12, horizontal: 4),
        child: Row(children: [
          Expanded(
              child:
                  _MarketCount('مستخدمون', data.value(registrations, 'users'))),
          const _VerticalRule(height: 46),
          Expanded(
              child:
                  _MarketCount('دلالون', data.value(registrations, 'brokers'))),
          const _VerticalRule(height: 46),
          Expanded(
              child:
                  _MarketCount('مكاتب', data.value(registrations, 'offices'))),
        ]),
      ),
      const SizedBox(height: 10),
    ];
  }
}

String _number(int value) => arabicDigits(value
    .toString()
    .replaceAllMapped(RegExp(r'\B(?=(\d{3})+(?!\d))'), (_) => '٬'));

Map<String, dynamic> _map(Object? source) =>
    source is Map ? Map<String, dynamic>.from(source) : const {};

List<Map<String, dynamic>> _rows(Object? source) =>
    source is List ? source.whereType<Map>().map(_map).toList() : const [];

class _MarketScaffold extends StatelessWidget {
  const _MarketScaffold(
      {required this.title, required this.body, this.centerTitle = false});

  final String title;
  final Widget body;
  final bool centerTitle;

  @override
  Widget build(BuildContext context) => AppDirectionality(

        child: Scaffold(
          backgroundColor: _canvas,
          appBar: AppBar(
            title: Text(title,
                style: const TextStyle(
                  color: _navy,
                  fontWeight: FontWeight.w800,
                  fontSize: 22,
                )),
            titleSpacing: 16,
            centerTitle: centerTitle,
            foregroundColor: _navy,
            backgroundColor: Colors.white,
            surfaceTintColor: Colors.transparent,
          ),
          body: body,
        ),
      );
}

class _MarketFilter<T> extends StatelessWidget {
  const _MarketFilter({
    required this.label,
    required this.icon,
    required this.selected,
    required this.options,
    required this.onSelected,
  });

  final String label;
  final IconData icon;
  final T selected;
  final Map<T, String> options;
  final ValueChanged<T> onSelected;

  @override
  Widget build(BuildContext context) => PopupMenuButton<(T,)>(
        initialValue: (selected,),
        tooltip: label,
        onSelected: (option) => onSelected(option.$1),
        itemBuilder: (_) => [
          for (final entry in options.entries)
            PopupMenuItem(value: (entry.key,), child: Text(entry.value)),
        ],
        child: _Panel(
          padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 10),
          child: Row(children: [
            Icon(icon, color: _teal, size: 19),
            const SizedBox(width: 7),
            Flexible(
                child: Text(label,
                    style: const TextStyle(
                      color: _navy,
                      fontWeight: FontWeight.w600,
                      fontSize: 13,
                    ))),
          ]),
        ),
      );
}

class _Panel extends StatelessWidget {
  const _Panel({required this.child, this.padding = const EdgeInsets.all(12)});

  final Widget child;
  final EdgeInsetsGeometry padding;

  @override
  Widget build(BuildContext context) => Container(
        padding: padding,
        decoration: BoxDecoration(
          color: Colors.white,
          borderRadius: BorderRadius.circular(12),
          border: Border.all(color: _border),
        ),
        child: child,
      );
}

class _MarketHeading extends StatelessWidget {
  const _MarketHeading(this.title);

  final String title;

  @override
  Widget build(BuildContext context) => Text(title,
      style: const TextStyle(
        color: _navy,
        fontWeight: FontWeight.w800,
        fontSize: 18,
      ));
}

class _DealSummary extends StatelessWidget {
  const _DealSummary(
      {required this.total, required this.sale, required this.rent});

  final int total;
  final int sale;
  final int rent;

  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.fromLTRB(14, 10, 14, 8),
        decoration: BoxDecoration(
          color: const Color(0xFF112640),
          borderRadius: BorderRadius.circular(12),
        ),
        child: DefaultTextStyle(
          style: Theme.of(context)
              .textTheme
              .bodyMedium!
              .copyWith(color: Colors.white),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              const AppText('الصفقات المكتملة',
                  style: TextStyle(
                    fontWeight: FontWeight.w800,
                    fontSize: 19,
                  )),
              Text(_number(total),
                  style: const TextStyle(
                    fontWeight: FontWeight.w900,
                    fontSize: 45,
                    height: 1.25,
                  )),
              const Divider(height: 12, color: Colors.white38),
              Row(children: [
                Expanded(child: _DealCount(label: 'بيع', total: sale)),
                const _VerticalRule(height: 25, color: Colors.white38),
                Expanded(child: _DealCount(label: 'إيجار', total: rent)),
              ]),
            ],
          ),
        ),
      );
}

class _DealCount extends StatelessWidget {
  const _DealCount({required this.label, required this.total});

  final String label;
  final int total;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.symmetric(horizontal: 12),
        child: Row(children: [
          Expanded(child: Text(label, style: const TextStyle(fontSize: 15))),
          Text(_number(total),
              style: const TextStyle(
                fontSize: 18,
                fontWeight: FontWeight.w800,
              )),
        ]),
      );
}

class _ProvinceTable extends StatelessWidget {
  const _ProvinceTable({
    required this.title,
    required this.headers,
    required this.rows,
    required this.emptyLabel,
    this.subtitle,
  });

  final String title;
  final List<String> headers;
  final List<List<String>> rows;
  final String emptyLabel;
  final String? subtitle;

  @override
  Widget build(BuildContext context) => _Panel(
        padding: const EdgeInsets.all(10),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          _MarketHeading(title),
          if (subtitle case final label?)
            Text(label, style: const TextStyle(color: _muted)),
          const SizedBox(height: 9),
          if (rows.isEmpty)
            Text(emptyLabel, style: const TextStyle(color: _muted))
          else
            Table(
              defaultVerticalAlignment: TableCellVerticalAlignment.middle,
              columnWidths: const {
                0: FlexColumnWidth(1.65),
                1: FlexColumnWidth(1.15)
              },
              border: const TableBorder(
                horizontalInside: BorderSide(color: _border, width: .7),
              ),
              children: [
                TableRow(
                  decoration: BoxDecoration(
                    color: _mint,
                    borderRadius: BorderRadius.circular(7),
                  ),
                  children: _cells(headers, isHeader: true),
                ),
                for (final row in rows) TableRow(children: _cells(row)),
              ],
            ),
        ]),
      );

  List<Widget> _cells(List<String> values, {bool isHeader = false}) => [
        for (var i = 0; i < values.length; i++)
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: 4, vertical: 6),
            child: Text(
              values[i],
              textAlign: i == 0 ? TextAlign.start : TextAlign.center,
              style: TextStyle(
                color: _navy,
                fontSize: isHeader ? 12 : 14,
                fontWeight:
                    isHeader || i > 0 ? FontWeight.w700 : FontWeight.w500,
              ),
            ),
          ),
      ];
}

class _ListingTotal extends StatelessWidget {
  const _ListingTotal(
      {required this.label, required this.total, required this.color});

  final String label;
  final int total;
  final Color color;

  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 9),
        decoration: BoxDecoration(
            color: color, borderRadius: BorderRadius.circular(12)),
        alignment: Alignment.center,
        child: _MarketCount(label, total, numberFirst: true),
      );
}

class _MarketCount extends StatelessWidget {
  const _MarketCount(this.label, this.total, {this.numberFirst = false});

  final String label;
  final int total;
  final bool numberFirst;

  @override
  Widget build(BuildContext context) {
    final name = Text(label,
        textAlign: TextAlign.center,
        style: TextStyle(
          color: numberFirst ? _navy : _muted,
          fontWeight: numberFirst ? FontWeight.w600 : FontWeight.w500,
          fontSize: 13,
        ));
    final amount = Text(_number(total),
        textAlign: TextAlign.center,
        style: const TextStyle(
          color: _navy,
          fontWeight: FontWeight.w900,
          fontSize: 28,
          height: 1.2,
        ));
    return Column(children: numberFirst ? [amount, name] : [name, amount]);
  }
}

class _PropertyTotal extends StatelessWidget {
  const _PropertyTotal(this.type, this.total);

  final String type;
  final int total;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 7),
        child: Row(children: [
          Expanded(
              child: Text(
            _propertyTypes[type] ?? ebrokerPropertyTypeLabel(type),
            style: const TextStyle(color: _navy, fontSize: 13),
          )),
          Text(_number(total),
              style: const TextStyle(
                color: _navy,
                fontWeight: FontWeight.w800,
                fontSize: 16,
              )),
        ]),
      );
}

class _VerticalRule extends StatelessWidget {
  const _VerticalRule({required this.height, this.color = _border});

  final double height;
  final Color color;

  @override
  Widget build(BuildContext context) =>
      Container(width: 1, height: height, color: color);
}

class _MarketLink extends StatelessWidget {
  const _MarketLink(
      {required this.label, required this.icon, required this.onTap});

  final String label;
  final IconData icon;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) => Material(
        shape: RoundedRectangleBorder(
          side: const BorderSide(color: _border),
          borderRadius: BorderRadius.circular(12),
        ),
        clipBehavior: Clip.antiAlias,
        color: Colors.white,
        child: InkWell(
          onTap: onTap,
          child: ConstrainedBox(
            constraints: const BoxConstraints(minHeight: 56),
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 7),
              child: Row(children: [
                Icon(icon, color: _teal, size: 24),
                const SizedBox(width: 9),
                Expanded(
                    child: Text(label,
                        style: const TextStyle(
                          color: _navy,
                          fontSize: 13,
                          fontWeight: FontWeight.w600,
                        ))),
              ]),
            ),
          ),
        ),
      );
}
