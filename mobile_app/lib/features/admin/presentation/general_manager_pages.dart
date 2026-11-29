import 'package:go_router/go_router.dart';

import 'package:flutter/material.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../account/data/account_request_scope.dart';
import '../../account/presentation/actor_scoped_page.dart';
import '../../../core/widgets/app_components.dart';
import '../../discovery/presentation/marketplace_search_panel.dart';
import 'general_manager_accounts_screen.dart';
import 'general_manager_operations_screen.dart' show openExecutiveRecords;
import '../../financial/data/financial_repository.dart';
import '../../financial/domain/financial_models.dart' show financialAmounts;
import '../../properties/data/property_repository.dart';
import '../data/general_manager_repository.dart';
import '../domain/general_manager_insights.dart';

class GeneralManagerHomeScreen extends ConsumerWidget {
  const GeneralManagerHomeScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    return _ExecutiveDataPage(
      title: 'الرئيسية',
      builder: (context, data, refresh) {
        final overdue = data.overviewCount('overdue_support_tasks');
        final escalated = data.overviewCount('escalated_support_tasks');
        final critical = data.overviewCount('critical_reports');
        final reviewBacklog = data.overviewCount('pending_listing_reviews');
        final verificationBacklog = data.overviewCount('pending_verifications');
        final urgentAttention = data.overview.containsKey('support_intervention_count')
            ? data.overviewCount('support_intervention_count')
            : overdue + escalated + critical;

        return ListView(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 32),
          children: [
            _ExecutiveHero(
              healthy: urgentAttention == 0,
              title: urgentAttention == 0
                  ? 'المنصة تعمل بصورة طبيعية'
                  : 'هناك $urgentAttention أمور تحتاج تدخلك',
              subtitle: urgentAttention == 0
                  ? 'لا توجد حالات حرجة أو متأخرة أو مصعدة حاليًا.'
                  : 'ركّز على الاستثناءات، واترك الأعمال اليومية لفريق الدعم.',
            ),
            const SizedBox(height: 20),
            const _SectionTitle('يحتاج تدخلك الآن'),
            const SizedBox(height: 10),
            if (urgentAttention == 0)
              const _InfoPanel(
                icon: Icons.check_circle_outline,
                title: 'لا توجد استثناءات حرجة',
                subtitle: 'انتقل إلى السوق أو الإدارة لمتابعة الأداء والنمو.',
              )
            else
              _MetricGrid(items: [
                if (overdue > 0)
                  _Metric('حالات دعم متأخرة', overdue, Icons.timer_off_outlined,
                      onTap: () => _openOperations(context, data)),
                if (escalated > 0)
                  _Metric('حالات مصعدة', escalated, Icons.trending_up,
                      onTap: () => _openOperations(context, data)),
                if (critical > 0)
                  _Metric('بلاغات حرجة', critical, Icons.crisis_alert_outlined,
                      onTap: () => _openOperations(context, data)),
              ]),
            const SizedBox(height: 24),
            const _SectionTitle('حالة التشغيل'),
            const SizedBox(height: 10),
            _MetricGrid(items: [
              _Metric('إعلانات قيد المراجعة', reviewBacklog,
                  Icons.fact_check_outlined,
                  onTap: () => _openOperations(context, data)),
              _Metric('طلبات تحقق معلقة', verificationBacklog,
                  Icons.verified_user_outlined,
                  onTap: () => _openOperations(context, data)),
              _Metric(
                  'أعمال دعم مفتوحة',
                  data.overviewCount('open_support_tasks'),
                  Icons.support_agent_outlined,
                  onTap: () => _openOperations(context, data)),
            ]),
            const SizedBox(height: 24),
            const _SectionTitle('أداء اليوم'),
            const SizedBox(height: 10),
            _MetricGrid(items: [
              _Metric('مستخدمون جدد', data.todayCount('new_users'),
                  Icons.person_add_alt_1_outlined,
                  onTap: () => _openPeople(context, data)),
              _Metric(
                  'عقارات نُشرت اليوم',
                  data.todayCount('published_properties'),
                  Icons.add_home_work_outlined,
                  onTap: () => _openMarket(context, data)),
              _Metric('أعمال دعم جديدة', data.todayCount('new_support_tasks'),
                  Icons.support_agent_outlined,
                  onTap: () => _openOperations(context, data)),
            ]),
            const SizedBox(height: 24),
            _SectionTitle('السوق والمنصة',
                actionLabel: 'عرض السوق',
                onAction: () => _openMarket(context, data)),
            const SizedBox(height: 10),
            _MetricGrid(items: [
              _Metric(
                  'العقارات المنشورة',
                  data.marketCount('published_properties'),
                  Icons.apartment_outlined,
                  onTap: () => context.push('/marketplace-section?section=latest')),
              _Metric('للبيع', data.marketCount('published_sale'),
                  Icons.sell_outlined,
                  onTap: () => context.push('/marketplace-section?section=sale')),
              _Metric('للإيجار', data.marketCount('published_rent'),
                  Icons.key_outlined,
                  onTap: () => context.push('/marketplace-section?section=rent')),
              _Metric('الدلالون الموثقون', data.marketCount('approved_brokers'),
                  Icons.real_estate_agent_outlined,
                  onTap: () => _openProfessionals(context, data)),
            ]),
            const SizedBox(height: 24),
            _SectionTitle('المنظمة',
                actionLabel: 'عرض الفريق', onAction: () => _openTeam(context)),
            const SizedBox(height: 10),
            _MetricGrid(items: [
              _Metric('موظفو الدعم', data.teamCount('support_agents'),
                  Icons.support_agent_outlined,
                  onTap: () => _openTeam(context)),
              _Metric('مديرو الدعم', data.teamCount('support_managers'),
                  Icons.supervisor_account_outlined,
                  onTap: () => _openTeam(context)),
            ]),
          ],
        );
      },
    );
  }
}

