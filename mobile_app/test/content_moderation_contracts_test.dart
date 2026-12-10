import 'dart:async';
import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/local/stage6_secure_session_store.dart';
import 'package:real_estate_mobile/features/account/data/account_request_scope.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/community/data/community_repository.dart';
import 'package:real_estate_mobile/features/developments/data/development_repository.dart';
import 'package:real_estate_mobile/features/moderation/data/content_moderation_repository.dart';
import 'package:real_estate_mobile/features/moderation/data/content_moderation_submission_repository.dart';
import 'package:real_estate_mobile/features/moderation/domain/content_moderation_models.dart';
import 'support/content_moderation_fixtures.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  Future<ContentModerationRepository> repository(CmsHarness h) async {
    await h.container.read(authControllerProvider.future);
    return h.container.read(contentModerationRepositoryProvider);
  }

  test(
      'fresh same-ID session gets fresh community, development and owner-status repositories',
      () async {
    final h = CmsHarness(reply: (r) {
      if (r.path.startsWith('/content-moderation/submissions')) {
        return const CmsReply({
          'data': {
            'id': 11,
            'surface': 'comment',
            'status': 'pending',
            'can_retry': false,
            'message': 'قيد المراجعة.'
          }
        });
      }
      return CmsReply({
        'data': {
          'id': 21,
          'body': 'نص جديد',
          'name': 'اسم جديد',
          'slug': 'synthetic',
          'status': 'active'
        }
      });
    });
    await h.container.read(authControllerProvider.future);
    final oldCommunity = h.container.read(communityRepositoryProvider);
    final oldDevelopment = h.container.read(developmentRepositoryProvider);
    final oldStatus =
        h.container.read(contentModerationSubmissionRepositoryProvider);
    Stage6SecureSessionStore.instance.beginSessionChange();
    h.auth.change(cmsUser());
    await expectLater(oldCommunity.addComment(1, 'قديم'), throwsStateError);
    await expectLater(
        oldDevelopment.createDeveloper({'name': 'قديم'}), throwsStateError);
    await expectLater(oldStatus.read(11), throwsStateError);
    expect(h.adapter.requests, isEmpty);
    expect(
        (await h.container
                .read(communityRepositoryProvider)
                .addComment(1, 'نص جديد'))
            .body,
        'نص جديد');
    expect(
        (await h.container
                .read(developmentRepositoryProvider)
                .createDeveloper({'name': 'اسم جديد'}))
            .name,
        'اسم جديد');
    expect(
        (await h.container
                .read(contentModerationSubmissionRepositoryProvider)
                .read(11))
            .status,
        'pending');
    expect(h.adapter.requests, hasLength(3));
  });

  test(
      'workspace reads authoritative capabilities, fixed categories and disabled runtime',
      () async {
    final h = CmsHarness(
        reply: (_) => CmsReply({'data': cmsWorkspace(manage: false)}));
    final result = await (await repository(h)).workspace();
    expect(result.hardEnabled, isFalse);
    expect(result.canManage, isFalse);
    expect(result.canReview, isTrue);
    expect(result.categories.map((e) => e.key), cmsCategoryLabels.keys);
    expect(result.surfaces.map((e) => e.key), cmsSurfaceLabels.keys);
    expect(h.adapter.requests.single.headers['Authorization'],
        'Bearer synthetic-cms-only');
  });
  test('rules request filters, paging and conditional mutation are exact',
      () async {
    final h = CmsHarness(
        reply: (r) => r.method == 'GET'
            ? CmsReply(cmsPage([cmsRule(kind: 'exception')],
                page: 2, last: 3, total: 65))
            : const CmsReply({
                'data': {'revision': 5}
              }));
    final r = await repository(h);
    final page = await r.rules(
        kind: 'exception',
        page: 2,
        query: ' اسم المنطقة ',
        category: 'insults',
        language: 'ar-YE');
    expect(page.hasMore, isTrue);
    expect(page.total, 65);
    expect(h.adapter.requests.single.queryParameters, {
      'kind': 'exception',
      'page': 2,
      'per_page': 30,
      'q': 'اسم المنطقة',
      'category': 'insults',
      'language': 'ar-YE'
    });
    await r.saveRule(
        expectedRevision: 4,
        kind: 'literal',
        category: 'insults',
        pattern: 'نص اصطناعي',
        language: 'ar-YE',
        surfaces: ['listing'],
        enabled: false,
        evasion: true);
    expect(h.adapter.requests.last.method, 'POST');
    expect(h.adapter.requests.last.data, {
      'expected_revision': 4,
      'kind': 'literal',
      'category': 'insults',
      'pattern': 'نص اصطناعي',
      'language': 'ar-YE',
      'surfaces': ['listing'],
      'enabled': false,
      'evasion': true
    });
    await r.saveRule(
        id: 7,
        expectedRevision: 5,
        kind: 'exception',
        category: 'insults',
        pattern: 'اسم منطقة اصطناعية',
        language: 'ar',
        surfaces: ['listing'],
        enabled: true,
        evasion: false);
    expect(h.adapter.requests.last.path, '/admin/content-moderation/rules/7');
    expect(h.adapter.requests.last.method, 'PATCH');
    expect(
        (h.adapter.requests.last.data as Map).containsKey('action'), isFalse);
    await r.deleteRule(7, 6);
    expect(h.adapter.requests.last.method, 'DELETE');
    expect(h.adapter.requests.last.data, {'expected_revision': 6});
  });
  test('409 is returned without adopting another revision or retrying',
      () async {
    final h = CmsHarness(
        reply: (_) => const CmsReply({
              'code': 'moderation_revision_conflict',
              'message': 'تغيرت البيانات.',
              'meta': {'current_revision': 50}
            }, status: 409));
    final r = await repository(h);
    await expectLater(
        r.setSurface('listing', true, 4),
        throwsA(isA<DioException>()
            .having((e) => e.response?.statusCode, 'status', 409)));
    expect(h.adapter.requests, hasLength(1));
    expect(h.adapter.requests.single.data,
        {'expected_revision': 4, 'enabled': true});
  });
  test('latest rule GET includes actual revision and full rule fields',
      () async {
    final h = CmsHarness(
        reply: (_) => CmsReply({
              'data': {
                'revision': 9,
                'rule': cmsRule(
                    pattern: 'قيمة أخرى',
                    language: 'en',
                    surfaces: ['comment', 'rating'],
                    evasion: true)
              }
            }));
    final snapshot = await (await repository(h)).rule(7);
    expect(snapshot.revision, 9);
    expect(snapshot.rule.pattern, 'قيمة أخرى');
    expect(snapshot.rule.language, 'en');
    expect(snapshot.rule.surfaces, ['comment', 'rating']);
    expect(snapshot.rule.evasion, isTrue);
  });
  test(
      'policies mutate only supplied category and surface at expected revision',
      () async {
    final h = CmsHarness(
        reply: (_) => const CmsReply({
              'data': {'revision': 6}
            }));
    await (await repository(h)).setPolicies([
      const ModerationPolicy(
          category: 'spam', surface: 'comment', action: 'hide')
    ], 5);
    expect(
        h.adapter.requests.single.path, '/admin/content-moderation/policies');
    expect(h.adapter.requests.single.data, {
      'expected_revision': 5,
      'policies': [
        {'category': 'spam', 'surface': 'comment', 'action': 'hide'}
      ]
    });
  });
  test('decisions send metadata only and never domain publish payloads',
      () async {
    final h = CmsHarness(
        reply: (_) => const CmsReply({
              'data': {'revision': 2}
            }));
    final r = await repository(h);
    await r.decide(11,
        revision: 1, decision: 'approve', reason: 'context_allowed');
    expect(h.adapter.requests.single.path,
        '/admin/content-moderation/events/11/decision');
    expect(h.adapter.requests.single.data, {
      'expected_revision': 1,
      'decision': 'approve',
      'reason': 'context_allowed'
    });
    await expectLater(
        r.decide(11,
            revision: 1, decision: 'publish', reason: 'context_allowed'),
        throwsArgumentError);
    expect(h.adapter.requests, hasLength(1));
  });
  test('statistics keep aggregate private counts without exposing extra fields',
      () async {
    final h = CmsHarness(
        reply: (_) => CmsReply({
              'data': {
                ...cmsStatistics(),
                'private': {
                  'total': 2,
                  'by_action': [
                    {'action': 'hide', 'count': 2}
                  ],
                  'body': 'MUST_NOT_APPEAR',
                  'thread_id': 999
                }
              }
            }));
    final stats = await (await repository(h))
        .statistics(since: '2026-12-01', until: '2026-12-10');
    expect(stats.privateTotal, 2);
    expect(stats.privateByAction, {'hide': 2});
    expect(h.adapter.requests.single.queryParameters,
        {'since': '2026-12-01', 'until': '2026-12-10'});
  });
  for (final surface in ['private_message', 'unknown']) {
    test('automatic $surface cannot be parsed as public event list or detail',
        () {
      expect(() => ModerationEvent.fromJson(cmsEvent(surface: surface)),
          throwsFormatException);
      expect(
          () =>
              ModerationEventDetail.fromJson(cmsEventDetail(surface: surface)),
          throwsFormatException);
    });
  }
  test(
      'public review only decodes explicit human fields and dotted rental text',
      () {
    final dto = ModerationEventDetail.fromJson({
      ...cmsEventDetail(),
      'pending_fields': {
        'title': 'عنوان عام',
        'password': 'MUST_NOT_APPEAR',
        'thread_id': '999',
        'rental_conditions.0.text': 'نص شرط مسموح',
        'rental_conditions.7.text': 'نص آخر',
        'rental_conditions.8.text': 'OUT_OF_SCHEMA',
        'rental_conditions.0.months': '99',
        'rental_conditions.0.amount': '99999',
        'description': {'raw': 'NESTED'},
      }
    });
    expect(dto.pendingFields, {
      'title': 'عنوان عام',
      'rental_conditions.0.text': 'نص شرط مسموح',
      'rental_conditions.7.text': 'نص آخر'
    });
    expect(
        moderationFieldLabel('rental_conditions.0.text'), 'نص شرط الإيجار 1');
  });
  test(
      'personal-data review preview redacts even if an unexpected field was returned',
      () {
    for (final explicitFlag in [true, false]) {
      final dto = ModerationEventDetail.fromJson({
        ...cmsEventDetail(personal: true),
        'preview_redacted': explicitFlag,
        'pending_fields': {'title': 'MUST_NOT_APPEAR'}
      });
      expect(dto.previewRedacted, isTrue);
      expect(dto.pendingFields, isEmpty);
    }
  });
  test(
      'malformed or mismatched paging is rejected rather than showing invented empty success',
      () {
    expect(
        () => ModerationPage.fromJson(
            cmsPage([], page: 2), 1, ModerationRule.fromJson),
        throwsFormatException);
    expect(
        () =>
            ModerationWorkspace.fromJson({...cmsWorkspace(), 'categories': []}),
        throwsFormatException);
  });
  test('credentials crossing an account change cannot issue a request',
      () async {
    final credential = Completer<Options>();
    var current = true;
    final h = CmsHarness();
    final r = ContentModerationRepository(
        h.dio,
        AccountRequestScope(CmsCredentials(delay: credential.future),
            isCurrent: () => current));
    final load = r.workspace();
    final assertion = expectLater(load, throwsStateError);
    current = false;
    credential.complete(
        Options(headers: {'Authorization': 'Bearer next-synthetic-account'}));
    await assertion;
    expect(h.adapter.requests, isEmpty);
  });
  for (final change in ['actor', 'epoch', 'permission']) {
    test('late request from changed $change is withdrawn', () async {
      final response = Completer<CmsReply>();
      final started = Completer<void>();
      final h = CmsHarness(reply: (_) {
        started.complete();
        return response.future;
      });
      final r = await repository(h);
      final load = r.workspace();
      final assertion = expectLater(load, throwsStateError);
      await started.future;
      if (change == 'epoch') {
        Stage6SecureSessionStore.instance.beginSessionChange();
        h.auth.change(cmsUser());
      }
      if (change == 'actor') h.auth.change(cmsUser(id: 81));
      if (change == 'permission') {
        h.auth.change(cmsUser(moderate: false, manage: false));
      }
      response.complete(CmsReply({'data': cmsWorkspace()}));
      await assertion;
      await expectLater(r.workspace(), throwsStateError);
      expect(h.adapter.requests, hasLength(1));
    });
  }
  test('owner submission endpoint has no admin permission or content payload',
      () async {
    final h = CmsHarness(
        auth: CmsAuth(cmsUser(moderate: false, manage: false)),
        reply: (_) => const CmsReply({
              'data': {
                'id': 11,
                'surface': 'listing',
                'status': 'approved',
                'can_retry': true,
                'message': 'يمكنك إعادة إرسال النص نفسه.',
                'pending_fields': {'title': 'MUST_NOT_APPEAR'}
              }
            }));
    await h.container.read(authControllerProvider.future);
    final status = await h.container
        .read(contentModerationSubmissionRepositoryProvider)
        .read(11);
    expect(status.canRetry, isTrue);
    expect(status.status, 'approved');
    expect(
        h.adapter.requests.single.path, '/content-moderation/submissions/11');
    expect(h.adapter.requests.single.method, 'GET');
  });
  test('owner status refuses another receipt id and private event', () async {
    final h = CmsHarness(
        reply: (_) => const CmsReply({
              'data': {
                'id': 12,
                'surface': 'private_message',
                'status': 'pending',
                'can_retry': true
              }
            }));
    await h.container.read(authControllerProvider.future);
    await expectLater(
        h.container
            .read(contentModerationSubmissionRepositoryProvider)
            .read(11),
        throwsFormatException);
  });
}
