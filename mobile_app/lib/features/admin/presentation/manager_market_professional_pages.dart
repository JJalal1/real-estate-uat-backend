part of 'manager_market_screen.dart';

const _accountTypes = <String?, String>{
  null: 'الكل',
  'broker': 'دلالون',
  'office': 'مكاتب',
};

final _ratings = <double?, String>{
  null: 'كل التقييمات',
  4: '٤ نجوم فأكثر',
  3: '٣ نجوم فأكثر',
};

const _verificationStates = <String?, String>{
  null: 'الكل',
  'pending': 'قيد المراجعة',
  'needs_more_info': 'بانتظار مستندات',
};

final _directory = StateNotifierProvider.autoDispose.family<
    PrivateCollectionController<BrokerProfile>,
    PrivateCollectionState<BrokerProfile>,
    (String, String?, String?, double?)>((ref, filters) {
  final repository = ref.watch(brokerRepositoryProvider);
  return accountCollection(
    ref,
    load: (page) async {
      final result = await repository.directory(
        page: page,
        regionOnly: true,
        search: filters.$1,
        governorate: filters.$2,
        accountType: filters.$3,
        minRating: filters.$4,
      );
      return PrivateCollectionPage(
        items: result.items,
        currentPage: result.page,
        lastPage: result.lastPage,
      );
    },
    idOf: (profile) => profile.id,
  );
});

final _verifications = StateNotifierProvider.autoDispose.family<
    PrivateCollectionController<_Verification>,
    PrivateCollectionState<_Verification>,
    (String, String?, int?)>((ref, filters) {
  final repository = ref.watch(generalManagerRepositoryProvider);
  return accountCollection(
    ref,
    load: (page) async {
      final result = await repository.professionalVerificationRecords(
        page,
        search: filters.$1,
        state: filters.$2,
        governorateId: filters.$3,
      );
      return PrivateCollectionPage.parse(
        result,
        requestedPage: page,
        parse: _Verification.fromJson,
      );
    },
    idOf: (record) => record.id,
  );
});

class _ManagerBrokerDirectoryScreen extends ConsumerStatefulWidget {
  const _ManagerBrokerDirectoryScreen();

  @override
  ConsumerState<_ManagerBrokerDirectoryScreen> createState() =>
      _ManagerBrokerDirectoryScreenState();
}

class _ManagerBrokerDirectoryScreenState
    extends ConsumerState<_ManagerBrokerDirectoryScreen> {
  String _query = '';
  String? _province;
  String? _type;
  double? _rating;

  @override
  Widget build(BuildContext context) {
    final provider = _directory((_query, _province, _type, _rating));
    final state = ref.watch(provider);
    final actions = ref.read(provider.notifier);
    return _MarketScaffold(
      title: 'دليل الدلالين والمكاتب',
      centerTitle: true,
      body: _MarketResults(
        state: state,
        actions: actions,
        emptyText: 'لا يوجد دلالون أو مكاتب تطابق البحث.',
        buildItem: _DirectoryCard.new,
        filters: [
          _MarketSearch(
            hint: 'ابحث باسم الدلال أو المكتب',
            onSearch: (text) => setState(() => _query = text),
          ),
          const SizedBox(height: 9),
          Row(children: [
            Expanded(
              child: GovernorateField<String>(
                value: _province,
                decoration: const InputDecoration(isDense: true),
                options: {
                  null: 'كل المحافظات',
                  for (final name in brokerGovernorates) name: name
                },
                onChanged: (value) => setState(() => _province = value),
              ),
            ),
            const SizedBox(width: 8),
            Expanded(
              child: _MarketFilter<double?>(
                label: _ratings[_rating]!,
                icon: Icons.star_border,
                selected: _rating,
                options: _ratings,
                onSelected: (value) => setState(() => _rating = value),
              ),
            ),
          ]),
          const SizedBox(height: 9),
          _MarketSegments(
            choices: _accountTypes,
            selected: _type,
            onSelected: (value) => setState(() => _type = value),
          ),
        ],
      ),
    );
  }
}

class _ManagerVerificationScreen extends ConsumerStatefulWidget {
  const _ManagerVerificationScreen({required this.governorateId});

  final int? governorateId;

  @override
  ConsumerState<_ManagerVerificationScreen> createState() =>
      _ManagerVerificationScreenState();
}