class GeneralManagerMarketScreen extends ConsumerWidget {
  const GeneralManagerMarketScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    return _ExecutiveDataPage(
      title: 'السوق',
      marketOnly: true,
      builder: (context, data, refresh) {
        final types = data.marketList('by_type');
        return ListView(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 32),
          physics: const AlwaysScrollableScrollPhysics(),
          children: [
            const _SectionTitle('العقارات'),
            const SizedBox(height: 10),
            _MetricGrid(items: [
              _Metric('إجمالي العقارات', data.marketCount('properties_total'),
                  Icons.home_work_outlined),
              _Metric('المنشور حاليًا', data.marketCount('published_properties'),
                  Icons.verified_outlined),
              _Metric('بيع', data.marketCount('published_sale'),
                  Icons.sell_outlined),
              _Metric('إيجار', data.marketCount('published_rent'),
                  Icons.key_outlined),
            ]),
            const SizedBox(height: 20),
            Card(
              child: ListTile(
                leading: const Icon(Icons.map_outlined),
                title: const Text('خريطة العقارات'),
                trailing: const Icon(Icons.chevron_left),
                onTap: () {
                  final scope = ref.read(accountRequestScopeProvider);
                  Navigator.of(context).push<void>(MaterialPageRoute(
                    builder: (_) => ActorBoundPage(
                      title: 'خريطة العقارات',
                      requestScope: scope,
                      builder: (_) => const MarketplaceSearchMapScreen(allowListingCreation: false),
                    ),
                  ));
                },
              ),
            ),
            Card(
              child: ListTile(
                leading: const Icon(Icons.table_chart_outlined),
                title: const Text('توزيع العقارات حسب المحافظة'),
                trailing: const Icon(Icons.chevron_left),
                onTap: () {
                  final scope = ref.read(accountRequestScopeProvider);
                  Navigator.of(context).push<void>(MaterialPageRoute(
                    builder: (_) => ActorBoundPage(
                      title: 'توزيع العقارات',
                      requestScope: scope,
                      builder: (_) => GeneralManagerPropertyDistributionScreen(
                          initialInsights: data),
                    ),
                  ));
                },
              ),
            ),
            const SizedBox(height: 20),
            const _SectionTitle('المنشور حسب نوع العقار'),
            const SizedBox(height: 8),
            if (types.isEmpty)
              const _EmptyPanel('لا توجد عقارات منشورة.')
            else
              _DataList(
                rows: types.map((row) => _DataRow(
                    _propertyTypeLabel(row['type']?.toString() ?? ''),
                    _asInt(row['total']))).toList(growable: false),
              ),
            const SizedBox(height: 20),
            _SectionTitle('الدلالون والمكاتب',
                actionLabel: 'تفاصيل',
                onAction: () => _openProfessionals(context, data)),
            const SizedBox(height: 10),
            _MetricGrid(items: [
              _Metric('دلالون موثقون', data.marketCount('approved_brokers'),
                  Icons.real_estate_agent_outlined,
                  onTap: () => _openProfessionals(context, data)),
              _Metric('مكاتب موثقة', data.marketCount('approved_offices'),
                  Icons.business_outlined,
                  onTap: () => openExecutiveRecords(context, 'مكاتب موثقة', 'offices')),
              _Metric(
                  'تحقق مهني معلق',
                  data.marketCount('pending_professional_verifications'),
                  Icons.hourglass_top_outlined,
                  onTap: () => openExecutiveRecords(context, 'التحقق المهني المعلّق', 'verifications')),
            ]),
          ],
        );
      },
    );
  }
}

