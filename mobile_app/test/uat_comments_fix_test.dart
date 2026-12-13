import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/network/report_receipt.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/community/data/community_repository.dart';
import 'package:real_estate_mobile/features/community/domain/community_models.dart';
import 'package:real_estate_mobile/features/community/presentation/community_dialogs.dart';
import 'package:real_estate_mobile/features/community/presentation/listing_community_screen.dart';
import 'package:real_estate_mobile/features/properties/data/property_repository.dart';
import 'package:real_estate_mobile/features/properties/domain/property_details.dart';
import 'package:real_estate_mobile/features/properties/presentation/property_details_screen.dart';
import 'package:real_estate_mobile/features/properties/presentation/property_location_preview.dart';

class _ReportAuthController extends AuthController {
  @override
  Future<AuthUser?> build() async => AuthUser.fromJson({
    'id': 1,
    'name': 'مستخدم اختبار',
    'account_status': 'active',
    'phone_verified_at': '2026-11-27T00:00:00Z',
  });
}

void main() {
  testWidgets('comment dialog closes without lifecycle exceptions',
      (tester) async {
    String? result;
    await tester.pumpWidget(
      MaterialApp(
        home: Builder(
          builder: (context) => Scaffold(
            body: FilledButton(
              onPressed: () async {
                result = await showCommunityTextDialog(
                  context,
                  title: 'إضافة تعليق',
                  hint: 'التعليق',
                );
              },
              child: const Text('فتح'),
            ),
          ),
        ),
      ),
    );

    await tester.tap(find.text('فتح'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextField), 'تعليق اختبار');
    await tester.tap(find.text('حفظ'));
    await tester.pumpAndSettle();

    expect(result, 'تعليق اختبار');
    expect(tester.takeException(), isNull);
  });

  testWidgets('rating and report dialogs own their controllers safely',
      (tester) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(360, 800);
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    CommunityRatingDialogResult? rating;
    CommunityReportDialogResult? report;

    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          authControllerProvider.overrideWith(_ReportAuthController.new),
        ],
        child: MaterialApp(
          home: Consumer(
            builder: (context, ref, _) {
              ref.watch(authControllerProvider);
              return Scaffold(
                body: Column(
                  children: [
                    FilledButton(
                      onPressed: () async {
                        rating = await showAdvertiserRatingDialog(
                          context,
                          initialRating: 4,
                          initialComment: 'جيد',
                        );
                      },
                      child: const Text('تقييم'),
                    ),
                    FilledButton(
                      onPressed: () async {
                        report = await showCommunityReportDialog(
                          context,
                          ref: ref,
                          label: 'الإعلان',
                        );
                      },
                      child: const Text('بلاغ'),
                    ),
                  ],
                ),
              );
            },
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();

    await tester.tap(find.text('تقييم'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('حفظ'));
    await tester.pumpAndSettle();
    expect(rating?.rating, 4);
    expect(rating?.comment, 'جيد');
    expect(tester.takeException(), isNull);

    await tester.tap(find.text('بلاغ'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextField), 'تفاصيل بلاغ اختبار');
    await tester.tap(find.text('إرسال البلاغ'));
    await tester.pumpAndSettle();
    expect(report?.reason, 'misleading');
    expect(report?.details, 'تفاصيل بلاغ اختبار');
    expect(tester.takeException(), isNull);
  });

  testWidgets('property details refreshes comment count after community return',
      (tester) async {
    final propertyRepository = _FakePropertyRepository();
    final communityRepository = _FakeCommunityRepository();

    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          propertyRepositoryProvider.overrideWithValue(propertyRepository),
          communityRepositoryProvider.overrideWithValue(communityRepository),
          propertyMapPreviewBuilderProvider.overrideWithValue((context, lat, lon) => const SizedBox()),
        ],
        child: const MaterialApp(
          home: PropertyDetailsScreen(propertyId: 77),
        ),
      ),
    );
    await tester.pumpAndSettle();

    final communityButton = find.text('التعليقات والتقييمات');
    final trustDetails = find.byKey(const ValueKey('property-advertiser-feedback'));
    await tester.scrollUntilVisible(trustDetails, 300, scrollable: find.byType(Scrollable).first);
    await Scrollable.ensureVisible(tester.element(trustDetails), alignment: .5);
    await tester.pumpAndSettle();
    await tester.tap(trustDetails);
    await tester.pumpAndSettle();
    await tester.scrollUntilVisible(communityButton, 300, scrollable: find.byType(Scrollable).first);
    await tester.pumpAndSettle();
    expect(find.text('0 تعليق ظاهر'), findsOneWidget);
    await tester.tap(communityButton);
    await tester.pumpAndSettle();
    expect(find.text('التعليقات (3)'), findsOneWidget);

    await tester.pageBack();
    await tester.pumpAndSettle();

    expect(propertyRepository.detailsCalls, greaterThanOrEqualTo(2));
    await tester.scrollUntilVisible(trustDetails, -300, scrollable: find.byType(Scrollable).first);
    await Scrollable.ensureVisible(tester.element(trustDetails), alignment: .5);
    await tester.pumpAndSettle();
    if (communityButton.evaluate().isEmpty) {
      await tester.tap(trustDetails);
      await tester.pumpAndSettle();
    }
    await tester.scrollUntilVisible(communityButton, 300, scrollable: find.byType(Scrollable).first);
    await tester.pumpAndSettle();
    expect(find.text('3 تعليق ظاهر'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('community reports an individual comment or the advertiser in context',
      (tester) async {
    final repository = _FakeCommunityRepository();
    await tester.pumpWidget(ProviderScope(
      overrides: [
        authControllerProvider.overrideWith(_ReportAuthController.new),
        communityRepositoryProvider.overrideWithValue(repository),
      ],
      child: const MaterialApp(home: ListingCommunityScreen(
        propertyId: 77, advertiserId: 9, advertiserName: 'معلن اختبار',
      )),
    ));
    await tester.pumpAndSettle();
    expect(find.text('بلاغ عن الإعلان'), findsNothing);

    Finder optionsFor(String body) => find.descendant(
      of: find.ancestor(of: find.text(body), matching: find.byType(Card)),
      matching: find.byTooltip('خيارات التعليق'),
    );
    expect(optionsFor('تعليق 1'), findsNothing);
    final otherComment = optionsFor('تعليق 2');
    await tester.ensureVisible(otherComment);
    await tester.tap(otherComment);
    await tester.pumpAndSettle();
    await tester.tap(find.text('الإبلاغ عن التعليق'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextField), 'تفاصيل بلاغ التعليق');
    await tester.tap(find.text('إرسال البلاغ'));
    await tester.pumpAndSettle();
    expect(repository.reports.single, ('comment', 2, null));

    final advertiser = find.text('بلاغ عن المعلن');
    await Scrollable.ensureVisible(tester.element(advertiser), alignment: .5);
    await tester.pumpAndSettle();
    await tester.tap(advertiser.hitTestable());
    await tester.pumpAndSettle();
    expect(find.descendant(of: find.byType(AlertDialog), matching: advertiser),
        findsOneWidget);
    await tester.enterText(find.byType(TextField), 'تفاصيل بلاغ بحق المعلن');
    await tester.tap(find.text('إرسال البلاغ'));
    await tester.pumpAndSettle();
    expect(repository.reports, hasLength(2));
    expect(repository.reports.last, ('advertiser', 9, 77));
    expect(tester.takeException(), isNull);
  });
}

class _FakePropertyRepository extends PropertyRepository {
  _FakePropertyRepository() : super(Dio(), AuthRepository(Dio()));

  int detailsCalls = 0;

  @override
  Future<PropertyDetails> details(int propertyId) async {
    detailsCalls++;
    return PropertyDetails(
      id: propertyId,
      title: 'عقار اختبار',
      purpose: 'sale',
      type: 'house',
      price: 100000,
      currency: 'YER',
      latitude: 15.3,
      longitude: 44.2,
      images: const [],
      status: 'published',
      isOwner: true,
      commentsCount: detailsCalls == 1 ? 0 : 3,
      advertiser: const AdvertiserCommunitySummary(
        id: 9,
        name: 'معلن اختبار',
        ratingAverage: 4.0,
        ratingCount: 1,
      ),
    );
  }
}

class _FakeCommunityRepository extends CommunityRepository {
  _FakeCommunityRepository() : super(Dio(), AuthRepository(Dio()));

  final reports = <(String, int, int?)>[];

  @override
  Future<List<ListingCommentItem>> comments(int propertyId) async {
    return List.generate(
      3,
      (index) => ListingCommentItem(
        id: index + 1,
        propertyId: propertyId,
        authorName: 'مستخدم ${index + 1}',
        body: 'تعليق ${index + 1}',
        status: 'visible',
        isOwner: index == 0,
      ),
    );
  }

  @override
  Future<AdvertiserRatingSummary> ratingSummary(int advertiserId) async {
    return AdvertiserRatingSummary(
      advertiserId: advertiserId,
      advertiserName: 'معلن اختبار',
      average: 4,
      count: 1,
      distribution: const {4: 1},
    );
  }

  @override
  Future<ReportReceipt> report({
    required String targetType,
    required int targetId,
    required String reason,
    required String details,
    String? attachment,
    int? propertyId,
    int? conversationId,
  }) async {
    reports.add((targetType, targetId, propertyId));
    return const ReportReceipt();
  }
}