class _ManagerVerificationScreenState
    extends ConsumerState<_ManagerVerificationScreen> {
  String _query = '';
  String? _state;

  @override
  Widget build(BuildContext context) {
    final provider = _verifications((_query, _state, widget.governorateId));
    final state = ref.watch(provider);
    final actions = ref.read(provider.notifier);
    return _MarketScaffold(
      title: 'طلبات التوثيق المهني',
      centerTitle: true,
      body: _MarketResults(
        state: state,
        actions: actions,
        emptyText: 'لا توجد طلبات توثيق مهني تطابق البحث.',
        buildItem: _VerificationCard.new,
        filters: [
          _MarketSearch(
            hint: 'ابحث بالاسم أو رقم السجل',
            onSearch: (text) => setState(() => _query = text),
          ),
          const SizedBox(height: 10),
          _MarketSegments(
            choices: _verificationStates,
            selected: _state,
            onSelected: (value) => setState(() => _state = value),
          ),
        ],
      ),
    );
  }
}

class _MarketResults<T> extends StatelessWidget {
  const _MarketResults({
    required this.state,
    required this.actions,
    required this.filters,
    required this.emptyText,
    required this.buildItem,
  });

  final PrivateCollectionState<T> state;
  final PrivateCollectionController<T> actions;
  final List<Widget> filters;
  final String emptyText;
  final Widget Function(T) buildItem;

  @override
  Widget build(BuildContext context) => RefreshIndicator(
        onRefresh: actions.refresh,
        child: ListView(
          padding: const EdgeInsets.fromLTRB(13, 12, 13, 20),
          keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
          physics: const AlwaysScrollableScrollPhysics(),
          children: [
            ...filters,
            const SizedBox(height: 14),
            for (final item in state.items)
              Padding(
                padding: const EdgeInsets.only(bottom: 8),
                child: buildItem(item),
              ),
            if (state.loading || state.loadingMore) const AppLoadingState(),
            if (state.error case final error?)
              AppErrorState(
                  message: friendlyApiError(error), onRetry: actions.refresh),
            if (state.pageError case final error?)
              AppErrorState(
                  message: friendlyApiError(error), onRetry: actions.loadMore),
            if (!state.loading && state.error == null && state.items.isEmpty)
              Padding(
                padding:
                    const EdgeInsets.symmetric(vertical: 20, horizontal: 12),
                child: AppText(
                  emptyText,
                  textAlign: TextAlign.center,
                  style: const TextStyle(color: _muted),
                ),
              ),
            if (state.page?.hasMore == true &&
                !state.loading &&
                !state.loadingMore &&
                state.error == null &&
                state.pageError == null)
              TextButton(
                  onPressed: actions.loadMore, child: const AppText('عرض المزيد')),
          ],
        ),
      );
}

class _MarketSearch extends StatefulWidget {
  const _MarketSearch({required this.hint, required this.onSearch});

  final String hint;
  final ValueChanged<String> onSearch;

  @override
  State<_MarketSearch> createState() => _MarketSearchState();
}

class _MarketSearchState extends State<_MarketSearch> {
  final _controller = TextEditingController();
  Timer? _timer;
  String _lastQuery = '';

  void _submit(String text) {
    _timer?.cancel();
    final normalized = text.trim();
    if (normalized == _lastQuery) return;
    _lastQuery = normalized;
    widget.onSearch(normalized);
  }

  @override
  void dispose() {
    _timer?.cancel();
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => TextField(
        controller: _controller,
        style: const TextStyle(color: _navy),
        cursorColor: _teal,
        maxLength: 120,
        textInputAction: TextInputAction.search,
        onChanged: (text) {
          _timer?.cancel();
          _timer =
              Timer(const Duration(milliseconds: 300), () => _submit(text));
        },
        onSubmitted: _submit,
        decoration: (InputDecoration(
          hintText: widget.hint,
          hintStyle: const TextStyle(fontSize: 13, color: _muted),
          contentPadding:
              const EdgeInsets.symmetric(vertical: 10, horizontal: 12),
          prefixIcon: IconButton(
            tooltip: 'بحث',
            onPressed: () => _submit(_controller.text),
            icon: const Icon(Icons.search, color: _teal, size: 22),
          ),
          filled: true,
          fillColor: Colors.white,
          isDense: true,
          counterText: '',
          enabledBorder: OutlineInputBorder(
            borderRadius: BorderRadius.circular(11),
            borderSide: const BorderSide(color: _border),
          ),
          focusedBorder: OutlineInputBorder(
            borderRadius: BorderRadius.circular(11),
            borderSide: const BorderSide(color: _teal),
          ),
        )).localized(context),
      );
}

class _MarketSegments extends StatelessWidget {
  const _MarketSegments(
      {required this.choices,
      required this.selected,
      required this.onSelected});