class GeneralManagerAdministrationScreen extends StatelessWidget {
  const GeneralManagerAdministrationScreen({super.key});

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        appBar: AppBar(title: const Text('الإدارة')),
        body: ListView(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 32),
          children: [
            const _InfoPanel(
              icon: Icons.account_tree_outlined,
              title: 'إدارة المنظمة لا إدارة الطلبات',
              subtitle:
                  'تابع الأشخاص والهيكل والنطاقات والصلاحيات، واترك معالجة الطلبات اليومية لفريق الدعم.',
            ),
            const SizedBox(height: 22),
            const _SectionTitle('الموظفون والهيكل'),
            const SizedBox(height: 8),
            _AdminTile(
              icon: Icons.groups_2_outlined,
              title: 'الموظفون والفرق',
              subtitle:
                  'ملخص تنفيذي سريع لأداء موظفي ومديري الدعم بدون فتح قائمة الطلبات.',
              onTap: () => _openTeam(context),
            ),
            _AdminTile(
              icon: Icons.admin_panel_settings_outlined,
              title: 'الحسابات والأدوار والصلاحيات',
              subtitle:
                  'أداة متقدمة لتغيير الأدوار والصلاحيات ومراجعة أثرها الإداري.',
              onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(
                  builder: (_) => const GeneralManagerAccountsScreen())),
            ),
            const SizedBox(height: 18),
            const _SectionTitle('المناطق والتوزيع'),
            const SizedBox(height: 8),
            _AdminTile(
              icon: Icons.map_outlined,
              title: 'توزيع العقارات حسب المحافظة',
              subtitle: 'إجمالي العقارات المنشورة حسب المحافظة والغرض.',
              onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(
                  builder: (_) => const GeneralManagerPropertyDistributionScreen())),
            ),
            const SizedBox(height: 18),
            const _SectionTitle('الهيكل الإداري'),
            const SizedBox(height: 8),
            const _InfoPanel(
              icon: Icons.schema_outlined,
              title: 'المدير الرئيسي ← المدير الفرعي ← مدير الدعم ← موظف الدعم',
              subtitle:
                  'الهيكل والصلاحيات الجغرافية التفصيلية ستُفعّل عند تنظيم مدير الدعم وموظف الدعم حتى تبقى الصلاحيات Backend-authoritative وآمنة.',
            ),
          ],
        ),
      ),
    );
  }
}

class GeneralManagerReportsScreen extends ConsumerStatefulWidget {
  const GeneralManagerReportsScreen({super.key});

  @override
  ConsumerState<GeneralManagerReportsScreen> createState() =>
      _GeneralManagerReportsScreenState();
}

