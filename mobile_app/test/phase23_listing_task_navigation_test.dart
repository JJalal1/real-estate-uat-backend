import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/theme/app_theme.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/reviews/data/listing_review_repository.dart';
import 'package:real_estate_mobile/features/reviews/domain/listing_duplicate_candidate.dart';
import 'package:real_estate_mobile/features/reviews/domain/listing_review_models.dart';
import 'package:real_estate_mobile/features/support/data/support_workspace_repository.dart';
import 'package:real_estate_mobile/features/support/domain/support_workspace_models.dart';
import 'package:real_estate_mobile/features/support/presentation/support_tasks_screen.dart';

class _Actor extends AuthController {
  @override
  Future<AuthUser?> build() async => AuthUser.fromJson({
        'id': 6,
        'name': 'Synthetic support actor',
        'account_status': 'active',
        'roles': ['support_agent'],
        'permissions': ['listings.moderate', 'support.handle_reports'],
      });

  void changeAccount() {
    state = AsyncData(AuthUser.fromJson({
      'id': 26,
      'name': 'Other synthetic actor',
      'account_status': 'active',
      'roles': ['registered_user'],
    }));
  }
}

class _Tasks implements SupportWorkspaceRepository {
  _Tasks({this.report = false});
  final bool report;
  bool completed = false;
  int loads = 0;
  @override
  Future<SupportTaskPage> tasks({
    int page = 1,
    int perPage = 40,
    String scope = 'inbox',
    String? type,
    String? category,
    String? status,
    String? priority,
    String? governorate,
    String? severity,
    int? assigneeId,
    DateTime? createdFrom,
    DateTime? createdTo,
    bool overdue = false,
    bool actingAsAgent = false,
  }) async {
    loads++;
    return SupportTaskPage(currentPage: page, lastPage: 1,
      total: completed ? 0 : 1, items: completed ? [] : [
        SupportTaskItem.fromJson({
          'id': 700,
          'source_type': report ? 'report' : 'listing_review',
          'source_id': report ? 9 : 106,
          'subject': 'Owned listing verification task',
          'status': 'in_progress',
          'priority': 'normal',
          'is_mine': true,
          'can_claim': false,
          'is_overdue': false,
        }),
      ]);
  }

  final decisions = <(int, String)>[];
  final reportQueries = <(int, String?)>[];

  @override
  Future<Map<String, dynamic>> reportGroup(int id, {int page = 1, String? type}) async {
    reportQueries.add((page, type));
    return {
    'target': {'id': 99, 'name': 'Synthetic reported account', 'status': 'active'},
    'total_reports': 6, 'distinct_reporters': 6, 'last_page': 1,
    'report_counts': {'listing': 4, 'feedback': 2},
    'filtered_total': type == null ? 6 : 1,
    'status': completed ? 'rejected' : 'in_progress',
    'permissions': {'decide': !completed, 'contact': !completed, 'listing': true, 'account': true},
    'reports': [
      if (type != 'feedback')
        {'id': 9, 'reporter_id': 26, 'reporter_name': 'Synthetic reporter',
          'type': 'listing', 'reason': 'fraud', 'details': 'Synthetic listing evidence',
          'property': {'id': 103, 'title': 'Synthetic listed property', 'belongs_to_target': true},
          'files': <Object>[]},
      if (type != 'listing')
        {'id': 10, 'reporter_id': 27, 'reporter_name': 'Synthetic feedback reporter',
          'type': 'advertiser', 'context_property_id': 103, 'reason': 'abuse',
          'details': 'Synthetic account evidence',
          'property': {'id': 103, 'title': 'Synthetic listed property', 'belongs_to_target': true},
          'files': <Object>[]},
    ],
    'actions': <Object>[],
    };
  }

  @override
  Future<void> decideReportGroup(int id, Map<String, dynamic> decision) async {
    decisions.add((id, decision['action'] as String));
    completed = decision['action'] == 'dismiss';
  }

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      throw UnimplementedError('$invocation');
}

class _Reviews implements ListingReviewRepository {
  final requestedIds = <int>[];
  Completer<(ReviewListingDetail, List<ListingDuplicateCandidate>)>? pending;

  (ReviewListingDetail, List<ListingDuplicateCandidate>) result(int id) => (
        ReviewListingDetail.fromJson({
          'id': id,
          'title': 'Private case for listing $id',
          'purpose': 'rent',
          'type': 'apartment',
          'price': 175000,
          'review_status': 'under_review',
          'owner': {'name': 'Synthetic publisher'},
          'latitude': 15.3694,
          'longitude': 44.191,
          'review_history': [
            {'action': 'submitted', 'actor_name': 'Synthetic publisher'},
            {'action': 'review_started', 'actor_name': 'Synthetic reviewer'},
          ],
        }),
        <ListingDuplicateCandidate>[],
      );

  @override
  Future<(ReviewListingDetail, List<ListingDuplicateCandidate>)> evidence(
      int id) async {
    requestedIds.add(id);
    if (pending != null) return pending!.future;
    return result(id);
  }

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      throw UnimplementedError('$invocation');
}

Future<ProviderContainer> _openTasks(
    WidgetTester tester, _Reviews reviews, {_Tasks? tasks}) async {
  final container = ProviderContainer(overrides: [
    authControllerProvider.overrideWith(_Actor.new),
    supportWorkspaceRepositoryProvider.overrideWithValue(tasks ?? _Tasks()),
    listingReviewRepositoryProvider.overrideWithValue(reviews),
  ]);
  await container.read(authControllerProvider.future);
  await tester.pumpWidget(UncontrolledProviderScope(
    container: container,
    child: MaterialApp(
      theme: AppTheme.light,
      home: const SupportTasksScreen(initialScope: 'mine'),
    ),
  ));
  await tester.pumpAndSettle();
  return container;
}

