import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

void main() {
  test('admin workspace exposes only the requested core sections', () async {
    final source = await File(
      'lib/features/admin/presentation/admin_dashboard_screen.dart',
    ).readAsString();

    expect(source, isNot(contains('الحجوزات والمعاينات')));
    for (final label in const [
      'المستخدمون والأدوار والصلاحيات',
      'الإعلانات والمراجعة',
      'الخريطة والمناطق',
      'الدعم والبلاغات',
      'الخدمات والمدفوعات',
      'سجل العمليات',
      'الإعدادات',
    ]) {
      expect(source.contains(label), isTrue, reason: 'missing: $label');
    }
  });

  test('support workspace exposes staff and manager workflows', () async {
    final workspace = await File(
      'lib/features/support/presentation/support_workspace_screen.dart',
    ).readAsString();
    final task = await File(
      'lib/features/support/presentation/support_report_task_screen.dart',
    ).readAsString();
    final router = await File('lib/router/app_router.dart').readAsString();
    for (final label in const ['المهام', 'الرسائل', 'المستخدمون', 'سجل العمل والمتابعة']) {
      expect(workspace, contains(label));
    }
    for (final label in const [
      'مراسلة المبلّغ', 'حظر الإعلان', 'إيقاف الإعلان مؤقتًا',
      'حظر المستخدم', 'إيقاف المستخدم مؤقتًا', 'إنهاء المراجعة',
    ]) {
      expect(task, contains(label));
    }
    expect(router, isNot(contains('SupportAdminScreen(')));
    expect(router, isNot(contains('ConversationReportsScreen(')));
  });

  test('active region and review UI do not restore exclusive broker regions',
      () async {
    final regions = await File(
      'lib/features/regions/presentation/regions_management_screen.dart',
    ).readAsString();
    final review = await File(
      'lib/features/reviews/presentation/listing_review_screen.dart',
    ).readAsString();

    expect(regions.contains('لا يتم تعيين دلال لمنطقة أو مربع'), isTrue);
    expect(review.contains('الدلال الرئيسي'), isFalse);
    expect(review.contains('دلال حصري'), isFalse);
  });
}