class _GeneralManagerReportsScreenState
    extends ConsumerState<GeneralManagerReportsScreen> {
  String _period = 'day';
  late Future<Map<String, dynamic>> _finance;

  @override
  void initState() {
    super.initState();
    _finance = ref.read(financialRepositoryProvider).adminSummary();
    _finance.ignore();
  }

  void _refreshFinance() {
    setState(() {
      _finance = ref.read(financialRepositoryProvider).adminSummary();
      _finance.ignore();
    });
  }

  @override
  Widget build(BuildContext context) {
    return _ExecutiveDataPage(
      title: 'التقارير',
      onRefresh: _refreshFinance,
      builder: (context, data, refresh) {
        final periodData = data.period(_period);
        final journeyRows = <_DataRow>[
          if (data.journeyCount('conversations') != null)
            _DataRow('المحادثات', data.journeyCount('conversations')!),
          if (data.journeyCount('viewings') != null)
            _DataRow('طلبات المعاينة', data.journeyCount('viewings')!),
          if (data.journeyCount('agreements') != null)
            _DataRow('الاتفاقات', data.journeyCount('agreements')!),
          if (data.journeyCount('rental_contracts') != null)
            _DataRow('عقود الإيجار داخل التطبيق',
                data.journeyCount('rental_contracts')!),
        ];
        int p(String key) => _asInt(periodData[key]);
        return ListView(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 32),
          children: [
            const _InfoPanel(
              icon: Icons.analytics_outlined,
              title: 'تقارير مبنية على البيانات الفعلية',
              subtitle:
                  'لا تظهر أرباحًا أو تقييمات أو نسب نجاح غير قابلة للحساب من النظام الحالي.',
            ),
            const SizedBox(height: 16),
            EbrokerSegmentedButton<String>(
              segments: const [
                ButtonSegment(value: 'day', label: Text('اليوم')),
                ButtonSegment(value: '7d', label: Text('7 أيام')),
                ButtonSegment(value: '30d', label: Text('30 يوم')),
              ],
              selected: {_period},
              onSelectionChanged: (value) =>
                  setState(() => _period = value.first),
            ),
            const SizedBox(height: 22),
            const _SectionTitle('ملخص الفترة'),
            const SizedBox(height: 10),
            _MetricGrid(items: [
              _Metric('مستخدمون جدد', p('new_users'),
                  Icons.person_add_alt_1_outlined,
                  onTap: () => _openPeople(context, data)),
              _Metric('عقارات منشورة', p('published_properties'),
                  Icons.home_work_outlined,
                  onTap: () => _openMarket(context, data)),
              _Metric('أعمال دعم جديدة', p('new_support_tasks'),
                  Icons.support_agent_outlined,
                  onTap: () => _openOperations(context, data)),
            ]),
            const SizedBox(height: 22),
            const _SectionTitle('رحلة العقار داخل المنصة'),
            const SizedBox(height: 8),
            if (journeyRows.isEmpty)
              const _EmptyPanel(
                  'لا توجد جداول رحلة متاحة للتقرير في هذه البيئة.')
            else
              _DataList(rows: journeyRows),
            const SizedBox(height: 22),
            const _SectionTitle('المالية'),
            const SizedBox(height: 8),
            FutureBuilder<Map<String, dynamic>>(
              future: _finance,
              builder: (context, snapshot) {
                if (snapshot.connectionState == ConnectionState.waiting) {
                  return const AppLoadingState(label: 'جارٍ تحميل الملخص المالي…');
                }
                if (snapshot.hasError) {
                  return AppErrorState(message: friendlyApiError(snapshot.error!), onRetry: _refreshFinance);
                }
                final finance = snapshot.data ?? const <String, dynamic>{};
                int count(String key) => _asInt(finance[key]);
                Iterable<_DataRow> amounts(String label, String key) =>
                    financialAmounts(finance, key).entries.map((balance) =>
                        _DataRow(label, _formatMoney(balance.value, balance.key)));
                return Column(
                  children: [
                    _MetricGrid(items: [
                      _Metric(
                          'بانتظار التحقق',
                          count('payments_waiting_review'),
                          Icons.receipt_long_outlined),
                      _Metric('حسابات متأخرة', count('overdue_accounts'),
                          Icons.warning_amber_outlined),
                      _Metric('نزاعات مفتوحة', count('open_disputes'),
                          Icons.gavel_outlined),
                    ]),
                    const SizedBox(height: 8),
                    _DataList(rows: [
                      ...amounts('مدفوعات مؤكدة', 'confirmed_payments_amount'),
                      ...amounts('مستحقات مفتوحة', 'open_receivables_amount'),
                      ...amounts('مستحقات متأخرة', 'overdue_receivables_amount'),
                      ...amounts('تحويلات معلقة للمعلنين', 'pending_payouts_amount'),
                    ]),
                  ],
                );
              },
            ),
          ],
        );
      },
    );
  }
}

class GeneralManagerTeamScreen extends ConsumerStatefulWidget {
  const GeneralManagerTeamScreen({super.key});

  @override
  ConsumerState<GeneralManagerTeamScreen> createState() =>
      _GeneralManagerTeamScreenState();
}