void main() {
  testWidgets('grouped report filter keeps the group total separate from results',
      (tester) async {
    final tasks = _Tasks(report: true);
    final container = await _openTasks(tester, _Reviews(), tasks: tasks);
    addTearDown(container.dispose);
    await tester.tap(find.text('فتح'));
    await tester.pumpAndSettle();
    expect(find.text('٦ بلاغات من ٦ حسابات مختلفة'), findsOneWidget);
    await tester.tap(find.widgetWithText(ChoiceChip, 'إعلانات'));
    await tester.pumpAndSettle();
    expect(tasks.reportQueries, [(1, null), (1, 'listing')]);
    expect(find.text('نتائج التصفية · ١'), findsOneWidget);
    expect(find.text('٦ بلاغات من ٦ حسابات مختلفة'), findsOneWidget);
    expect(find.text('Synthetic listing evidence'), findsNothing);
    await tester.tap(find.widgetWithText(ListTile, 'احتيال'));
    await tester.pumpAndSettle();
    expect(find.text('Synthetic listing evidence'), findsOneWidget);
    expect(find.text('فتح الإعلان المبلّغ عنه'), findsOneWidget);
    expect(find.text('فتح ملف المستخدم'), findsNothing);
    await tester.tap(find.widgetWithText(TextButton, 'إغلاق'));
    await tester.pumpAndSettle();
    await tester.tap(find.widgetWithText(ChoiceChip, 'التعليقات والتقييمات'));
    await tester.pumpAndSettle();
    expect(tasks.reportQueries, [(1, null), (1, 'listing'), (1, 'feedback')]);
    expect(find.widgetWithText(ChoiceChip, 'محادثات'), findsNothing);
    expect(find.widgetWithText(ChoiceChip, 'الحساب'), findsNothing);
    await tester.tap(find.widgetWithText(ListTile, 'إساءة'));
    await tester.pumpAndSettle();
    expect(find.text('Synthetic account evidence'), findsOneWidget);
    expect(find.text('فتح ملف المستخدم'), findsOneWidget);
    expect(find.text('فتح الإعلان المرتبط'), findsOneWidget);
    expect(find.text('إيقاف الإعلان مؤقتًا'), findsNothing);
    expect(tester.takeException(), isNull);
  });

  testWidgets('report decision requires an explanation and targets the owned case',
      (tester) async {
    final tasks = _Tasks(report: true);
    final container = await _openTasks(tester, _Reviews(), tasks: tasks);
    addTearDown(container.dispose);
    await tester.ensureVisible(find.text('فتح'));
    await tester.tap(find.text('فتح'));
    await tester.pumpAndSettle();
    expect(find.text('Synthetic reported account'), findsOneWidget);
    final dismiss = find.text('رفض البلاغات');
    await tester.scrollUntilVisible(dismiss, 220,
        scrollable: find.byType(Scrollable).first);
    await tester.tap(dismiss);
    await tester.pumpAndSettle();
    await tester.tap(find.text('حفظ'));
    await tester.pumpAndSettle();
    expect(tasks.decisions, isEmpty);
    await tester.enterText(find.byType(TextField), 'البلاغ لا يتضمن مخالفة.');
    await tester.pump();
    await tester.tap(find.text('حفظ'));
    await tester.pumpAndSettle();
    expect(tasks.decisions, [(700, 'dismiss')]);
    expect(tester.takeException(), isNull);
  });

  testWidgets('owned task opens its exact case and refreshes after returning',
      (tester) async {
    final reviews = _Reviews();
    final tasks = _Tasks();
    final container = await _openTasks(tester, reviews, tasks: tasks);
    addTearDown(container.dispose);
    await tester.ensureVisible(find.text('فتح'));
    await tester.tap(find.text('فتح'));
    await tester.pumpAndSettle();
    expect(reviews.requestedIds, [106]);
    expect(find.text('Private case for listing 106'), findsOneWidget);
    final list = find.byType(Scrollable).first;
    final details = find.text('تفاصيل الإعلان');
    await tester.scrollUntilVisible(details, 220, scrollable: list);
    await tester.pumpAndSettle();
    await tester.tap(details);
    await tester.pumpAndSettle();
    expect(find.text('شقة'), findsOneWidget);
    expect(find.text('apartment'), findsNothing);
    expect(find.text('طلبات التحقيق'), findsNothing);
    expect(find.textContaining('سجل المراجعة'), findsNothing);
    expect(find.text('أُرسل للمراجعة'), findsNothing);
    tasks.completed = true;
    Navigator.of(tester.element(details)).pop(true);
    await tester.pumpAndSettle();
    expect(tasks.loads, 2);
    expect(find.text('Owned listing verification task'), findsNothing);
    expect(tester.takeException(), isNull);
  });

  testWidgets('late private case response cannot cross an account switch',
      (tester) async {
    final reviews = _Reviews()
      ..pending =
          Completer<(ReviewListingDetail, List<ListingDuplicateCandidate>)>();
    final container = await _openTasks(tester, reviews);
    addTearDown(container.dispose);
    await tester.ensureVisible(find.text('فتح'));
    await tester.tap(find.text('فتح'));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 400));
    expect(reviews.requestedIds, [106]);
    (container.read(authControllerProvider.notifier) as _Actor).changeAccount();
    reviews.pending!.complete(reviews.result(106));
    await tester.pumpAndSettle();
    expect(find.text('Private case for listing 106'), findsNothing);
    expect(find.text('تغيّر الحساب'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}
