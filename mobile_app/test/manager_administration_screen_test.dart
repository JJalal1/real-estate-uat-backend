import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/network/api_client.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/admin/presentation/general_manager_accounts_screen.dart';
import 'package:real_estate_mobile/features/admin/presentation/manager_administration_screen.dart';
import 'package:real_estate_mobile/features/admin/presentation/manager_restrictions_screen.dart';

import 'support/owner_ux_fixtures.dart' show UxAuth, closeUx, pumpUx;

const _workspace = '/admin/workspace/general-manager';

class _Credentials extends Fake implements AuthRepository {
  @override
  Future<Options> requiredAuthOptions() async =>
      Options(headers: {'Authorization': 'Bearer manager-test'});
}

class _AdminApi {
  _AdminApi() {
    final dio = Dio(BaseOptions(baseUrl: 'https://synthetic.invalid/api'));
    dio.interceptors.add(InterceptorsWrapper(onRequest: (options, handler) {
      requests.add(options);
      handler.resolve(Response<dynamic>(
        requestOptions: options,
        statusCode: 200,
        data: _response(options),
      ));
    }));
    final owner = AuthUser.fromJson({
      'id': 1,
      'name': 'مدير المنصة',
      'is_platform_owner': true,
      'account_status': 'active',
      'phone_verified_at': '2026-11-30T00:00:00Z',
      'roles': ['super_admin'],
    });
    container = ProviderContainer(overrides: [
      authControllerProvider.overrideWith(() => UxAuth(owner)),
      authRepositoryProvider.overrideWithValue(_Credentials()),
      dioProvider.overrideWithValue(dio),
    ]);
    addTearDown(container.dispose);
    addTearDown(() => dio.close(force: true));
  }

  final List<RequestOptions> requests = [];
  late final ProviderContainer container;
  var _temporary = false;
  var _financial = false;

  List<RequestOptions> reads(String path) => requests
      .where((request) => request.method == 'GET' && request.path == path)
      .toList();

  Map<String, Object?> _response(RequestOptions request) {
    if (request.path == '$_workspace/operations') {
      return {
        'data': {
          'totals': {},
          'journey': {},
          'decisions': 0,
          'unread_messages': 0,
          'governorates': [
            {'id': 8, 'name': 'عدن'},
          ],
          'market_report': {
            'conversations':
                request.queryParameters['governorate_id'] == 8 ? 4 : 12,
            'sale': 5,
            'rent': 7,
          },
        },
      };
    }
    if (request.path == '$_workspace/activity') {
      return _page([
        {
          'id': 20,
          'action': 'access.roles_changed',
          'actor': 'مدير المنصة',
          'target_name': 'سالم علي',
          'day_in_yemen': '2026-11-30 08:20',
          'created_at': '2026-11-30T05:20:00Z',
          'before': ['registered_user'],
          'after': ['registered_user', 'support_agent'],
        },
      ]);
    }
    if (request.path == '/admin/access/users') {
      return _page([
        {
          'id': 12,
          'name': 'سالم علي',
          'email': 'private@example.invalid',
          'phone': '771234567',
          'roles': ['registered_user', 'support_agent'],
          'permissions': <String>[],
          'permission_overrides': <Object>[],
          'account_category': 'staff',
          'account_status': 'active',
          'effective_account_status': _temporary ? 'suspended' : 'active',
        },
      ]);
    }
    if (request.path == '/admin/access/catalog') {
      return {
        'data': {
          'roles': [
            {'key': 'registered_user', 'name_ar': 'مستخدم'},
            {'key': 'support_agent', 'name_ar': 'موظف دعم'},
          ],
          'permissions': [
            {'key': 'users.view', 'name_ar': 'عرض الحسابات'},
          ],
        },
      };
    }
    if (request.path == '$_workspace/accounts/12/restriction-receivables') {
      return _page([
        {
          'id': 72,
          'reference': 'A-72',
          'remaining_amount': 1400,
          'currency': 'YER'
        },
      ]);
    }
    if (request.path == '$_workspace/accounts/12/restrictions') {
      _temporary = true;
      _financial = (request.data as Map)['receivable_id'] != null;
      return const {'data': {}};
    }
    if (request.path == '$_workspace/restrictions') {
      final userId = request.queryParameters['user_id'];
      return _page([
        if (_temporary)
          {
            'id': 49,
            'user_id': 12,
            'user_name': 'سالم علي',
            'scope': 'account',
            'kind': _financial ? 'debt_payment_only' : 'account_temporary',
            if (_financial) ...{
              'receivable_id': 72,
              'receivable_reference': 'A-72',
              'receivable_remaining_amount': 1400,
              'receivable_awaiting_review': true,
              'receivable_currency': 'YER',
            },
            'active': true,
            'reason': 'سبب قيد تجريبي',
            'created_at': '2026-11-30T09:00:00Z',
            'expires_at': '2026-12-05T09:00:00Z',
          },
        if (userId == null && request.queryParameters['active'] == null)
          {
            'id': 48,
            'user_id': 23,
            'user_name': 'إبراهيم ناصر',
            'scope': 'account',
            'kind': 'debt_payment_only',
            'active': false,
            'reason': 'تأخر السداد',
            'created_at': '2026-11-30T09:00:00Z',
            'lifted_at': '2026-11-30T10:00:00Z',
            'automatically_lifted': true,
            'receivable_id': 72,
            'receivable_reference': 'A-72',
            'receivable_remaining_amount': 0,
            'receivable_currency': 'YER',
          },
      ]);
    }
    throw StateError('Unexpected test route ${request.path}');
  }