class _GeneralManagerTeamScreenState
    extends ConsumerState<GeneralManagerTeamScreen> {
  late Future<List<GeneralManagerTeamMember>> _future;

  @override
  void initState() {
    super.initState();
    _future = ref.read(generalManagerRepositoryProvider).team(); _future.ignore();
  }

  Future<void> _refresh() async {
    setState(() { _future = ref.read(generalManagerRepositoryProvider).team(); _future.ignore(); });
    try { await _future; } catch (_) { /* The view renders failure and retry. */ }
  }

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        appBar: AppBar(
          title: const Text('الموظفون والفرق'),
          actions: [
            IconButton(
                onPressed: _refresh,
                icon: const EbrokerIcon(Icons.refresh),
                tooltip: 'تحديث')
          ],
        ),
        body: FutureBuilder<List<GeneralManagerTeamMember>>(
          future: _future,
          builder: (context, snapshot) {
            if (snapshot.connectionState == ConnectionState.waiting) {
              return const _LoadingList(message: 'جاري تحميل حالة الفريق…');
            }
            if (snapshot.hasError) return _PageError(snapshot.error!, _refresh);
            final rows = snapshot.data ?? const <GeneralManagerTeamMember>[];
            if (rows.isEmpty) {
              return const Center(child: Text('لا يوجد موظفو دعم مسجلون.'));
            }
            final managers =
                rows.where((e) => e.isManager).toList(growable: false);
            final agents =
                rows.where((e) => !e.isManager).toList(growable: false);
            final open = rows.fold<int>(0, (sum, e) => sum + e.openTasks);
            final overdue = rows.fold<int>(0, (sum, e) => sum + e.overdueTasks);
            return RefreshIndicator(
              onRefresh: _refresh,
              child: ListView(
                padding: const EdgeInsets.fromLTRB(16, 12, 16, 32),
                children: [
                  _MetricGrid(items: [
                    _Metric('مديرو الدعم', managers.length,
                        Icons.supervisor_account_outlined),
                    _Metric('موظفو الدعم', agents.length,
                        Icons.support_agent_outlined),
                    _Metric(
                        'أعمال مفتوحة', open, Icons.pending_actions_outlined),
                    _Metric('متأخرة', overdue, Icons.timer_off_outlined),
                  ]),
                  const SizedBox(height: 22),
                  if (managers.isNotEmpty) ...[
                    const _SectionTitle('مديرو الدعم'),
                    const SizedBox(height: 8),
                    ...managers.map(_TeamMemberCard.new),
                    const SizedBox(height: 16),
                  ],
                  const _SectionTitle('موظفو الدعم'),
                  const SizedBox(height: 8),
                  ...agents.map(_TeamMemberCard.new),
                ],
              ),
            );
          },
        ),
      ),
    );
  }
}

class GeneralManagerPropertyDistributionScreen extends StatefulWidget {
  const GeneralManagerPropertyDistributionScreen({super.key, this.initialInsights});

  final GeneralManagerInsights? initialInsights;

  @override
  State<GeneralManagerPropertyDistributionScreen> createState() =>
      _GeneralManagerPropertyDistributionScreenState();
}

class _GeneralManagerPropertyDistributionScreenState
    extends State<GeneralManagerPropertyDistributionScreen> {
  static const _all = 0;
  static const _unknown = -1;
  int _selection = _all;

  @override
  Widget build(BuildContext context) => _ExecutiveDataPage(
    title: 'توزيع العقارات',
    marketOnly: true,
    initialInsights: widget.initialInsights,
    builder: (context, data, refresh) {
      final regions = data.marketList('by_governorate');
      final options = {
        _all: 'كل المحافظات',
        for (final region in regions)
          (region['id'] as num?)?.toInt() ?? _unknown: region['name'].toString(),
      };
      final value = options.containsKey(_selection) ? _selection : _all;
      final visible = regions.where((region) {
        final id = (region['id'] as num?)?.toInt() ?? _unknown;
        return value == _all || value == id;
      }).toList(growable: false);
      final count = visible.fold<int>(0, (sum, region) => sum + _asInt(region['total']));

      return ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.all(16),
        children: [
          DropdownButton<int>(
            isExpanded: true,
            value: value,
            onChanged: (next) => setState(() => _selection = next ?? _all),
            items: [
              for (final option in options.entries)
                DropdownMenuItem(
                  value: option.key,
                  child: Text(option.value, overflow: TextOverflow.ellipsis),
                ),
            ],
          ),
          ListTile(
            contentPadding: EdgeInsets.zero,
            title: const Text('إجمالي العقارات المنشورة'),
            trailing: Text('$count', style: Theme.of(context).textTheme.titleLarge),
          ),
          if (visible.isEmpty)
            const _EmptyPanel('لا توجد عقارات منشورة في النطاق المحدد.')
          else
            Card(
              child: SingleChildScrollView(
                scrollDirection: Axis.horizontal,
                child: DataTable(
                  headingRowHeight: 52,
                  dataRowMaxHeight: double.infinity,
                  columnSpacing: 16,
                  columns: const [
                    DataColumn(label: Text('المحافظة')),
                    DataColumn(label: Text('الإجمالي'), numeric: true),
                    DataColumn(label: Text('بيع'), numeric: true),
                    DataColumn(label: Text('إيجار'), numeric: true),
                  ],
                  rows: [
                    for (final region in visible)
                      DataRow(cells: [
                        DataCell(Text(region['name'].toString())),
                        for (final field in ['total', 'sale', 'rent'])
                          DataCell(Text('${_asInt(region[field])}')),
                      ]),
                  ],
                ),
              ),
            ),
        ],
      );
    },
  );
}

