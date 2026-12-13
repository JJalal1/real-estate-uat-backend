import 'dart:async';
import 'dart:convert';
import 'dart:typed_data';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/network/api_client.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'owner_ux_fixtures.dart' show pumpUx;

// Entirely synthetic DTOs: no live credentials, cloud database, or private text.
const cmsSurfaceLabels = {
  'listing': 'الإعلانات العقارية',
  'comment': 'التعليقات',
  'rating': 'التقييمات',
  'public_name': 'الأسماء العامة',
  'public_text': 'النصوص العامة',
  'private_message': 'الرسائل الخاصة',
};
const cmsCategoryLabels = {
  'insults': 'الشتائم',
  'sexual': 'محتوى جنسي',
  'harassment': 'التحرش',
  'threats': 'التهديد',
  'hate': 'الكراهية',
  'spam': 'الرسائل المزعجة',
  'personal_data': 'البيانات الشخصية',
};
Map<String, dynamic> cmsWorkspace(
        {int revision = 4,
        bool manage = true,
        bool review = true,
        bool simulatePenalties = false,
        bool read = true}) =>
    {
      'revision': revision,
      'hard_enabled': false,
      'category_catalog_editable': false,
      'capabilities': {
        'can_read': read,
        'can_manage': manage,
        'can_review': review,
        'can_simulate_penalties': simulatePenalties,
      },
      'surfaces': [
        for (final e in cmsSurfaceLabels.entries)
          {
            'key': e.key,
            'label': e.value,
            'enabled': false,
            'public': e.key != 'private_message'
          }
      ],
      'categories': [
        for (final e in cmsCategoryLabels.entries)
          {'key': e.key, 'label': e.value}
      ],
      'languages': ['ar', 'ar-YE', 'en'],
      'policies': [
        for (final s in cmsSurfaceLabels.keys)
          for (final c in cmsCategoryLabels.keys)
            {'category': c, 'surface': s, 'action': 'review'}
      ],
      'counts': {'rules': 1, 'exceptions': 1, 'pending_review': 1},
    };
Map<String, dynamic> cmsRule(
        {int id = 7,
        String pattern = 'عبارة تجريبية',
        String kind = 'literal',
        String language = 'ar',
        List<String> surfaces = const ['listing'],
        bool evasion = false,
        String? archivedAt}) =>
    {
      'id': id,
      'key': 'synthetic_$id',
      'kind': kind,
      'category': 'insults',
      'pattern': pattern,
      'language': language,
      'surfaces': surfaces,
      'enabled': true,
      'evasion': evasion,
      'archived_at': archivedAt,
    };
Map<String, dynamic> cmsEvent(
        {int id = 11,
        String surface = 'listing',
        String status = 'pending',
        int revision = 1,
        List<String> categories = const ['insults']}) =>
    {
      'id': id,
      'revision': revision,
      'surface': surface,
      'action': 'review',
      'status': status,
      'categories': categories,
      'fields': surface == 'listing' ? ['title'] : ['body'],
      'created_at': '2026-12-10T08:00:00Z',
      'can_review': status == 'pending',
    };
Map<String, dynamic> cmsEventDetail(
        {String surface = 'listing',
        String status = 'pending',
        bool personal = false}) =>
    {
      ...cmsEvent(
          surface: surface,
          status: status,
          categories: [personal ? 'personal_data' : 'insults']),
      'pending_fields':
          personal ? <String, String>{} : {'title': 'نص عام اصطناعي للمراجعة'},
      'preview_redacted': personal,
      'decisions': status == 'approved'
          ? [
              {
                'id': 21,
                'decision': 'approve',
                'reason': 'context_allowed',
                'reviewer_id': 80,
                'created_at': '2026-12-10T09:00:00Z'
              }
            ]
          : [],
    };
Map<String, dynamic> cmsPage(List<Object?> rows,
        {int page = 1, int last = 1, int? total}) =>
    {
      'data': rows,
      'meta': {
        'current_page': page,
        'last_page': last,
        'total': total ?? rows.length,
        'revision': 4
      }
    };
Map<String, dynamic> cmsStatistics() => {
      'period': {'since': '2026-11-11', 'until': '2026-12-10'},
      'total': 7,
      'by_action': [
        {'action': 'hide', 'count': 2},
        {'action': 'review', 'count': 5}
      ],
      'by_surface': [
        {'surface': 'listing', 'count': 5},
        {'surface': 'private_message', 'count': 2}
      ],
      'by_category': [
        {'category': 'insults', 'count': 7}
      ],
      'review': {'pending': 1, 'approved': 2, 'rejected': 2},
      'private': {
        'total': 2,
        'by_action': [
          {'action': 'hide', 'count': 2}
        ]
      },
    };

