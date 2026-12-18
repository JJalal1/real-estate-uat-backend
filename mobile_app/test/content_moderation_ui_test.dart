import 'dart:async';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/local/stage6_secure_session_store.dart';
import 'package:real_estate_mobile/core/widgets/app_components.dart';
import 'package:real_estate_mobile/features/moderation/domain/content_moderation_models.dart';
import 'package:real_estate_mobile/features/moderation/presentation/content_moderation_forms.dart';
import 'package:real_estate_mobile/features/moderation/presentation/content_moderation_screen.dart';
import 'support/content_moderation_fixtures.dart';
import 'support/owner_ux_fixtures.dart' show loadUxFixtures, closeUx, uxPreview;

Future<void> _tap(WidgetTester tester, Finder finder) async {
  await tester.ensureVisible(finder);
  await tester.pumpAndSettle();
  await tester.tap(finder);
  await tester.pumpAndSettle();
}

Future<void> _tab(WidgetTester tester, String name) =>
    _tap(tester, find.byKey(ValueKey('moderation-tab-$name')));
Finder get _pattern => find.byKey(const ValueKey('moderation-rule-pattern'));
Finder get _saveRule => find.byKey(const ValueKey('moderation-rule-save'));
List<RequestOptions> _writes(CmsHarness h) =>
    h.adapter.requests.where((r) => r.method != 'GET').toList();

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUpAll(loadUxFixtures);
  testWidgets(
    'direct route denies unprivileged account without contacting admin API',
    (tester) async {
      final h = CmsHarness(auth: CmsAuth(cmsUser(moderate: false)));
      await h.pump(tester, const ContentModerationScreen());
      expect(find.text('غير متاح لهذا الحساب'), findsOneWidget);
      expect(h.adapter.requests, isEmpty);
      await closeUx(tester);
    },
  );
  testWidgets(
    'penalty simulation requires server capability and uses synthetic cases',
    (tester) async {
      final h = CmsHarness(
        reply: (request) {
          if (request.path.endsWith('/workspace')) {
            return CmsReply({'data': cmsWorkspace(simulatePenalties: true)});
          }
          if (request.path.endsWith('/penalty-simulation')) {
            return request.method == 'GET'
                ? const CmsReply({
                    'data': {
                      'proposal': {
                        'minor': {'points': 1, 'valid_days': 30},
                        'moderate': {'points': 3, 'valid_days': 60},
                        'serious': {'points': 5, 'valid_days': 90},
                      },
                    },
                  })
                : const CmsReply({
                    'data': {
                      'mode': 'simulation',
                      'enforcement_enabled': false,
                      'total_points': 8,
                      'result': 'capability_review',
                      'duration_days': 1,
                    },
                  });
          }
          return cmsDefaultReply(request);
        },
      );
      await h.pump(tester, const ContentModerationScreen());
      await tester.pumpAndSettle();
      await _tab(tester, 'penalties');
      await tester.enterText(find.byType(TextFormField).first, '١');
      await _tap(tester, find.text('احسب السيناريو'));
      expect(
        _writes(h).single.path,
        '/admin/content-moderation/penalty-simulation',
      );
      expect((_writes(h).single.data as Map)['cases'], [
        {
          'reference': 1,
          'severity': 'minor',
          'state': 'unproven',
          'age_days': 1,
        },
        {
          'reference': 2,
          'severity': 'moderate',
          'state': 'confirmed',
          'age_days': 0,
        },
        {
          'reference': 3,
          'severity': 'serious',
          'state': 'confirmed',
          'age_days': 0,
        },
      ]);
      await tester.ensureVisible(find.textContaining('٨ نقطة'));
      expect(find.textContaining('٨ نقطة'), findsOneWidget);
      await closeUx(tester);
    },
  );
  testWidgets(
    'server read-only capability hides writes despite local management permission',
    (tester) async {
      final h = CmsHarness(
        reply: (r) => r.path.endsWith('/workspace')
            ? CmsReply({'data': cmsWorkspace(manage: false, review: false)})
            : cmsDefaultReply(r),
      );
      await h.pump(tester, const ContentModerationScreen());
      await tester.pumpAndSettle();
      expect(
        find.byKey(const ValueKey('moderation-tab-penalties')),
        findsNothing,
      );
      expect(
        find.byKey(const ValueKey('moderation-tab-enforcement')),
        findsNothing,
      );
      expect(
        tester
            .widget<SwitchListTile>(
              find.byKey(const ValueKey('moderation-surface-listing')),
            )
            .onChanged,
        isNull,
      );
      await _tab(tester, 'rules');
      expect(find.byKey(const ValueKey('moderation-add-rule')), findsNothing);
      expect(find.text('تعديل'), findsNothing);
      expect(find.text('حذف'), findsNothing);
      await _tab(tester, 'review');
      await _tap(tester, find.byKey(const ValueKey('moderation-event-11')));
      expect(find.byKey(const ValueKey('moderation-approve')), findsNothing);
      expect(find.byKey(const ValueKey('moderation-reject')), findsNothing);
      expect(_writes(h), isEmpty);
      await closeUx(tester);
    },
  );

  testWidgets(
    'managers can stop enforcement with a reason and inspect sanctions',
    (tester) async {
      var stopped = false;
      final h = CmsHarness(
        reply: (request) {
          final path = request.path;
          if (path.endsWith('/workspace')) {
            final workspace = cmsWorkspace();
            return CmsReply({
              'data': {
                ...workspace,
                'capabilities': {
                  ...moderationMap(workspace['capabilities']),
                  'can_manage_enforcement': true,
                },
              },
            });
          }
          if (path.endsWith('/enforcement/emergency')) {
            stopped = true;
            return const CmsReply({
              'data': {
                'policy': {'revision': 2},
              },
            });
          }
          if (path.endsWith('/enforcement/sanctions')) {
            return const CmsReply({
              'data': {
                'items': [
                  {
                    'id': 10,
                    'user_id': 4,
                    'action': 'restrict_messages',
                    'state': 'active',
                    'violation_id': 8,
                  },
                ],
              },
            });
          }
          if (path.endsWith('/enforcement')) {
            return CmsReply({
              'data': {
                'policy': {
                  'revision': stopped ? 2 : 1,
                  'enabled': false,
                  'emergency_stopped': stopped,
                },
                'reference_rules': {},
                'armed': false,
                'mode': 'isolated',
                'history': {'items': []},
              },
            });
          }
          return cmsDefaultReply(request);
        },
      );
      await h.pump(tester, const ContentModerationScreen());
      await tester.pumpAndSettle();
      await _tab(tester, 'enforcement');
      expect(find.text('الإنفاذ غير نشط.'), findsOneWidget);
      await _tap(
        tester,
        find.byKey(const ValueKey('moderation-enforcement-emergency')),
      );
      final dialog = find.byType(AlertDialog);
      await _tap(
        tester,
        find.descendant(of: dialog, matching: find.text('تأكيد')),
      );
      expect(_writes(h), isEmpty);
      await tester.enterText(
        find.descendant(of: dialog, matching: find.byType(TextFormField)),
        'إيقاف اختباري',
      );
      await _tap(
        tester,
        find.descendant(of: dialog, matching: find.text('تأكيد')),
      );
      expect(
        _writes(h).single.path,
        '/admin/content-moderation/enforcement/emergency',
      );
      expect(_writes(h).single.data, {
        'expected_revision': 1,
        'stopped': true,
        'reason': 'إيقاف اختباري',
      });
      expect(find.text('الإيقاف الطارئ مفعّل.'), findsOneWidget);
      await _tap(
        tester,
        find.byKey(const ValueKey('moderation-enforcement-panel')),
      );
      await _tap(tester, find.text('العقوبات').last);
      expect(find.text('تقييد المراسلة'), findsOneWidget);
      expect(find.textContaining('المخالفة 8'), findsOneWidget);
      await closeUx(tester);
    },
  );
  testWidgets(
    'create rule preserves 422 input and only dismisses on acknowledged save',
    (tester) async {
      var writes = 0;
      final h = CmsHarness(
        reply: (r) {
          if (r.method == 'POST') {
            writes++;
            return writes == 1
                ? const CmsReply({
                    'message': 'راجع القاعدة.',
                    'errors': {
                      'pattern': ['النمط غير صالح.'],
                    },
                  }, status: 422)
                : const CmsReply({
                    'data': {'revision': 5},
                  });
          }
          return r.path.endsWith('/workspace')
              ? CmsReply({'data': cmsWorkspace(revision: writes > 1 ? 5 : 4)})
              : cmsDefaultReply(r);
        },
      );
      await h.pump(tester, const ContentModerationScreen());
      await tester.pumpAndSettle();
      await _tab(tester, 'rules');
      await _tap(tester, find.byKey(const ValueKey('moderation-add-rule')));
      await tester.enterText(_pattern, 'عبارة اختبار محفوظة');
      await _tap(tester, _saveRule);
      expect(find.byType(AlertDialog), findsOneWidget);
      expect(
        tester.widget<TextField>(_pattern).controller!.text,
        'عبارة اختبار محفوظة',
      );
      expect(
        tester.widget<TextField>(_pattern).decoration!.errorText,
        'النمط غير صالح.',
      );
      await tester.enterText(_pattern, 'عبارة مصححة');
      await _tap(tester, _saveRule);
      expect(find.byType(AlertDialog), findsNothing);
      expect(writes, 2);
      expect((_writes(h).last.data as Map)['pattern'], 'عبارة مصححة');
      await closeUx(tester);
    },
  );
  testWidgets(
    '409 displays all latest fields and requires explicit rebase before retry',
    (tester) async {
      var writes = 0;
      final h = CmsHarness(
        reply: (r) {
          if (r.method == 'PATCH') {
            writes++;
            return writes == 1
                ? const CmsReply({
                    'code': 'moderation_revision_conflict',
                    'message': 'تغيرت البيانات.',
                    'meta': {'current_revision': 5},
                  }, status: 409)
                : const CmsReply({
                    'data': {'revision': 6},
                  });
          }
          if (r.path.endsWith('/rules/7')) {
            return CmsReply({
              'data': {
                'revision': 5,
                'rule': cmsRule(
                  pattern: 'نص الزميل',
                  language: 'en',
                  surfaces: ['comment'],
                  evasion: true,
                ),
              },
            });
          }
          return cmsDefaultReply(r);
        },
      );
      await h.pump(tester, const ContentModerationScreen());
      await tester.pumpAndSettle();
      await _tab(tester, 'rules');
      await _tap(tester, find.text('تعديل'));
      await tester.enterText(_pattern, 'تعديلي محفوظ');
      await _tap(tester, _saveRule);
      expect(tester.widget<FilledButton>(_saveRule).onPressed, isNull);
      await _tap(tester, find.text('قراءة آخر نسخة'));
      expect(find.text('الكلمة أو النمط الحالي: نص الزميل'), findsOneWidget);
      expect(find.text('اللغة الحالية: الإنجليزية'), findsOneWidget);
      expect(find.text('أنواع المحتوى الحالية: التعليقات'), findsOneWidget);
      expect(find.text('اكتشاف التحايل مفعّل'), findsOneWidget);
      expect(writes, 1);
      expect(
        tester.widget<TextField>(_pattern).controller!.text,
        'تعديلي محفوظ',
      );
      await _tap(tester, find.text('اعتماد النسخة الأحدث لهذا التعديل'));
      expect(writes, 1);
      await _tap(tester, _saveRule);
      expect(writes, 2);
      expect((_writes(h).last.data as Map)['expected_revision'], 5);
      expect((_writes(h).last.data as Map)['pattern'], 'تعديلي محفوظ');
      await closeUx(tester);
    },
  );
  testWidgets('archived latest rule cannot be overwritten during rebase', (
    tester,
  ) async {
    final h = CmsHarness(
      reply: (r) {
        if (r.method == 'PATCH') {
          return const CmsReply({'message': 'تغيرت البيانات.'}, status: 409);
        }
        if (r.path.endsWith('/rules/7')) {
          return CmsReply({
            'data': {
              'revision': 6,
              'rule': cmsRule(archivedAt: '2026-12-10T09:00:00Z'),
            },
          });
        }
        return cmsDefaultReply(r);
      },
    );
    await h.pump(tester, const ContentModerationScreen());
    await tester.pumpAndSettle();
    await _tab(tester, 'rules');
    await _tap(tester, find.text('تعديل'));
    await _tap(tester, _saveRule);
    await _tap(tester, find.text('قراءة آخر نسخة'));
    expect(find.text('القاعدة مؤرشفة'), findsOneWidget);
    final adopt = find.widgetWithText(
      TextButton,
      'اعتماد النسخة الأحدث لهذا التعديل',
    );
    expect(tester.widget<TextButton>(adopt).onPressed, isNull);
    expect(_writes(h), hasLength(1));
    await closeUx(tester);
  });
  testWidgets(
    'policy 409 keeps chosen action while showing latest policy before explicit rebase',
    (tester) async {
      var writes = 0;
      final h = CmsHarness(
        reply: (r) {
          if (r.method == 'PATCH') {
            writes++;
            return writes == 1
                ? const CmsReply({'message': 'تغيرت البيانات.'}, status: 409)
                : const CmsReply({
                    'data': {'revision': 6},
                  });
          }
          final row = cmsWorkspace(revision: 5);
          row['policies'] = [
            {'category': 'insults', 'surface': 'listing', 'action': 'block'},
          ];
          return CmsReply({'data': row});
        },
      );
      await h.pump(
        tester,
        Consumer(
          builder: (context, ref, _) => Scaffold(
            body: TextButton(
              onPressed: () => editModerationPolicy(
                context,
                ref,
                ModerationWorkspace.fromJson(cmsWorkspace()),
                const ModerationPolicy(
                  category: 'insults',
                  surface: 'listing',
                  action: 'hide',
                ),
              ),
              child: const Text('افتح السياسة'),
            ),
          ),
        ),
      );
      await _tap(tester, find.text('افتح السياسة'));
      await _tap(tester, find.text('حفظ السياسة'));
      await _tap(tester, find.text('قراءة السياسة الحالية'));
      expect(find.text('السياسة الحالية: منع النص'), findsOneWidget);
      expect(writes, 1);
      await _tap(tester, find.text('اعتماد النسخة الأحدث لهذا التعديل'));
      await _tap(tester, find.text('حفظ السياسة'));
      expect((_writes(h).last.data as Map)['policies'], [
        {'category': 'insults', 'surface': 'listing', 'action': 'hide'},
      ]);
      expect((_writes(h).last.data as Map)['expected_revision'], 5);
      await closeUx(tester);
    },
  );
  testWidgets(
    'exception creation and delete preserve exception type and archive revision',
    (tester) async {
      final h = CmsHarness(
        reply: (r) => r.method == 'GET'
            ? cmsDefaultReply(r)
            : const CmsReply({
                'data': {'revision': 5},
              }),
      );
      await h.pump(tester, const ContentModerationScreen());
      await tester.pumpAndSettle();
      await _tab(tester, 'exceptions');
      await _tap(tester, find.byKey(const ValueKey('moderation-add-rule')));
      expect(find.text('نوع القاعدة'), findsNothing);
      await tester.enterText(_pattern, 'اسم مكان اصطناعي');
      await _tap(tester, _saveRule);
      expect((_writes(h).single.data as Map)['kind'], 'exception');
      await _tap(tester, find.text('حذف'));
      await _tap(tester, find.text('حذف القاعدة'));
      expect(_writes(h).last.method, 'DELETE');
      expect(_writes(h).last.data, {'expected_revision': 4});
      await closeUx(tester);
    },
  );
  testWidgets(
    'surface toggle cannot enable hard runtime switch and does not optimistically bypass failure',
    (tester) async {
      final h = CmsHarness(
        reply: (r) => r.method == 'PATCH'
            ? const CmsReply({'message': 'تغيرت البيانات.'}, status: 409)
            : cmsDefaultReply(r),
      );
      await h.pump(tester, const ContentModerationScreen());
      await tester.pumpAndSettle();
      final tile = find.byKey(const ValueKey('moderation-surface-listing'));
      await _tap(tester, tile);
      expect(tester.widget<SwitchListTile>(tile).value, isFalse);
      expect(
        (_writes(h).single.data as Map).keys,
        unorderedEquals(['expected_revision', 'enabled']),
      );
      await tester.drag(find.byType(ListView).first, const Offset(0, 650));
      await tester.pumpAndSettle();
      expect(find.text('النظام معطل من إعداد التشغيل'), findsOneWidget);
      await closeUx(tester);
    },
  );
  testWidgets(
    'human review displays public text and requires a decision-compatible reason',
    (tester) async {
      final h = CmsHarness(
        reply: (r) => r.method == 'POST'
            ? const CmsReply({
                'data': {'revision': 2},
              })
            : cmsDefaultReply(r),
      );
      await h.pump(tester, const ContentModerationScreen());
      await tester.pumpAndSettle();
      await _tab(tester, 'review');
      await _tap(tester, find.byKey(const ValueKey('moderation-event-11')));
      final approve = find.byKey(const ValueKey('moderation-approve'));
      final reject = find.byKey(const ValueKey('moderation-reject'));
      expect(find.text('نص عام اصطناعي للمراجعة'), findsOneWidget);
      expect(tester.widget<FilledButton>(approve).onPressed, isNull);
      expect(tester.widget<OutlinedButton>(reject).onPressed, isNull);
      await _tap(tester, find.byType(DropdownButtonFormField<String>));
      await _tap(tester, find.text('السياق مسموح').last);
      expect(tester.widget<OutlinedButton>(reject).onPressed, isNull);
      await _tap(tester, approve);
      expect(find.byType(AlertDialog), findsNothing);
      expect(_writes(h).single.data, {
        'expected_revision': 1,
        'decision': 'approve',
        'reason': 'context_allowed',
      });
      await closeUx(tester);
    },
  );
  testWidgets(
    'personal-data preview redacts unexpected sensitive payload and explains why',
    (tester) async {
      final h = CmsHarness(
        reply: (r) => r.path.endsWith('/events/11')
            ? CmsReply({
                'data': {
                  ...cmsEventDetail(personal: true),
                  'pending_fields': {'title': 'SENSITIVE_NOT_RENDERED'},
                },
              })
            : cmsDefaultReply(r),
      );
      await h.pump(tester, const ContentModerationScreen());
      await tester.pumpAndSettle();
      await _tab(tester, 'review');
      await _tap(tester, find.byKey(const ValueKey('moderation-event-11')));
      expect(find.text('حُجبت البيانات الشخصية من المعاينة.'), findsOneWidget);
      expect(find.text('SENSITIVE_NOT_RENDERED'), findsNothing);
      expect(find.textContaining('لا يوجد نص معلق'), findsNothing);
      await closeUx(tester);
    },
  );
  testWidgets(
    'automatic private event cannot render a card, text, or review action',
    (tester) async {
      final h = CmsHarness(
        reply: (r) => r.path.endsWith('/events')
            ? CmsReply(
                cmsPage([
                  {
                    ...cmsEvent(surface: 'private_message'),
                    'body': 'PRIVATE_NOT_RENDERED',
                    'thread_id': 987,
                  },
                ]),
              )
            : cmsDefaultReply(r),
      );
      await h.pump(tester, const ContentModerationScreen());
      await tester.pumpAndSettle();
      await _tab(tester, 'review');
      expect(find.byKey(const ValueKey('moderation-event-11')), findsNothing);
      expect(find.text('PRIVATE_NOT_RENDERED'), findsNothing);
      expect(find.byType(AppRefreshStatus), findsOneWidget);
      expect(_writes(h), isEmpty);
      await closeUx(tester);
    },
  );
  testWidgets(
    'review conflict keeps reason until explicit state refresh and then shows decision log',
    (tester) async {
      var reads = 0;
      final h = CmsHarness(
        reply: (r) {
          if (r.method == 'POST') {
            return const CmsReply({'message': 'تغيرت الحالة.'}, status: 409);
          }
          if (r.path.endsWith('/events/11')) {
            reads++;
            return CmsReply({
              'data': cmsEventDetail(
                status: reads == 1 ? 'pending' : 'approved',
              ),
            });
          }
          return cmsDefaultReply(r);
        },
      );
      await h.pump(tester, const ContentModerationScreen());
      await tester.pumpAndSettle();
      await _tab(tester, 'review');
      await _tap(tester, find.byKey(const ValueKey('moderation-event-11')));
      await _tap(tester, find.byType(DropdownButtonFormField<String>));
      await _tap(tester, find.text('السياق مسموح').last);
      await _tap(tester, find.byKey(const ValueKey('moderation-approve')));
      expect(find.text('السياق مسموح'), findsOneWidget);
      expect(_writes(h), hasLength(1));
      await _tap(tester, find.text('قراءة الحالة الحالية'));
      expect(find.text('سجل قرارات المراجعة'), findsOneWidget);
      expect(find.byKey(const ValueKey('moderation-approve')), findsNothing);
      await closeUx(tester);
    },
  );
  for (final sameId in [false, true]) {
    testWidgets(
      'session change ${sameId ? 'same actor' : 'other actor'} withdraws editor and late response',
      (tester) async {
        final pending = Completer<CmsReply>();
        final h = CmsHarness(
          reply: (r) =>
              r.method == 'POST' ? pending.future : cmsDefaultReply(r),
        );
        await h.pump(tester, const ContentModerationScreen());
        await tester.pumpAndSettle();
        await _tab(tester, 'rules');
        await _tap(tester, find.byKey(const ValueKey('moderation-add-rule')));
        await tester.enterText(_pattern, 'مدخلات الموظف السابق');
        await tester.tap(_saveRule);
        await tester.pump();
        Stage6SecureSessionStore.instance.beginSessionChange();
        h.auth.change(cmsUser(id: sameId ? 80 : 81));
        await tester.pumpAndSettle();
        expect(find.text('مدخلات الموظف السابق'), findsNothing);
        expect(_pattern, findsNothing);
        pending.complete(
          const CmsReply({
            'data': {'revision': 5},
          }),
        );
        await tester.pumpAndSettle();
        expect(find.text('تغيّر الحساب'), findsWidgets);
        expect(_writes(h), hasLength(1));
        expect(tester.takeException(), isNull);
        await closeUx(tester);
      },
    );
  }
  testWidgets('loading failure retry and real empty dictionary are distinct', (
    tester,
  ) async {
    var workspaceReads = 0;
    final h = CmsHarness(
      reply: (r) {
        if (r.path.endsWith('/workspace')) {
          workspaceReads++;
          return workspaceReads == 1
              ? const CmsReply({'message': 'تعذر الوصول مؤقتًا.'}, status: 503)
              : CmsReply({'data': cmsWorkspace()});
        }
        if (r.path.endsWith('/rules')) return CmsReply(cmsPage([]));
        return cmsDefaultReply(r);
      },
    );
    await h.pump(tester, const ContentModerationScreen());
    await tester.pumpAndSettle();
    expect(find.byType(AppErrorState), findsOneWidget);
    tester.widget<AppErrorState>(find.byType(AppErrorState)).onRetry();
    await tester.pumpAndSettle();
    await _tab(tester, 'rules');
    expect(find.text('لا توجد قواعد في هذه التصفية'), findsOneWidget);
    expect(workspaceReads, 2);
    await closeUx(tester);
  });
  for (final scale in [1.0, 2.4]) {
    testWidgets(
      'RTL 320px all sections and long rule dialog remain usable at scale $scale',
      (tester) async {
        final h = CmsHarness();
        final boundary = GlobalKey();
        await h.pump(
          tester,
          const ContentModerationScreen(),
          size: const Size(320, 840),
          scale: scale,
          boundary: boundary,
        );
        await tester.pumpAndSettle();
        expect(
          Directionality.of(
            tester.element(find.byType(ContentModerationScreen)),
          ),
          TextDirection.rtl,
        );
        if (scale == 1) {
          await uxPreview(tester, boundary, 'moderation-overview-rtl');
        }
        for (final section in [
          'rules',
          'exceptions',
          'policies',
          'review',
          'history',
        ]) {
          await _tab(tester, section);
          expect(tester.takeException(), isNull);
        }
        await _tab(tester, 'rules');
        await _tap(tester, find.byKey(const ValueKey('moderation-add-rule')));
        await tester.enterText(
          _pattern,
          'قاعدة عربية اصطناعية تحفظ النص وتعمل عند تكبير الخط',
        );
        await _tap(tester, find.text('إلغاء'));
        expect(tester.takeException(), isNull);
        await closeUx(tester);
      },
    );
  }
}
