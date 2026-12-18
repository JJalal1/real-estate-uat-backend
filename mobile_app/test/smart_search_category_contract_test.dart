import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/theme/app_theme.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/features/discovery/data/smart_search_session.dart';
import 'package:real_estate_mobile/features/discovery/domain/smart_search_filters.dart';
import 'package:real_estate_mobile/features/discovery/presentation/smart_search_filter_editor.dart';
import 'package:real_estate_mobile/features/discovery/presentation/smart_search_query_summary.dart';
import 'package:real_estate_mobile/features/properties/data/property_repository.dart';

import 'support/wave3_fakes.dart';

class _PublicSearchAuth implements AuthRepository {
  @override
  dynamic noSuchMethod(Invocation invocation) =>
      throw StateError('Public category search requested credentials');
}

Future<void> _editor(
  WidgetTester tester, {
  required SmartSearchFilters initial,
  required String focus,
  required ValueChanged<SmartSearchFilters?> result,
}) async {
  await tester.pumpWidget(MaterialApp(
    theme: AppTheme.light,
    home: Scaffold(
      body: Builder(builder: (context) {
        return TextButton(
          onPressed: () async {
            result(await Navigator.of(context).push<SmartSearchFilters>(
              MaterialPageRoute(builder: (_) => Scaffold(
                body: SmartSearchFilterEditor(initial: initial, focus: focus),
              )),
            ));
          },
          child: const Text('افتح الشرط'),
        );
      }),
    ),
  ));
  await tester.tap(find.text('افتح الشرط'));
  await tester.pumpAndSettle();
}

Future<void> _apply(WidgetTester tester) async {
  final button = find.byKey(const ValueKey('filter-apply'));
  await tester.ensureVisible(button);
  await tester.tap(button);
  await tester.pumpAndSettle();
}