  Map<String, Object> _page(List<Map<String, Object?>> items) => {
        'data': items,
        'meta': {'current_page': 1, 'last_page': 1, 'total': items.length},
      };
}

void main() {
  testWidgets(
      'administration requests the scoped preview and filtered conversations',
      (tester) async {
    final api = _AdminApi();
    await pumpUx(tester, api.container, const ManagerAdministrationScreen());

    expect(find.text('الحسابات والأدوار'), findsOneWidget);
    expect(find.text('الحسابات المقيّدة'), findsOneWidget);
    expect(find.text('محادثات الدلالين'), findsOneWidget);
    expect(find.text('١٢'), findsOneWidget);
    expect(find.textContaining('صفقات'), findsNothing);
    expect(find.text('طرق الدفع'), findsNothing);
    expect(api.reads('$_workspace/activity').single.queryParameters['per_page'],
        3);

    await tester.tap(find.text('كل المحافظات'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('عدن').last);
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('governorate-apply')));
    await tester.pumpAndSettle();
    expect(find.text('٤'), findsOneWidget);
    expect(api.reads('$_workspace/operations').last.queryParameters,
        containsPair('governorate_id', 8));

    await tester.tap(find.text('عرض السجل'));
    await tester.pumpAndSettle();
    expect(find.text('سجل النشاط الإداري'), findsOneWidget);
    expect(api.reads('$_workspace/activity').last.queryParameters,
        containsPair('period', '7d'));
    expect(find.text('قبل'), findsNothing);
    await tester.tap(find.text('تعديل دور حساب'));
    await tester.pumpAndSettle();
    expect(find.text('قبل'), findsOneWidget);
    expect(find.text('بعد'), findsOneWidget);
    expect(find.text('بدون دور إداري'), findsOneWidget);
    expect(find.text('موظف دعم'), findsOneWidget);
    expect(tester.takeException(), isNull);
    await closeUx(tester);
  });

  testWidgets(
      'account filters, private contact and dated restrictions are separate',
      (tester) async {
    final api = _AdminApi();
    await pumpUx(tester, api.container, const GeneralManagerAccountsScreen());

    await tester.tap(find.text('نوع الحساب'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('الإداريون وموظفو الدعم').last);
    await tester.pumpAndSettle();
    expect(api.reads('/admin/access/users').last.queryParameters,
        containsPair('type', 'staff'));
    expect(find.text('private@example.invalid'), findsNothing);

    await tester.tap(find.text('سالم علي'));
    await tester.pumpAndSettle();
    expect(api.reads('/admin/access/users').last.queryParameters,
        containsPair('user_id', 12));
    expect(find.text('إدارة الحساب'), findsOneWidget);
    expect(find.text('الصلاحيات المباشرة'), findsOneWidget);
    await tester.tap(find.text('بيانات التواصل'));
    await tester.pumpAndSettle();
    expect(find.text('private@example.invalid'), findsOneWidget);
    await tester.tap(find.text('إغلاق'));
    await tester.pumpAndSettle();

    await tester.tap(find.text('حالة الحساب والقيود'));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('إيقاف مؤقت'));
    await tester.tap(find.text('إيقاف مؤقت'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('ربط بمستحق (اختياري)'));
    await tester.pumpAndSettle();
    await tester.tap(find.textContaining('A-72').last);
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextFormField).at(0), '٥');
    await tester.enterText(find.byType(TextFormField).at(1), 'سبب قيد تجريبي');
    await tester.tap(find.text('تطبيق القيد'));
    await tester.pumpAndSettle();

    final apply =
        api.requests.singleWhere((request) => request.method == 'POST');
    expect(apply.path, '$_workspace/accounts/12/restrictions');
    expect(apply.data, {
      'kind': 'debt_payment_only',
      'reason': 'سبب قيد تجريبي',
      'duration_days': 5,
      'receivable_id': 72,
    });
    expect(find.textContaining('ينتهي في'), findsOneWidget);
    expect(find.text('موقوف'), findsOneWidget);
    expect(find.text('إيصال قيد المراجعة'), findsOneWidget);
    expect(tester.takeException(), isNull);
    await closeUx(tester);
  });

  testWidgets(
      'restriction category queries the server and shows recorded payment lift',
      (tester) async {
    final api = _AdminApi();
    await pumpUx(tester, api.container, const ManagerRestrictionsScreen(),
        size: const Size(360, 740), scale: 2.4, dark: true);

    expect(api.reads('$_workspace/restrictions').last.queryParameters,
        containsPair('active', 1));
    await tester.tap(find.byTooltip('سجل القيود'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('إيقاف الحساب').first);
    await tester.pumpAndSettle();
    expect(api.reads('$_workspace/restrictions').last.queryParameters,
        containsPair('kind', 'account_suspension'));
    expect(find.textContaining('رُفع تلقائيًا بعد السداد'), findsOneWidget);
    expect(tester.takeException(), isNull);
    await closeUx(tester);
  });
}
