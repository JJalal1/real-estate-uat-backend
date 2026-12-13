import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/features/admin/presentation/general_manager_finance_screens.dart';
import 'package:real_estate_mobile/features/financial/data/financial_repository.dart';
import 'package:real_estate_mobile/features/financial/domain/financial_models.dart';
import 'package:real_estate_mobile/features/regions/data/region_repository.dart';
import 'package:real_estate_mobile/features/regions/domain/region_models.dart';
import 'package:real_estate_mobile/features/support/presentation/support_payment_review_screen.dart';

import 'support/owner_ux_fixtures.dart';

class _SupportPaymentRepository implements FinancialRepository {
  final decisions = <(int, String, String?, bool)>[];
  int proofLoads = 0;

  @override
  Future<FinancialPayment> adminPayment(
    int paymentId, {
    bool actingAsAgent = false,
  }) async => FinancialPayment(
        id: paymentId,
        reference: 'PAY-TEST',
        receivableReference: 'DUE-TEST',
        status: 'under_review',
        amount: 10000,
        currency: 'YER',
        propertyTitle: 'شقة اختبار المراجعة',
        hasProof: true,
      );

  @override
  Future<Response<List<int>>> paymentProof(
    int paymentId, {
    bool actingAsAgent = false,
  }) async {
    proofLoads++;
    return Response(
      requestOptions: RequestOptions(path: '/test-proof'),
      data: uxImage,
    );
  }

  @override
  Future<FinancialPayment> reviewPayment(
    int paymentId,
    String decision, {
    String? note,
    bool actingAsAgent = false,
  }) async {
    decisions.add((paymentId, decision, note, actingAsAgent));
    return FinancialPayment(
      id: paymentId,
      reference: 'PAY-TEST',
      status: 'correction_required',
      amount: 10000,
      currency: 'YER',
    );
  }

  @override
  dynamic noSuchMethod(Invocation invocation) => super.noSuchMethod(invocation);
}

class _FinanceRegions extends Fake implements RegionRepository {
  @override
  Future<List<GovernorateModel>> governorates() async =>
      GovernorateModel.fromRows([
        {'id': 7, 'code': 'SAN', 'name_ar': 'صنعاء'},
      ]);
}

class _ManagerFinanceRepository extends Fake implements FinancialRepository {
  final filters =
      <(String, String?, String?, int?, String?, String?, String?, String?)>[];
  final followUps = <int>[];
  final disputeResolutions = <(int, String, String)>[];

  static const receivable = {
    'id': 42,
    'reference': 'DUE-42',
    'property_title': 'فيلا تجريبية',
    'debtor_name': 'مستأجر تجريبي',
    'debtor_role': 'renter',
    'remaining_amount': 14000,
    'amount_total': 14000,
    'amount_paid': 0,
    'currency': 'YER',
    'status': 'open',
  };

  @override
  Future<Map<String, dynamic>> adminWorkspace({
    String period = '30d',
    String? transactionType,
    String? advertiserType,
    int? governorateId,
    String? propertyType,
    String? paymentStatus,
    String? debtorGroup,
    String? receivableStatus,
  }) async {
    filters.add((
      period,
      transactionType,
      advertiserType,
      governorateId,
      propertyType,
      paymentStatus,
      debtorGroup,
      receivableStatus,
    ));
    return {
      'summary': {
        'gross_transaction_value': 70000,
        'payments_waiting_review': 1,
      },
      'collection': {
        'confirmed_amounts': {'YER': 9000},
        'outstanding_amounts': {'YER': 14000},
        'outstanding_user_amounts': {'YER': 14000},
        'receivables': [receivable],
      },
      'deals': [
        {
          'property_title': 'فيلا تجريبية',
          'transaction_type': 'rent',
          'currency': 'YER',
          'base_amount': 70000,
          'listing_price': 80000,
          'listing_currency': 'YER',
          'property_type': 'villa',
          'governorate_name': 'صنعاء',
          'frozen_at': '2026-11-30T12:00:00Z',
          'platform_share_amount': 14000,
          'receivable_id': 42,
          'debtor_role': 'renter',
        },
      ],
      'payments': [
        {
          'property_title': 'إيصال اختبار',
          'payer_name': 'مستأجر تجريبي',
          'payment_method': 'جيب',
          'currency': 'YER',
          'required_amount': 14000,
          'status': 'under_review',
        },
      ],
      'audit_log': [
        {
          'id': 3,
          'action': 'finance.payment_proof_submitted',
          'actor_name': 'مستأجر تجريبي',
        },
      ],
      'disputes': [
        {
          'id': 19,
          'reference': 'DSP-19',
          'opened_by_name': 'مستخدم محذوف',
          'status': disputeResolutions.isEmpty ? 'open' : 'resolved',
          'reason': 'فرق في مبلغ المستحق',
          'post_erasure': true,
          'can_resolve': disputeResolutions.isEmpty,
        },
      ],
    };
  }

