import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/network/content_moderation_response.dart';
import 'package:real_estate_mobile/features/account/presentation/complete_profile_screen.dart';
import 'package:real_estate_mobile/features/developments/presentation/development_admin_screen.dart';
import 'support/content_moderation_fixtures.dart';
import 'support/owner_ux_fixtures.dart' show loadUxFixtures, closeUx;

const _message =
    'أُرسل النص للمراجعة. احتفظ بالمدخلات وأعد المحاولة بعد الموافقة.';
Future<void> _tap(WidgetTester tester, Finder finder) async {
  await tester.ensureVisible(finder);
  await tester.pumpAndSettle();
  await tester.tap(finder);
  await tester.pumpAndSettle();
}

class _ProfileAuth extends CmsAuth {
  _ProfileAuth(this.status) : super(cmsUser());
  final int status;
  final names = <String>[];
  @override
  Future<void> completeProfile(String name) async {
    names.add(name);
    final options = RequestOptions(path: '/auth/complete-profile');
    final response =
        Response(requestOptions: options, statusCode: status, data: {
      'code': status == 202
          ? 'content_moderation_review_required'
          : 'content_moderation_blocked',
      'message': _message,
      'errors': {
        'name': ['راجع الاسم العام.']
      }
    });
    throw status == 202
        ? ContentModerationReviewException(response)
        : DioException(
            requestOptions: options,
            response: response,
            type: DioExceptionType.badResponse);
  }
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUpAll(loadUxFixtures);
  test('void-typed legacy publish calls cannot swallow held 202 JSON',
      () async {
    final h = CmsHarness(
        reply: (_) => const CmsReply({
              'code': 'content_moderation_review_required',
              'message': _message,
              'moderation': {'event_id': 11}
            }, status: 202));
    h.dio.interceptors.add(ContentModerationInterceptor(onMasked: (_) {}));
    await expectLater(h.dio.post<void>('/synthetic/publish'),
        throwsA(isA<ContentModerationReviewException>()));
  });
  for (final status in [202, 422]) {
    testWidgets(
        'profile completion keeps public name after $status at Arabic large text',
        (tester) async {
      final auth = _ProfileAuth(status);
      final h = CmsHarness(auth: auth);
      await h.pump(tester, const CompleteProfileScreen(),
          scale: 2.4, size: const Size(320, 840));
      await tester.enterText(find.byType(TextField), 'أحمد محمد علي حسن');
      await _tap(tester, find.text('حفظ ومتابعة'));
      expect(tester.widget<TextField>(find.byType(TextField)).controller!.text,
          'أحمد محمد علي حسن');
      expect(find.text('تم إكمال الحساب بنجاح.'), findsNothing);
      expect(find.text(_message), findsOneWidget);
      expect(auth.names, ['أحمد محمد علي حسن']);
      expect(tester.takeException(), isNull);
      await closeUx(tester);
    });
  }
  for (final unit in [false, true]) {
    testWidgets(
        '${unit ? 'unit' : 'project'} keeps original fields and existing numeric defaults after 422 and retries explicitly',
        (tester) async {
      var writes = 0;
      final h = CmsHarness(
          auth: CmsAuth(cmsUser(
              moderate: false,
              manage: false,
              extraPermissions: ['developments.manage'])),
          reply: (r) {
            if (r.method == 'POST') {
              writes++;
              if (writes == 1) {
                return const CmsReply({
                  'code': 'content_moderation_blocked',
                  'message': 'راجع النص المحدد.',
                  'errors': {
                    'title': ['راجع النص المحدد.']
                  }
                }, status: 422);
              }
              return CmsReply({
                'data': {'id': 32, ...Map<String, dynamic>.from(r.data as Map)}
              });
            }
            if (r.path.endsWith('/developers')) {
              return const CmsReply({
                'data': [
                  {
                    'id': 21,
                    'name': 'مطور اصطناعي',
                    'slug': 'synthetic-developer',
                    'status': 'active'
                  }
                ]
              });
            }
            if (r.path.endsWith('/projects')) {
              return const CmsReply({
                'data': [
                  {
                    'id': 31,
                    'developer_id': 21,
                    'name': 'مشروع اصطناعي',
                    'slug': 'synthetic-project',
                    'status': 'draft',
                    'completion_status': 'planned'
                  }
                ]
              });
            }
            throw StateError('Unexpected synthetic path');
          });
      await h.pump(tester, const DevelopmentAdminScreen(),
          size: const Size(320, 840), scale: 2.4);
      await tester.pumpAndSettle();
      if (unit) {
        await _tap(tester, find.text('مشروع اصطناعي'));
        await _tap(tester, find.text('إضافة وحدة'));
      } else {
        await _tap(tester, find.text('إضافة'));
        await _tap(tester, find.text('إضافة مشروع'));
      }
      final values = unit
          ? {'code': 'A-101', 'title': 'وحدة اصطناعية', 'area_m2': '160.5'}
          : {'name': 'مشروع جديد', 'slug': 'synthetic-new-project'};
      for (final value in values.entries) {
        final field = find.byKey(ValueKey('development-field-${value.key}'));
        await tester.ensureVisible(field);
        await tester.enterText(field, value.value);
      }
      final submit = find.descendant(
          of: find.byType(AlertDialog),
          matching: find.text(unit ? 'إضافة' : 'حفظ'));
      await _tap(tester, submit);
      expect(find.byType(AlertDialog), findsOneWidget);
      expect(writes, 1);
      for (final value in values.entries) {
        expect(
            tester
                .widget<TextField>(
                    find.byKey(ValueKey('development-field-${value.key}')))
                .controller!
                .text,
            value.value);
      }
      final payload =
          h.adapter.requests.firstWhere((r) => r.method == 'POST').data as Map;
      if (unit) {
        expect(payload['area_m2'], 160.5);
        expect(payload['currency'], 'YER');
        expect(payload['unit_type'], 'apartment');
        expect(payload['status'], 'available');
        expect(payload.containsKey('price'), isFalse);
      } else {
        expect(payload['developer_id'], 21);
        expect(payload['completion_status'], 'planned');
        expect(payload.containsKey('price'), isFalse);
      }
      await _tap(tester, submit);
      expect(writes, 2);
      expect(find.byType(AlertDialog), findsNothing);
      expect(tester.takeException(), isNull);
      await closeUx(tester);
    });
  }
}