  final Map<String?, String> choices;
  final String? selected;
  final ValueChanged<String?> onSelected;

  @override
  Widget build(BuildContext context) => _Panel(
        padding: const EdgeInsets.all(3),
        child: Row(children: [
          for (final choice in choices.entries)
            Expanded(
              child: Semantics(
                selected: choice.key == selected,
                child: Material(
                  color: choice.key == selected ? _mint : Colors.transparent,
                  borderRadius: BorderRadius.circular(8),
                  clipBehavior: Clip.antiAlias,
                  child: InkWell(
                    onTap: () => onSelected(choice.key),
                    child: Container(
                      alignment: Alignment.center,
                      constraints: const BoxConstraints(minHeight: 42),
                      padding: const EdgeInsets.symmetric(
                          horizontal: 2, vertical: 4),
                      child: AppText(
                        choice.value,
                        textAlign: TextAlign.center,
                        style: TextStyle(
                          color: _navy,
                          fontSize: 12,
                          fontWeight: choice.key == selected
                              ? FontWeight.w800
                              : FontWeight.w500,
                        ),
                      ),
                    ),
                  ),
                ),
              ),
            ),
        ]),
      );
}

class _DirectoryCard extends StatelessWidget {
  const _DirectoryCard(this.profile);

  final BrokerProfile profile;

  @override
  Widget build(BuildContext context) {
    final photo = profile.photoUrl;
    final rating =
        arabicDigits(profile.rating.toStringAsFixed(1)).replaceAll('.', '٫');
    final fallback = ColoredBox(
      color: _mint,
      child: Center(
          child: EbrokerImage('defaultProfileIcon', size: 34, color: _teal)),
    );
    final noteStyle = const TextStyle(color: _muted, fontSize: 12);
    return _Panel(
      padding: const EdgeInsets.fromLTRB(9, 9, 9, 2),
      child: Column(children: [
        Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          ClipRRect(
            borderRadius: BorderRadius.circular(8),
            child: SizedBox.square(
              dimension: 65,
              child: photo == null || photo.isEmpty
                  ? fallback
                  : ViewportMedia(
                      placeholder: fallback,
                      builder: (_) => acceptanceNetworkImage(
                        photo,
                        fit: BoxFit.cover,
                        cacheWidth: 180,
                        excludeFromSemantics: true,
                        errorBuilder: (_, __, ___) => fallback,
                      ),
                    ),
            ),
          ),
          const SizedBox(width: 10),
          Expanded(
            child:
                Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Row(children: [
                Flexible(
                    child: Text(profile.name,
                        style: const TextStyle(
                          color: _navy,
                          fontSize: 16,
                          fontWeight: FontWeight.w800,
                        ))),
                if (profile.marketplaceVerified) ...[
                  const SizedBox(width: 5),
                  const Icon(Icons.verified_rounded,
                      size: 16, color: _teal, semanticLabel: 'موثّق'),
                ],
              ]),
              Text(
                  [
                    profile.typeLabel,
                    if (profile.governorate case final governorate?)
                      governorate,
                  ].join(' · '),
                  style: noteStyle),
              const SizedBox(height: 3),
              if (profile.ratingCount > 0)
                Wrap(
                    spacing: 5,
                    crossAxisAlignment: WrapCrossAlignment.center,
                    children: [
                      const Icon(Icons.star_rounded,
                          size: 18, color: Color(0xFFD69813)),
                      Text(rating,
                          style: const TextStyle(
                              fontWeight: FontWeight.w800, color: _navy)),
                      const SizedBox(width: 3),
                      AppText('${_number(profile.ratingCount)} تقييم',
                          style: noteStyle),
                    ])
              else
                const AppText('بلا تقييمات',
                    style: TextStyle(color: _muted, fontSize: 12)),
            ]),
          ),
        ]),
        const SizedBox(height: 8),
        Row(children: [
          Expanded(
              child: Text(
            '${_number(profile.activeListings)} عقارات نشطة',
            textAlign: TextAlign.center,
            style: noteStyle,
          )),
          const _VerticalRule(height: 18),
          Expanded(
              child: Text(
            '${_number(profile.completedDeals)} صفقات مؤكدة',
            textAlign: TextAlign.center,
            style: noteStyle,
          )),
        ]),
        const Divider(color: _border, height: 12),
        TextButtonTheme(
          data: TextButtonThemeData(
              style: TextButton.styleFrom(
            foregroundColor: _teal,
            textStyle:
                const TextStyle(fontSize: 12, fontWeight: FontWeight.w600),
            padding: const EdgeInsets.symmetric(horizontal: 3, vertical: 5),
            minimumSize: const Size(0, 42),
          )),
          child: Row(children: [
            Expanded(
              child: TextButton.icon(
                onPressed: () => context.push('/advertisers/${profile.id}'),
                icon: const Icon(Icons.article_outlined, size: 18),
                label: const AppText('الملف العام'),
              ),
            ),
            const _VerticalRule(height: 18),
            Expanded(
                child:
                    BrokerContactButton(brokerId: profile.id, label: 'محادثة')),
          ]),
        ),
      ]),
    );
  }
}