  @override
  Future<void> resolvePostErasureDispute(int disputeId, {
    required String decision,
    required String resolution,
  }) async {
    disputeResolutions.add((disputeId, decision, resolution));
  }

  @override
  Future<Map<String, dynamic>> adminReceivableFollowUp(int receivableId) async {
    followUps.add(receivableId);
    return receivable;
  }

  @override
  Future<List<FinancialPaymentMethod>> adminPaymentMethods() async => [
        const FinancialPaymentMethod(
          id: 1,
          key: 'jeeb',
          name: 'جيب',
          beneficiaryName: 'المستفيد التجريبي',
          destinationLabel: 'رقم المحفظة',
          destinationValue: '123',
          currency: 'YER',
          available: true,
        ),
      ];
}

void main() {
  test('financial balances preserve currency and read earlier YER summaries', () {
    final mixed = FinancialAccountSummary.fromJson({
      'pending_payouts': 20000,
      'amounts_by_currency': {
        'pending_payouts': {'YER': 20000, 'USD': 12.5},
        'open_platform_due': {'SAR': 6},
      },
    });
    expect(mixed.pendingPayouts, {'YER': 20000, 'USD': 12.5});
    expect(mixed.openPlatformDue, {'SAR': 6});
    expect(FinancialAccountSummary.fromJson({'paid_payouts': 25}).paidPayouts, {'YER': 25});
  });

  test('listing editor keeps monthly price and selected rental conditions before settlement', () {
    final source = File(
      'lib/features/properties/presentation/listing_editor_screen.dart',
    ).readAsStringSync();

    expect(source, contains('final _monthlyRent = TextEditingController()'));
    expect(source, contains('final _rentalTermMonths = TextEditingController()'));
    expect(source, contains('final _advanceMonths = TextEditingController()'));
    expect(source, contains('الإيجار الشهري'));
    expect(source, contains('RentalConditionsEditor'));
    final conditions = File('lib/features/properties/presentation/rental_conditions_editor.dart').readAsStringSync();
    expect(conditions, contains('عدد أشهر المقدم'));
    expect(source, isNot(contains('مدة التأجير يجب أن تكون من شهر إلى 24 شهراً.')));
    expect(source, contains("String _priceDisplayMode = 'excludes_sai'"));
  });

  test('published Sai consent clearly applies to a platform-sourced completed deal with explicit action', () {
    final source = File(
      'lib/features/properties/presentation/my_listings_screen.dart',
    ).readAsStringSync();

    expect(
      source,
      contains(
        'ألتزم بسداد مستحق المنصة من السعي عند إتمام صفقة جاءت من عميل عبر المنصة، وفق نسبة المنصة الموضحة.',
      ),
    );
    expect(source, contains('إقرار السعي للإعلان المنشور'));
    expect(source, contains('أوافق على الإقرار'));
    expect(source, contains('financialRepositoryProvider).attestSai(item.id)'));
  });

  test('Financial V1 repository uses authoritative user and GM API routes', () {
    final source = File(
      'lib/features/financial/data/financial_repository.dart',
    ).readAsStringSync();

    expect(source, contains('/properties/\$propertyId/financial-config'));
    expect(source, contains('/finance/sai-attestations/pending'));
    expect(source, contains('/finance/payments/\$paymentId/proof'));
    expect(source, contains('/finance/receivables/\$receivableId/payments'));
    expect(source, contains('/admin/finance/payments/\$paymentId'));
    expect(source, contains('/admin/finance/payments/\$paymentId/review'));
    expect(source, contains('/admin/finance/summary'));
    expect(source, contains('/admin/finance/workspace'));
    expect(source, contains('/admin/finance/payment-methods'));
  });

  test('manual payment journey contains locked anti fraud and evidence steps', () {
    final source = File(
      'lib/features/financial/presentation/deal_financial_screen.dart',
    ).readAsStringSync();

    expect(source, contains('إتمام الدفع'));
    expect(source, contains('لا تحول إلى أي رقم آخر يرسله لك شخص عبر المحادثات'));
    expect(source, contains('بيانات الدفع المعتمدة تظهر في هذه الصفحة فقط'));
    expect(source, contains('نسخ الرقم'));
    expect(source, contains('نسخ المبلغ'));
    expect(source, contains('لقد أتممت التحويل'));
    expect(source, contains('إرسال للتحقق'));
    expect(source, contains('لا تدفع مرة أخرى لهذه العملية'));
  });

  test('wallet logos are bundled declared and mapped to their payment methods', () {
    expect(File('assets/payments/jeeb.png').existsSync(), isTrue);
    expect(File('assets/payments/kuraimi.png').existsSync(), isTrue);
    expect(File('assets/payments/jawali.png').existsSync(), isTrue);
    final pubspec = File('pubspec.yaml').readAsStringSync();
    final models = File(
      'lib/features/financial/domain/financial_models.dart',
    ).readAsStringSync();
    expect(pubspec, contains('assets/payments/'));
    expect(models, contains("'assets/payments/jeeb.png'"));
    expect(models, contains("'assets/payments/kuraimi.png'"));
    expect(models, contains("'assets/payments/jawali.png'"));
  });

  test('advertiser financial account includes deals payouts and platform receivables', () {
    final source = File(
      'lib/features/financial/presentation/financial_account_screen.dart',
    ).readAsStringSync();

    expect(source, contains('ملخص الحساب'));
    expect(source, contains('مستحقات المنصة عليّ'));
    expect(source, contains('مستحق لي / التحويلات'));
    expect(source, contains('صفقاتي'));
    expect(source, contains('مدفوعاتي'));
    expect(source, contains('سداد مستحق المنصة'));
  });

  test('claimed payment tasks open the actor-bound review screen', () {
    final source = File(
      'lib/features/support/presentation/support_tasks_screen.dart',
    ).readAsStringSync();

    expect(source, contains("case 'payment_review':"));
    expect(source, contains('_paymentReviewDialog(task)'));
    expect(source, contains('builder: (_) => SupportPaymentReviewScreen('));
    expect(source, contains('paymentId: task.sourceId'));
    expect(source, contains('actingAsAgent: widget.actingAsAgent'));
  });

  testWidgets('receipt opens with zoom and correction requires a reason', (tester) async {
    await tester.runAsync(loadUxFixtures);
    final payments = _SupportPaymentRepository();
    final container = uxContainer(
      user: uxUser(roles: const ['support_agent']),
      extra: [financialRepositoryProvider.overrideWithValue(payments)],
    );
    await pumpUx(tester, container, Scaffold(
      body: Builder(
        builder: (context) => TextButton(
          onPressed: () => Navigator.of(context).push<String>(MaterialPageRoute(
            builder: (_) => const SupportPaymentReviewScreen(
              paymentId: 21, actingAsAgent: true,
            ),
          )),
          child: const Text('فتح الاختبار'),
        ),
      ),
    ));
    await tester.tap(find.text('فتح الاختبار'));
    await uxFrames(tester);
    expect(find.textContaining('DUE-TEST'), findsOneWidget);
    final receipt = find.text('عرض الإيصال');
    await tester.ensureVisible(receipt);
    await tester.tap(receipt);
    await uxFrames(tester);
    expect(find.byType(InteractiveViewer), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('receipt-preview-back')));
    await tester.pumpAndSettle();
    expect(find.byType(InteractiveViewer), findsNothing);
    expect(payments.proofLoads, 1);
    await tester.tap(find.text('طلب تصحيح الإيصال'));
    await uxFrames(tester);
    final confirm = find.text('تأكيد');
    await tester.tap(confirm);
    await uxFrames(tester);
    expect(payments.decisions, isEmpty);
    await tester.enterText(find.byType(TextField), 'أرسل صورة أوضح');
    await uxFrames(tester);
    await tester.tap(confirm);
    await uxFrames(tester);
    expect(payments.decisions, [(21, 'correction', 'أرسل صورة أوضح', true)]);
    await closeUx(tester);
  });

  testWidgets(
      'manager finance routes share receivables and preserve deal and receipt filters',
      (tester) async {
    final repository = _ManagerFinanceRepository();
    final container = uxContainer(
      user: uxUser(roles: const ['super_admin']),
      extra: [
        financialRepositoryProvider.overrideWithValue(repository),
        regionRepositoryProvider.overrideWithValue(_FinanceRegions()),
      ],
    );
    await pumpUx(
        tester, container, const GeneralManagerFinanceWorkspaceScreen());

    Future<void> tap(String label) async {
      final sheet = find.byType(BottomSheet);
      final target = sheet.evaluate().isEmpty
          ? find.text(label).first
          : find.descendant(of: sheet, matching: find.text(label)).first;
      await tester.ensureVisible(target);
      await tester.tap(target);
      await tester.pumpAndSettle();
    }

    Future<void> back() async {
      await tester.pageBack();
      await tester.pumpAndSettle();
    }

    expect(find.text('التحويلات للمعلنين'), findsNothing);
    await tap('تفاصيل الملخص');
    expect(find.text('حصة المنصة'), findsOneWidget);
    expect(find.text('إيصالات قيد المراجعة'), findsOneWidget);
    await back();

    await tap('متابعة المستحقات');
    await tap('المستخدمون');
    expect(repository.filters.last.$7, 'user');
    await tap('فيلا تجريبية');
    expect(repository.followUps, [42]);
    await back();
    await back();

    await tap('الصفقات والمعاملات');
    await tap('كل المحافظات');
    await tap('صنعاء');
    await tap('تطبيق الاختيار');
    await tap('كل أنواع العقار');
    await tap('فيلا');
    await tap('إيجار');
    expect(repository.filters.last,
        ('7d', 'rent', null, 7, 'villa', null, null, null));
    await tap('فيلا تجريبية');
    expect(find.text('سعر العرض عند تسجيل الصفقة'), findsOneWidget);
    expect(find.textContaining('أقل من سعر العرض'), findsOneWidget);
    await tap('مستحق المنصة');
    expect(repository.followUps, [42, 42]);
    await back();
    await back();
    await back();

    await tap('المدفوعات الواردة');
    await tap('كل الحالات');
    expect(find.text('دفعة مؤكدة'), findsOneWidget);
    expect(find.text('إيصال يحتاج تصحيح'), findsOneWidget);
    expect(find.text('إيصال مرفوض'), findsOneWidget);
    await tap('إيصال قيد المراجعة');
    expect(repository.filters.last.$6, 'under_review');
    await back();

    await tap('طرق الدفع');
    await tap('جيب');
    final senderPhone = find.text('رقم المرسل مطلوب');
    await tester.ensureVisible(senderPhone);
    expect(senderPhone, findsOneWidget);
    expect(find.text('رقم العملية مطلوب'), findsNothing);
    await back();
    await back();

    await tap('التدقيق المالي');
    await tap('رُفع إثبات دفع');
    expect(find.text('تفاصيل السجل المالي'), findsOneWidget);
    await back();
    await tap('النزاعات');
    await tap('اعتراض مستحق بعد حذف الحساب');
    expect(find.text('فرق في مبلغ المستحق'), findsOneWidget);
    await tap('قرار الاعتراض');
    await tap('تمت المعالجة');
    await tester.enterText(find.widgetWithText(TextFormField, 'نتيجة المراجعة'), 'رُوجع المبلغ وثُبّت القرار');
    await tap('سجّل قرار الاعتراض');
    expect(repository.disputeResolutions, [(19, 'resolved', 'رُوجع المبلغ وثُبّت القرار')]);
    await tap('اعتراض مستحق بعد حذف الحساب');
    expect(find.text('سجّل قرار الاعتراض'), findsNothing);
    await closeUx(tester);
  });
}