void main() {
  test('current elevator false round-trips without reviving the retired field', () {
    final filters = SmartSearchFilters.fromMap({
      'type': 'apartment', 'purpose': 'rent', 'has_section_elevator': false,
      'has_elevator': true, 'max_price': 100000,
      'south': 15, 'west': 44, 'north': 16, 'east': 45,
    });
    expect(filters.values['has_section_elevator'], isFalse);
    expect(filters.values, isNot(contains('has_elevator')));
    expect(filters.apiFilters['has_section_elevator'], 0);
    expect(filters.apiFilters['max_monthly_rent'], 100000);
    expect(filters.chips, contains(('has_section_elevator', 'بدون مصعد')));
    expect(SmartSearchFilters.fromApiFilters(filters.apiFilters)
        .values['has_section_elevator'], isFalse);

    final removed = filters.without('has_section_elevator');
    expect(removed.values, isNot(contains('has_section_elevator')));
    expect(removed.values['max_price'], 100000);
    expect(removed.hasMapArea, isTrue);
    expect(removed.suggestions, contains('has_section_elevator'));
    expect(removed.suggestions, isNot(contains('has_elevator')));
    final legacy = SmartSearchFilters.fromMap({'type': 'office', 'has_elevator': true});
    expect(legacy.values, isNot(contains('has_elevator')));
    expect(legacy.values, isNot(contains('has_section_elevator')));
  });

  test('all current category criteria keep typed values and Arabic chips', () {
    const cases = <Map<String, dynamic>>[
      {'type': 'house', 'min_parking_spaces': 2, 'has_separate_majlis': true,
        'has_majlis_bathroom': false, 'min_floors': 2, 'min_total_units': 3},
      {'type': 'land', 'land_use': 'residential', 'min_street_width': 12.5},
      {'type': 'villa', 'has_yard': false},
      {'type': 'office', 'min_office_rooms': 3, 'has_section_elevator': false},
      {'type': 'farm', 'farm_water_source': 'well', 'farm_crop_type': 'fruit'},
      {'type': 'shop', 'min_shop_openings': 2, 'min_street_width': 8.5},
    ];
    for (final source in cases) {
      final filters = SmartSearchFilters.fromMap(source);
      expect(filters.values, source);
      expect(SmartSearchFilters.fromApiFilters(filters.apiFilters).values, source);
      expect(filters.chips.map((chip) => chip.$1), containsAll(source.keys));
      for (final key in source.keys.where((key) => key != 'type')) {
        expect(SmartSearchFilters.labels[key], isNotEmpty);
        expect(filters.chips.singleWhere((chip) => chip.$1 == key).$2, isNot(key));
      }
    }
    expect(SmartSearchFilters.fromMap({'type': 'land', 'land_use': 'residential'})
        .chips, contains(('land_use', 'أرض سكنية')));
  });

  test('multi-type changes discard only incompatible current criteria', () {
    final initial = SmartSearchFilters.fromMap({
      'types': ['office', 'apartment'], 'has_section_elevator': true, 'max_price': 40000000,
    });
    expect(initial.values['has_section_elevator'], isTrue);
    final one = initial.without('type:apartment');
    expect(one.values['type'], 'office');
    expect(one.values['has_section_elevator'], isTrue);
    final mixed = one.toggleType('land');
    expect(mixed.values, isNot(contains('has_section_elevator')));
    expect(mixed.values['max_price'], 40000000);
  });

  test('accepted AI category result reaches the existing search session and query', () async {
    final ai = Wave3AiFake(), properties = Wave3PropertiesFake();
    ai.onRefine = (_, __, revision) async => {
      'revision': revision,
      'filters': {'type': 'office', 'has_section_elevator': false, 'min_office_rooms': 3},
    };
    final session = SmartSearchSession(ai, properties);
    addTearDown(session.dispose);
    await session.interpret('مكتب ثلاث غرف بدون مصعد');
    expect(session.snapshot.filters.values['has_section_elevator'], isFalse);
    expect(session.snapshot.filters.values['min_office_rooms'], 3);
    expect(properties.queries.single.filters['has_section_elevator'], 0);
    expect(properties.queries.single.filters['min_office_rooms'], 3);
  });

  test('HTTP category criteria preserve false and PHP multi-type arrays', () async {
    final dio = Dio(BaseOptions(baseUrl: 'https://fixture.example/api'));
    addTearDown(dio.close);
    Uri? uri;
    dio.interceptors.add(InterceptorsWrapper(onRequest: (request, handler) {
      uri = request.uri;
      handler.resolve(Response(requestOptions: request, statusCode: 200,
        headers: Headers.fromMap({'x-aqer-filter-contract': ['2'], 'x-aqer-category-filters': ['1']}),
        data: {'data': <Object>[]},
      ));
    }));
    final filters = SmartSearchFilters.fromMap({
      'types': ['apartment', 'office'], 'has_section_elevator': false,
      'purpose': 'rent', 'max_price': 100000,
    });
    await PropertyRepository(dio, _PublicSearchAuth()).searchListings(filters.apiFilters);
    expect(uri!.queryParametersAll['types[]'], ['apartment', 'office']);
    expect(uri!.queryParameters['has_section_elevator'], '0');
    expect(uri!.queryParameters['max_monthly_rent'], '100000');
    expect(uri!.queryParameters, isNot(contains('has_elevator')));
  });

  testWidgets('current category chips stay visible and editable in large RTL text', (tester) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(320, 640);
    addTearDown(tester.view.resetDevicePixelRatio);
    addTearDown(tester.view.resetPhysicalSize);
    String? edited, removed;
    final filters = SmartSearchFilters.fromMap({
      'type': 'office', 'has_section_elevator': false, 'min_office_rooms': 3,
    });
    await tester.pumpWidget(MaterialApp(
      theme: AppTheme.light,
      home: MediaQuery(data: const MediaQueryData(textScaler: TextScaler.linear(2.4)),
        child: Directionality(textDirection: TextDirection.rtl, child: Scaffold(
          body: SingleChildScrollView(child: SmartSearchQuerySummary(
            filters: filters, onEdit: (key) => edited = key, onRemove: (key) => removed = key,
          )),
        )),
      ),
    ));
    final elevator = find.byKey(const ValueKey('smart-chip-has_section_elevator'));
    expect(elevator, findsOneWidget);
    expect(find.text('بدون مصعد'), findsOneWidget);
    expect(find.byKey(const ValueKey('smart-chip-min_office_rooms')), findsOneWidget);
    await tester.ensureVisible(elevator);
    await tester.tap(find.byKey(const ValueKey('smart-chip-edit-has_section_elevator')));
    expect(edited, 'has_section_elevator');
    await tester.tap(find.byKey(const ValueKey('smart-chip-remove-has_section_elevator')));
    expect(removed, 'has_section_elevator');
    expect(tester.takeException(), isNull);
  });

  testWidgets('the existing editor changes the current elevator and retains other criteria', (tester) async {
    SmartSearchFilters? result;
    await _editor(tester, initial: SmartSearchFilters.fromMap({
      'type': 'office', 'has_section_elevator': false, 'min_office_rooms': 3, 'max_price': 40000000,
    }), focus: 'has_section_elevator', result: (value) => result = value);
    final field = find.byKey(const ValueKey('filter-has_section_elevator'));
    expect(tester.widget<DropdownButtonFormField<bool>>(field).initialValue, isFalse);
    expect(find.byKey(const ValueKey('filter-has_elevator')), findsNothing);
    await tester.tap(field);
    await tester.pumpAndSettle();
    await tester.tap(find.text('نعم').last);
    await tester.pumpAndSettle();
    await _apply(tester);
    expect(result!.values['has_section_elevator'], isTrue);
    expect(result!.values['min_office_rooms'], 3);
    expect(result!.values['max_price'], 40000000);
    expect(tester.takeException(), isNull);
  });

  testWidgets('category enum editing keeps unmentioned numeric criteria', (tester) async {
    SmartSearchFilters? result;
    await _editor(tester, initial: SmartSearchFilters.fromMap({
      'type': 'land', 'land_use': 'residential', 'min_street_width': 12.5, 'max_price': 10000000,
    }), focus: 'land_use', result: (value) => result = value);
    await tester.tap(find.byKey(const ValueKey('filter-land_use-commercial')));
    await _apply(tester);
    expect(result!.values['land_use'], 'commercial');
    expect(result!.values['min_street_width'], 12.5);
    expect(result!.values['max_price'], 10000000);
  });

  testWidgets('category integer validation retains the draft and accepts Arabic digits', (tester) async {
    SmartSearchFilters? result;
    await _editor(tester, initial: SmartSearchFilters.fromMap({
      'type': 'office', 'min_office_rooms': 2, 'has_section_elevator': false,
    }), focus: 'min_office_rooms', result: (value) => result = value);
    final field = find.byKey(const ValueKey('filter-min_office_rooms'));
    await tester.enterText(field, '١٠١');
    await _apply(tester);
    expect(result, isNull);
    expect(find.byKey(const ValueKey('filter-validation-error')), findsOneWidget);
    expect(tester.widget<TextField>(field).controller!.text, '١٠١');
    await tester.enterText(field, '٣');
    await _apply(tester);
    expect(result!.values['min_office_rooms'], 3);
    expect(result!.values['min_office_rooms'], isA<int>());
    expect(result!.values['has_section_elevator'], isFalse);
  });
}