class _ExecutiveDataPage extends ConsumerStatefulWidget {
  const _ExecutiveDataPage({
    required this.title,
    required this.builder,
    this.onRefresh,
    this.marketOnly = false,
    this.initialInsights,
  });
  final String title;
  final VoidCallback? onRefresh;
  final bool marketOnly;
  final GeneralManagerInsights? initialInsights;
  final Widget Function(
      BuildContext, GeneralManagerInsights, Future<void> Function()) builder;

  @override
  ConsumerState<_ExecutiveDataPage> createState() => _ExecutiveDataPageState();
}

class _ExecutiveDataPageState extends ConsumerState<_ExecutiveDataPage> {
  late Future<GeneralManagerInsights> _future;

  @override
  void initState() {
    super.initState();
    _future = widget.initialInsights == null
        ? _request()
        : Future.value(widget.initialInsights!);
    _future.ignore();
    ref.listenManual(propertyDataRevisionProvider, (_, __) { if (mounted) _refresh(); });
  }

  Future<GeneralManagerInsights> _request() {
    final repository = ref.read(generalManagerRepositoryProvider);
    return widget.marketOnly ? repository.market() : repository.insights();
  }

  Future<void> _refresh() async {
    widget.onRefresh?.call();
    setState(() { _future = _request(); _future.ignore(); });
    try { await _future; } catch (_) { /* The view renders failure and retry. */ }
  }

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        appBar: AppBar(title: Text(widget.title), actions: [
          IconButton(
              tooltip: 'تحديث',
              onPressed: _refresh,
              icon: const EbrokerIcon(Icons.refresh))
        ]),
        body: FutureBuilder<GeneralManagerInsights>(
          future: _future,
          builder: (context, snapshot) {
            if (snapshot.connectionState == ConnectionState.waiting) {
              return const _LoadingList(message: 'جاري تجهيز لوحة المدير…');
            }
            if (snapshot.hasError) return _PageError(snapshot.error!, _refresh);
            return RefreshIndicator(
                onRefresh: _refresh,
                child: widget.builder(context, snapshot.data!, _refresh));
          },
        ),
      ),
    );
  }
}

class _LoadingList extends StatelessWidget {
  const _LoadingList({required this.message});
  final String message;
  @override
  Widget build(BuildContext context) => ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.all(24),
        children: [
          const SizedBox(height: 140),
          const Center(child: CircularProgressIndicator()),
          const SizedBox(height: 14),
          Center(child: Text(message))
        ],
      );
}

class _PageError extends StatelessWidget {
  const _PageError(this.error, this.retry);
  final Object error;
  final Future<void> Function() retry;
  @override
  Widget build(BuildContext context) => ListView(
        padding: const EdgeInsets.all(24),
        children: [
          const SizedBox(height: 100),
          const EbrokerIcon(Icons.cloud_off_outlined, size: 48),
          const SizedBox(height: 12),
          Text(friendlyApiError(error), textAlign: TextAlign.center),
          const SizedBox(height: 12),
          EbrokerFilledButton.icon(
              onPressed: retry,
              icon: const EbrokerIcon(Icons.refresh),
              label: const Text('إعادة المحاولة'))
        ],
      );
}

class _ExecutiveHero extends StatelessWidget {
  const _ExecutiveHero(
      {required this.healthy, required this.title, required this.subtitle});
  final bool healthy;
  final String title;
  final String subtitle;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Container(
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
          color: healthy ? scheme.primaryContainer : scheme.errorContainer,
          borderRadius: BorderRadius.circular(8)),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        EbrokerIcon(healthy ? Icons.check_circle_outline : Icons.warning_amber_rounded,
            size: 30),
        const SizedBox(width: 12),
        Expanded(
            child:
                Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(title,
              style: Theme.of(context)
                  .textTheme
                  .titleMedium
                  ?.copyWith(fontWeight: FontWeight.w600)),
          const SizedBox(height: 6),
          Text(subtitle),
        ])),
      ]),
    );
  }
}

class _SectionTitle extends StatelessWidget {
  const _SectionTitle(this.text, {this.actionLabel, this.onAction});
  final String text;
  final String? actionLabel;
  final VoidCallback? onAction;
  @override
  Widget build(BuildContext context) => Row(children: [
        Expanded(
            child: Text(text,
                style: Theme.of(context)
                    .textTheme
                    .titleLarge
                    ?.copyWith(fontWeight: FontWeight.w600))),
        if (actionLabel != null && onAction != null)
          TextButton(onPressed: onAction, child: Text(actionLabel!)),
      ]);
}