class CmsReply {
  const CmsReply(this.data, {this.status = 200});
  final Object? data;
  final int status;
}

class CmsAdapter implements HttpClientAdapter {
  CmsAdapter(this.reply);
  FutureOr<CmsReply> Function(RequestOptions) reply;
  final requests = <RequestOptions>[];
  @override
  Future<ResponseBody> fetch(RequestOptions options,
      Stream<Uint8List>? requestStream, Future<void>? cancelFuture) async {
    requests.add(options);
    final result = await reply(options);
    return ResponseBody.fromString(jsonEncode(result.data), result.status,
        headers: {
          Headers.contentTypeHeader: ['application/json']
        });
  }

  @override
  void close({bool force = false}) {}
}

class CmsCredentials implements AuthRepository {
  CmsCredentials({this.delay});
  final Future<Options>? delay;
  @override
  Future<Options> requiredAuthOptions() async => delay == null
      ? Options(headers: {'Authorization': 'Bearer synthetic-cms-only'})
      : await delay!;
  @override
  dynamic noSuchMethod(Invocation invocation) =>
      throw UnimplementedError('$invocation');
}

AuthUser cmsUser(
        {int id = 80,
        bool moderate = true,
        bool manage = true,
        List<String> extraPermissions = const []}) =>
    AuthUser.fromJson({
      'id': id,
      'name': 'موظف اختبار اصطناعي',
      'account_status': 'active',
      'phone_verified_at': '2026-10-27T00:00:00Z',
      'profile_completed_at': '2026-10-27T00:00:00Z',
      'roles': ['support'],
      'permissions': [
        if (moderate) 'content.moderate',
        if (manage) 'settings.manage',
        ...extraPermissions
      ],
    });

class CmsAuth extends AuthController {
  CmsAuth(this.user);
  AuthUser? user;
  @override
  Future<AuthUser?> build() async => user;
  void change(AuthUser? value) {
    user = value;
    state = AsyncData(value);
  }
}

CmsReply cmsDefaultReply(RequestOptions request) {
  if (request.path.endsWith('/workspace')) {
    return CmsReply({'data': cmsWorkspace()});
  }
  if (request.path.endsWith('/statistics')) {
    return CmsReply({'data': cmsStatistics()});
  }
  if (request.path.endsWith('/rules')) {
    return CmsReply(cmsPage([
      cmsRule(kind: request.queryParameters['kind'] as String? ?? 'literal')
    ]));
  }
  if (request.path.endsWith('/rules/7')) {
    return CmsReply({
      'data': {'rule': cmsRule(), 'revision': 4}
    });
  }
  if (request.path.endsWith('/events')) return CmsReply(cmsPage([cmsEvent()]));
  if (request.path.endsWith('/events/11')) {
    return CmsReply({'data': cmsEventDetail()});
  }
  throw StateError(
      'Unexpected synthetic endpoint ${request.method} ${request.path}');
}

class CmsHarness {
  CmsHarness(
      {FutureOr<CmsReply> Function(RequestOptions)? reply,
      CmsAuth? auth,
      List<Override> extra = const []}) {
    this.auth = auth ?? CmsAuth(cmsUser());
    adapter = CmsAdapter(reply ?? cmsDefaultReply);
    dio = Dio(BaseOptions(baseUrl: 'https://synthetic.example/api'))
      ..httpClientAdapter = adapter;
    container = ProviderContainer(overrides: [
      authControllerProvider.overrideWith(() => this.auth),
      authRepositoryProvider.overrideWithValue(CmsCredentials()),
      dioProvider.overrideWithValue(dio),
      ...extra,
    ]);
    addTearDown(container.dispose);
    addTearDown(() => dio.close(force: true));
  }
  late final CmsAuth auth;
  late final CmsAdapter adapter;
  late final Dio dio;
  late final ProviderContainer container;
  Future<void> pump(WidgetTester tester, Widget child,
          {double scale = 1,
          Size size = const Size(390, 840),
          GlobalKey? boundary}) =>
      pumpUx(tester, container, child,
          scale: scale, size: size, boundary: boundary);
}
