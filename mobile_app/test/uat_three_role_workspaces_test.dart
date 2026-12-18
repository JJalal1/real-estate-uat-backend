import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

void main() {
  String read(String relative) => File(relative).readAsStringSync();

  test('support employees use one workspace with a shared inbox', () {
    final shell = read('lib/features/app_shell/presentation/app_shell_screen.dart');
    expect(shell, contains("label: 'لوحة الدعم'"));
    expect(shell, isNot(contains("label: 'لوحة الفريق'")));
    expect(shell, contains("label: 'الوارد'"));
    expect(shell, contains('SupportMapScreen('));
    expect(shell, contains('SupportMessagesScreen('));
    expect(shell, isNot(contains('الدخول كمستخدم')));
    expect(shell, isNot(contains('العودة إلى الدعم')));
    expect(shell, isNot(contains("label: 'مهامي'")));
    expect(shell, isNot(contains("label: 'الأعمال'")));
    expect(shell, isNot(contains("label: 'الفريق'")));
    expect(shell, contains("roles.contains('support_agent')"));
    expect(shell, isNot(contains("roles.contains('support_manager')")));
  });

  test('general manager has executive-only primary navigation', () {
    final shell = read('lib/features/app_shell/presentation/app_shell_screen.dart');
    expect(shell, contains('GeneralManagerOperationsScreen(GeneralManagerSection.home)'));
    expect(shell, contains('ManagerMarketScreen()'));
    expect(shell, contains('ManagerAdministrationScreen()'));
    expect(shell, contains('GeneralManagerFinanceWorkspaceScreen()'));
    expect(shell, contains("label: 'الرئيسية'"));
    expect(shell, contains("label: 'السوق'"));
    expect(shell, contains("label: 'الإدارة'"));
    expect(shell, contains("label: 'المالية'"));
    expect(shell, isNot(contains("label: 'التقارير'")));
    expect(shell, contains("roles.contains('super_admin')"));
    expect(shell, isNot(contains('PlatformReviewsScreen()')));
    expect(shell, isNot(contains('PlatformOperationsScreen()')));
    expect(shell, isNot(contains("label: 'المراجعات'")));
    expect(shell, isNot(contains("label: 'المستخدمون'")));
    expect(shell, isNot(contains("label: 'المنصة'")));
  });

  test('general manager command center is interactive and not a support queue', () {
    final pages = read('lib/features/admin/presentation/manager_market_screen.dart');
    final operations = read('lib/features/admin/presentation/general_manager_operations_screen.dart');
    final administration = read('lib/features/admin/presentation/manager_administration_screen.dart');
    final repo = read('lib/features/admin/data/general_manager_repository.dart');
    expect(repo, contains('/admin/workspace/general-manager'));
    expect(repo, contains('/operations'));
    expect(repo, contains('/decisions'));
    expect(repo, contains('/place-search'));
    expect(operations, contains('يحتاج قرارك'));
    expect(operations, contains('إرسال القرار إلى الدعم'));
    expect(operations, contains('/support/internal'));
    expect(pages, isNot(contains('توزيع العقارات حسب المحافظة')));
    expect(pages, contains('كل المحافظات'));
    expect(pages, contains('الصفقات المكتملة'));
    expect(pages, isNot(contains('MapLibreMap(')));
    expect(administration, isNot(contains('فرق المحافظات')));
    expect(administration, contains('GeneralManagerAccountsScreen'));
    expect(administration, contains('ManagerAuditScreen'));
    expect(administration, isNot(contains('طرق الدفع')));
    expect(operations, contains('رحلة العقار'));
    expect(operations, contains('GeneralManagerFinanceWorkspaceScreen'));
    expect(operations, contains("'7d': '٧ أيام'"));
    expect(operations, contains("'30d': '٣٠ يومًا'"));
    expect(operations, isNot(contains('SupportTasksScreen(')));
    expect(operations, isNot(contains('SupportTeamScreen(')));
  });

  test('template consumer navigation preserves gated listings and messaging access', () {
    final shell = read('lib/features/app_shell/presentation/app_shell_screen.dart');
    expect(shell, contains("label: 'الرئيسية'"));
    expect(shell, contains("label: 'الرسائل'"));
    expect(shell, contains("label: 'إعلاناتي'"));
    final router = read('lib/router/app_router.dart');
    final addProperty = router.split("path: '/add-property'")[1].split("path: '/my-listings'")[0];
    expect(addProperty, contains('Stage6AuthGate('));
    expect(addProperty, contains('requireListingEligible: true'));
    expect(shell, contains('Stage6AuthGate(guestIcon: Icons.chat_bubble_outline, child: MessagesScreen())'));
    expect(File('lib/features/account/presentation/account_screen.dart').readAsStringSync(), isNot(contains("context.push('/bookings')")));
    expect(shell, contains("label: 'إعلاناتي'"));
    expect(shell, contains("label: 'حسابي'"));
    expect(shell, isNot(contains("label: 'الخدمات'")));
    expect(shell, isNot(contains("label: 'المشاريع'")));
  });

  test('shared support queue contract remains available', () {
    final repo = read('lib/features/support/data/support_workspace_repository.dart');
    final screen = read('lib/features/support/presentation/support_tasks_screen.dart');
    expect(repo, contains('/admin/workspace/tasks/\$taskId/claim'));
    expect(repo, contains('/admin/workspace/dashboard'));
    expect(repo, contains('/admin/workspace/staff'));
    expect(screen, contains('استلم'));
    expect(screen, isNot(contains('متابعة التواصل')));
    expect(screen, contains('انتظار المستخدم'));
    expect(screen, contains('يحتاج متابعة'));
  });
}