class _InfoPanel extends StatelessWidget {
  const _InfoPanel(
      {required this.icon, required this.title, required this.subtitle});
  final IconData icon;
  final String title;
  final String subtitle;
  @override
  Widget build(BuildContext context) => Card(
      child: Padding(
          padding: const EdgeInsets.all(16),
          child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
            EbrokerIcon(icon),
            const SizedBox(width: 12),
            Expanded(
                child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                  Text(title,
                      style: const TextStyle(fontWeight: FontWeight.w600)),
                  const SizedBox(height: 5),
                  Text(subtitle,
                      style: TextStyle(
                          color:
                              Theme.of(context).colorScheme.onSurfaceVariant))
                ])),
          ])));
}

class _Metric {
  const _Metric(this.label, this.value, this.icon, {this.onTap});
  final String label;
  final int value;
  final IconData icon;
  final VoidCallback? onTap;
}

class _MetricGrid extends StatelessWidget {
  const _MetricGrid({required this.items});
  final List<_Metric> items;
  @override
  Widget build(BuildContext context) =>
      LayoutBuilder(builder: (context, constraints) {
        final width = (constraints.maxWidth - 10) / 2;
        return Wrap(
            spacing: 10,
            runSpacing: 10,
            children: items
                .map((item) => SizedBox(
                      width: width,
                      child: Card(
                          child: InkWell(
                        borderRadius: BorderRadius.circular(8),
                        onTap: item.onTap,
                        child: Padding(
                            padding: const EdgeInsets.all(14),
                            child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  Row(children: [
                                    EbrokerIcon(item.icon),
                                    const Spacer(),
                                    if (item.onTap != null)
                                      const EbrokerIcon(Icons.chevron_left, size: 18)
                                  ]),
                                  const SizedBox(height: 10),
                                  Text('${item.value}',
                                      style: Theme.of(context)
                                          .textTheme
                                          .headlineSmall
                                          ?.copyWith(
                                              fontWeight: FontWeight.w600)),
                                  const SizedBox(height: 3),
                                  Text(item.label,
                                      style: const TextStyle(
                                          fontWeight: FontWeight.w700)),
                                ])),
                      )),
                    ))
                .toList(growable: false));
      });
}

class _AdminTile extends StatelessWidget {
  const _AdminTile(
      {required this.icon,
      required this.title,
      required this.subtitle,
      required this.onTap});
  final IconData icon;
  final String title;
  final String subtitle;
  final VoidCallback onTap;
  @override
  Widget build(BuildContext context) => Card(
      margin: const EdgeInsets.only(bottom: 8),
      child: ListTile(
          minVerticalPadding: 14,
          leading: EbrokerIcon(icon),
          title:
              Text(title, style: const TextStyle(fontWeight: FontWeight.w600)),
          subtitle: Padding(
              padding: const EdgeInsets.only(top: 4), child: Text(subtitle)),
          trailing: const EbrokerIcon(Icons.chevron_left),
          onTap: onTap));
}

class _TeamMemberCard extends StatelessWidget {
  const _TeamMemberCard(this.member);
  final GeneralManagerTeamMember member;
  @override
  Widget build(BuildContext context) => Card(
        margin: const EdgeInsets.only(bottom: 8),
        child: Padding(
            padding: const EdgeInsets.all(14),
            child:
                Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Row(children: [
                CircleAvatar(
                    child: EbrokerIcon(member.isManager
                        ? Icons.supervisor_account_outlined
                        : Icons.support_agent_outlined)),
                const SizedBox(width: 10),
                Expanded(
                    child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                      Text(member.name,
                          style: const TextStyle(
                              fontWeight: FontWeight.w600, fontSize: 16)),
                      Text(member.isManager ? 'مدير دعم' : 'موظف دعم')
                    ])),
                if (member.overdueTasks > 0)
                  Badge(label: Text('${member.overdueTasks} متأخرة'))
              ]),
              const SizedBox(height: 12),
              Wrap(spacing: 7, runSpacing: 7, children: [
                _MiniChip('مفتوحة', member.openTasks),
                _MiniChip('مغلقة', member.closedTasks),
                _MiniChip('عاجلة', member.urgentTasks),
                _MiniChip('محادثات الدعم', member.tickets),
                _MiniChip('تحقق', member.verifications),
                _MiniChip('إعلانات', member.listingReviews),
                _MiniChip('بلاغات', member.reports)
              ]),
              if (member.averageClaimMinutes != null) ...[
                const SizedBox(height: 8),
                Text('متوسط الاستلام: ${member.averageClaimMinutes} دقيقة',
                    style: Theme.of(context).textTheme.bodySmall)
              ],
            ])),
      );
}

class _DataRow {
  const _DataRow(this.label, this.value);
  final String label;
  final Object value;
}

