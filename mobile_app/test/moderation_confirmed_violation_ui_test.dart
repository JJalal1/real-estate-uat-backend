import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/messages/data/message_repository.dart';
import 'package:real_estate_mobile/features/moderation/presentation/content_moderation_screen.dart';
import 'package:real_estate_mobile/features/support/domain/support_workspace_models.dart';
import 'package:real_estate_mobile/features/support/presentation/support_report_task_screen.dart';

import 'support/content_moderation_fixtures.dart';
import 'support/owner_ux_fixtures.dart' show closeUx, loadUxFixtures;

Future<void> _tap(WidgetTester tester, Finder target) async {
  await tester.ensureVisible(target);
  await tester.pumpAndSettle();
  await tester.tap(target);
  await tester.pumpAndSettle();
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUpAll(loadUxFixtures);

  test(
    'private appeal evidence rejects a response outside the one-message scope',
    () async {
      var unrelated = false;
      final h = CmsHarness(
        reply: (_) => CmsReply({
          'data': {
            'evidence': {'mode': 'message', 'message_id': 80},
            'messages': [
              {'id': 80, 'body': 'رسالة اصطناعية واحدة'},
              if (unrelated) {'id': 81, 'body': 'رسالة خارج النطاق'},
            ],
          },
        }),
      );
      await h.container.read(authControllerProvider.future);
      final repository = h.container.read(messageRepositoryProvider);
      expect(
        await repository.openPrivateAppealEvidence(
          reportId: 7,
          appealCaseId: 52,
        ),
        'رسالة اصطناعية واحدة',
      );
      expect(
        h.adapter.requests.single.path,
        '/admin/messages/reports/7/content',
      );
      expect(h.adapter.requests.single.queryParameters, {
        'purpose': 'report_review',
        'appeal_case_id': 52,
      });
      unrelated = true;
      await expectLater(
        repository.openPrivateAppealEvidence(reportId: 7, appealCaseId: 52),
        throwsFormatException,
      );
    },
  );

  testWidgets('the assigned reviewer attests only eligible report evidence', (
    tester,
  ) async {
    const reportsPath = '/admin/workspace/tasks/7/reports';
    const decisionPath = '/admin/workspace/tasks/7/report-decision';
    var attempts = 0;
    final h = CmsHarness(
      reply: (request) {
        if (request.path == decisionPath) {
          return CmsReply({
            'data': {'saved': ++attempts > 1},
          });
        }
        expect(request.path, reportsPath);
        return const CmsReply({
          'data': {
            'target': {'id': 19, 'name': 'مستخدم اختباري'},
            'permissions': {'decide': true},
            'last_page': 1,
            'total_reports': 2,
            'distinct_reporters': 1,
            'actions': [],
            'reports': [
              {
                'id': 41,
                'type': 'listing',
                'reason': 'duplicate',
                'can_confirm_violation': true,
              },
              {
                'id': 42,
                'type': 'advertiser',
                'reason': 'fraud',
                'can_confirm_violation': false,
              },
            ],
          },
        });
      },
    );

    await h.pump(
      tester,
      SupportReportTaskScreen(
        task: SupportTaskItem.fromJson({
          'id': 7,
          'source_type': 'report',
          'source_id': 1,
          'subject': 'بلاغات اصطناعية',
          'status': 'in_progress',
        }),
      ),
    );
    await tester.pumpAndSettle();
    final confirm = find.byKey(const ValueKey('report-confirm-violation'));
    await _tap(tester, find.text('احتيال'));
    expect(confirm, findsNothing);
    await _tap(tester, find.text('إغلاق'));

    for (var attempt = 0; attempt < 2; attempt++) {
      await _tap(tester, find.text('إعلان مكرر'));
      await _tap(tester, confirm);
      await tester.enterText(
        find.byType(TextField),
        'دليل اصطناعي راجعه الموظف',
      );
      await tester.pumpAndSettle();
      final save = find.widgetWithText(FilledButton, 'حفظ');
      expect(tester.widget<FilledButton>(save).onPressed, isNull);
      await _tap(
        tester,
        find.byKey(const ValueKey('report-violation-severity')),
      );
      await _tap(tester, find.text('متوسطة').last);
      await _tap(tester, save);
      if (attempt == 0) {
        expect(find.text('سُجّل إثبات المخالفة.'), findsNothing);
        await tester.pump(const Duration(seconds: 5));
        await tester.pumpAndSettle();
      }
    }

    final writes = h.adapter.requests
        .where((request) => request.path == decisionPath)
        .toList();
    expect(writes, hasLength(2));
    expect(writes.first.data, writes.last.data);
    expect(writes.last.data, {
      'action': 'confirm_violation',
      'case_id': 41,
      'reason': 'دليل اصطناعي راجعه الموظف',
      'severity': 'moderate',
      'client_key': isA<String>(),
    });
    expect(find.text('سُجّل إثبات المخالفة.'), findsOneWidget);
    await closeUx(tester);
  });

  testWidgets('the public human-review rejection can assign severity', (
    tester,
  ) async {
    final h = CmsHarness(
      reply: (request) => request.method == 'POST'
          ? const CmsReply({
              'data': {'revision': 2},
            })
          : cmsDefaultReply(request),
    );
    await h.pump(tester, const ContentModerationScreen());
    await tester.pumpAndSettle();
    await _tap(tester, find.byKey(const ValueKey('moderation-tab-review')));
    await _tap(tester, find.byKey(const ValueKey('moderation-event-11')));
    final severity = find.byKey(
      const ValueKey('moderation-violation-severity'),
    );
    expect(severity, findsNothing);
    await _tap(tester, find.byType(DropdownButtonFormField<String>));
    await _tap(tester, find.text('مخالفة السياسة').last);
    await _tap(tester, severity);
    await _tap(tester, find.text('خطيرة').last);
    await _tap(tester, find.byKey(const ValueKey('moderation-reject')));

    final write = h.adapter.requests.singleWhere(
      (request) => request.method == 'POST',
    );
    expect(write.path, '/admin/content-moderation/events/11/decision');
    expect(write.data, {
      'expected_revision': 1,
      'decision': 'reject',
      'reason': 'policy_violation',
      'severity': 'serious',
    });
    await closeUx(tester);
  });
}