class _Verification {
  const _Verification({
    required this.id,
    required this.name,
    required this.type,
    required this.state,
    required this.updatedAt,
  });

  factory _Verification.fromJson(Map<String, dynamic> json) => _Verification(
        id: json['id'] as int,
        name: json['title'] as String? ?? 'طلب توثيق مهني',
        type: json['type'] as String?,
        state: json['state'] as String?,
        updatedAt: DateTime.tryParse(json['day_in_yemen']?.toString() ?? ''),
      );

  final int id;
  final String name;
  final String? type;
  final String? state;
  final DateTime? updatedAt;
}

class _VerificationCard extends StatelessWidget {
  const _VerificationCard(this.record);

  final _Verification record;

  @override
  Widget build(BuildContext context) {
    final awaitingDocuments = record.state == 'needs_more_info';
    final stateLabel = _verificationStates[record.state];
    final updatedAt = record.updatedAt;
    final type = switch (record.type) {
      'broker' => 'دلال',
      'office' => 'مكتب عقاري',
      _ => null,
    };
    const details = TextStyle(color: _muted, fontSize: 12);
    const value =
        TextStyle(color: _navy, fontSize: 12, fontWeight: FontWeight.w800);
    return _Panel(
      padding: const EdgeInsets.symmetric(horizontal: 11, vertical: 9),
      child: Column(children: [
        Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Expanded(
            flex: 3,
            child:
                Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(record.name,
                  style: const TextStyle(
                    color: _navy,
                    fontSize: 16,
                    fontWeight: FontWeight.w800,
                  )),
              if (type != null) Text(type, style: details),
            ]),
          ),
          if (stateLabel != null && record.state != null) ...[
            const SizedBox(width: 6),
            Flexible(
              flex: 2,
              child: DecoratedBox(
                decoration: BoxDecoration(
                  color: awaitingDocuments ? _amber : _mint,
                  borderRadius: BorderRadius.circular(20),
                ),
                child: Padding(
                  padding:
                      const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
                  child: Text(
                    stateLabel,
                    textAlign: TextAlign.center,
                    style: TextStyle(
                      color: awaitingDocuments
                          ? const Color(0xFF864702)
                          : const Color(0xFF066A5D),
                      fontSize: 11,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                ),
              ),
            ),
          ],
        ]),
        const Divider(height: 15, color: _border),
        Row(children: [
          Expanded(
            child: Wrap(spacing: 5, children: [
              const AppText('رقم السجل', style: details),
              Text(arabicDigits(record.id.toString()), style: value),
            ]),
          ),
          if (updatedAt != null) ...[
            const _VerticalRule(height: 17),
            const SizedBox(width: 7),
            Expanded(
              flex: 2,
              child:
                  Wrap(alignment: WrapAlignment.center, spacing: 5, children: [
                const AppText('آخر تحديث', style: details),
                Text(
                    MaterialLocalizations.of(context)
                        .formatShortMonthDay(updatedAt),
                    style: value),
              ]),
            ),
          ],
        ]),
      ]),
    );
  }
}