class _DataList extends StatelessWidget {
  const _DataList({required this.rows});
  final List<_DataRow> rows;
  @override
  Widget build(BuildContext context) => Card(
          child: Column(
              children: List.generate(rows.length, (index) {
        final row = rows[index];
        return Column(children: [
          ListTile(
              title: Text(row.label),
              trailing: Text('${row.value}',
                  style: const TextStyle(
                      fontWeight: FontWeight.w600, fontSize: 17))),
          if (index != rows.length - 1) const Divider(height: 1)
        ]);
      })));
}

class _MiniChip extends StatelessWidget {
  const _MiniChip(this.label, this.value);
  final String label;
  final int value;
  @override
  Widget build(BuildContext context) =>
      Chip(visualDensity: VisualDensity.compact, label: Text('$label: $value'));
}

class _EmptyPanel extends StatelessWidget {
  const _EmptyPanel(this.text);
  final String text;
  @override
  Widget build(BuildContext context) => Card(
      child: Padding(padding: const EdgeInsets.all(16), child: Text(text)));
}

void _openTeam(BuildContext context) => Navigator.of(context).push(
    MaterialPageRoute<void>(builder: (_) => const GeneralManagerTeamScreen()));
void _openMarket(BuildContext context, GeneralManagerInsights data) =>
    Navigator.of(context).push(MaterialPageRoute<void>(
        builder: (_) => _ExecutiveDetailScreen(
                title: 'السوق العقاري داخل المنصة',
                icon: Icons.query_stats_outlined,
                rows: [
                  _DataRow(
                      'إجمالي العقارات', data.marketCount('properties_total')),
                  _DataRow('العقارات المنشورة',
                      data.marketCount('published_properties')),
                  _DataRow('للبيع', data.marketCount('published_sale')),
                  _DataRow('للإيجار', data.marketCount('published_rent')),
                  _DataRow('منشورة اليوم', data.marketCount('published_today'))
                ])));
void _openPeople(BuildContext context, GeneralManagerInsights data) =>
    Navigator.of(context).push(MaterialPageRoute<void>(
        builder: (_) => _ExecutiveDetailScreen(
                title: 'المستخدمون',
                icon: Icons.people_alt_outlined,
                rows: [
                  _DataRow(
                      'إجمالي المستخدمين', data.overviewCount('users_total')),
                  _DataRow('جدد اليوم', data.todayCount('new_users'))
                ])));
void _openProfessionals(BuildContext context, GeneralManagerInsights data) => context.push('/brokers');
void _openOperations(BuildContext context, GeneralManagerInsights data) =>
    Navigator.of(context).push(MaterialPageRoute<void>(
        builder: (_) => _ExecutiveDetailScreen(
                title: 'صحة التشغيل',
                icon: Icons.monitor_heart_outlined,
                rows: [
                  _DataRow('أعمال دعم مفتوحة',
                      data.overviewCount('open_support_tasks')),
                  _DataRow(
                      'متأخرة', data.overviewCount('overdue_support_tasks')),
                  _DataRow(
                      'مصعدة', data.overviewCount('escalated_support_tasks')),
                  _DataRow(
                      'بلاغات حرجة', data.overviewCount('critical_reports')),
                  _DataRow('إعلانات قيد المراجعة',
                      data.overviewCount('pending_listing_reviews')),
                  _DataRow('طلبات تحقق معلقة',
                      data.overviewCount('pending_verifications'))
                ])));
class _ExecutiveDetailScreen extends StatelessWidget {
  const _ExecutiveDetailScreen(
      {required this.title, required this.icon, required this.rows});
  final String title;
  final IconData icon;
  final List<_DataRow> rows;
  @override
  Widget build(BuildContext context) => Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
          appBar: AppBar(title: Text(title)),
          body: ListView(padding: const EdgeInsets.all(16), children: [
            _InfoPanel(
                icon: icon,
                title: title,
                subtitle:
                    'عرض إداري مختصر يساعد على اتخاذ القرار بدون الدخول في مهام التشغيل اليومية.'),
            const SizedBox(height: 12),
            _DataList(rows: rows)
          ])));
}

int _asInt(dynamic value) {
  if (value is num) return value.toInt();
  return int.tryParse(value?.toString() ?? '') ?? 0;
}

String _formatMoney(double value, String currency) =>
    '${formatMoneyAmount(value, englishDigits: true)} $currency';

String _propertyTypeLabel(String type) => switch (type) {
      'apartment' => 'شقة',
      'house' => 'منزل',
      'villa' => 'فيلا',
      'land' => 'أرض',
      'shop' => 'محل',
      'office' => 'مكتب',
      'building' => 'عمارة',
      'farm' => 'مزرعة',
      _ => type.isEmpty ? 'غير محدد' : type
    };
