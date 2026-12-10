import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/network/api_client.dart';
import 'package:real_estate_mobile/core/widgets/property_card_gallery.dart';
import 'package:real_estate_mobile/features/properties/domain/property_details.dart';
import 'package:real_estate_mobile/features/properties/presentation/my_listings_screen.dart';
import 'package:real_estate_mobile/features/properties/presentation/property_summary_card.dart';

import 'support/owner_ux_fixtures.dart';
import 'support/my_listings_fixtures.dart';

const _origin = 'https://real-estate-uat-api-frankfurt.onrender.com';
const _foreignOrigin = 'https://foreign-image.example';

PropertyDetails _listing({int images = 1, String origin = _origin, String status = 'pending',
    String? reviewStatus, String? reviewReason, bool canSubmit = false, bool canEdit = false,
    bool adaptiveVariants = false}) =>
    PropertyDetails.fromJson({
      'id': 97, 'title': 'إعلان اختبار الصورة الخاصة', 'type': 'apartment',
      'purpose': 'rent', 'status': status,
      'review_status': reviewStatus ?? (status == 'published' ? 'approved' : 'submitted'),
      'last_review_reason': reviewReason, 'can_submit': canSubmit, 'can_edit': canEdit, 'can_delete': canEdit,
      'price': 50000, 'monthly_rent': 50000, 'currency': 'YER', 'address': 'عنوان اختبار',
      'bedrooms': 3, 'bathrooms': 2,
      'images': [for (var index = 0; index < images; index++) {
        'id': 801 + index, 'url': '$origin/api/property-media/${801 + index}',
        'is_primary': index == 0, 'sort_order': index,
        if (adaptiveVariants) 'variants': {
          for (final variant in ['card', 'detail', 'gallery', 'zoom'])
            variant: '$origin/api/property-media/${801 + index}?variant=$variant',
        },
      }],
    });

Dio _images(List<RequestOptions> calls, {required bool private}) {
  final dio = Dio(BaseOptions(baseUrl: '$_origin/api'));
  dio.interceptors.add(InterceptorsWrapper(onRequest: (request, handler) {
    calls.add(request);
    if (private && request.headers['Authorization'] != 'Bearer synthetic-ux-only') {
      handler.reject(DioException.badResponse(statusCode: 404, requestOptions: request,
        response: Response(requestOptions: request, statusCode: 404)));
      return;
    }
    handler.resolve(Response<List<int>>(requestOptions: request, statusCode: 200, data: uxImage,
      headers: Headers.fromMap({'content-type': ['image/png'],
        'cache-control': [private ? 'private, no-store' : 'public, max-age=86400']})));
  }));
  addTearDown(() => dio.close(force: true));
  return dio;
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUpAll(loadUxFixtures);

  for (final count in [1, 2]) {
    testWidgets('own pending card authenticates every visible photo ($count images)', (tester) async {
      final calls = <RequestOptions>[];
      final dio = _images(calls, private: true);
      final scope = uxContainer(user: uxUser(type: 'broker'), extra: [
        dioProvider.overrideWithValue(dio),
        myListingsPagesProvider.overrideWith((ref) => fixedMyListings([_listing(images: count)])),
      ]);
      await pumpUx(tester, scope, const MyListingsScreen());
      expect(calls, isNotEmpty);
      expect(calls.map((request) => request.uri.path), contains('/api/property-media/801'));
      if (count == 2) {
        final gallery = find.byKey(const ValueKey('property-card-gallery'));
        tester.widget<PageView>(gallery).controller!.jumpToPage(1);
        await uxFrames(tester);
        expect(calls.map((request) => request.uri.path), contains('/api/property-media/802'));
      }
      for (final request in calls) {
        expect(request.uri.origin, _origin);
        expect(request.headers['Authorization'], 'Bearer synthetic-ux-only');
      }
      expect(find.descendant(of: find.byType(PropertyCardGallery), matching: find.byType(Image)), findsWidgets);
      expect(find.text('إعادة تحميل الصورة'), findsNothing);
      expect(tester.takeException(), isNull);
      await closeUx(tester);
    });
  }

  for (final status in ['pending', 'published']) {
    for (final count in [1, 3]) {
      testWidgets('own $status card counts physical photos with adaptive variants ($count images)', (tester) async {
        final calls = <RequestOptions>[];
        final private = status != 'published';
        final dio = _images(calls, private: private);
        final scope = uxContainer(user: uxUser(type: 'broker'), extra: [
          dioProvider.overrideWithValue(dio),
          myListingsPagesProvider.overrideWith((ref) => fixedMyListings([
            _listing(images: count, status: status, adaptiveVariants: true),
          ])),
        ]);
        await pumpUx(tester, scope, const MyListingsScreen());
        final gallery = find.byKey(const ValueKey('property-card-gallery'));
        if (count == 1) {
          expect(gallery, findsNothing);
        } else {
          final pages = tester.widget<PageView>(gallery);
          expect(pages.childrenDelegate.estimatedChildCount, count);
          pages.controller!.jumpToPage(count - 1);
          await uxFrames(tester);
          expect(find.byKey(const ValueKey('photo-dot-3')), findsNothing);
          expect(calls.map((request) => request.uri.path), contains('/api/property-media/803'));
        }
        expect(calls, isNotEmpty);
        expect(calls.every((request) => request.uri.queryParameters['variant'] != 'gallery'), isTrue);
        for (final request in calls) {
          expect(request.headers.containsKey('Authorization'), private);
        }
        expect(tester.takeException(), isNull);
        await closeUx(tester);
      });
    }
  }

  testWidgets('published marketplace cards remain unauthenticated', (tester) async {
    final calls = <RequestOptions>[];
    final dio = _images(calls, private: false);
    final scope = uxContainer(user: uxUser(type: 'broker'), extra: [dioProvider.overrideWithValue(dio)]);
    await pumpUx(tester, scope, Scaffold(body: PropertySummaryCard(
      property: _listing(status: 'published').toSummary(), compact: true, onTap: () {})));
    expect(calls, isNotEmpty);
    for (final request in calls) {
      expect(request.headers.containsKey('Authorization'), isFalse);
    }
    expect(find.descendant(of: find.byType(PropertyCardGallery), matching: find.byType(Image)), findsWidgets);
    expect(tester.takeException(), isNull);
    await closeUx(tester);
  });

  testWidgets('private card refuses a foreign media origin before sending credentials', (tester) async {
    final calls = <RequestOptions>[];
    final dio = _images(calls, private: true);
    final scope = uxContainer(user: uxUser(type: 'broker'), extra: [
      dioProvider.overrideWithValue(dio),
      myListingsPagesProvider.overrideWith((ref) => fixedMyListings([_listing(origin: _foreignOrigin)])),
    ]);
    await pumpUx(tester, scope, const MyListingsScreen());
    expect(calls, isEmpty);
    expect(find.text('إعادة تحميل الصورة'), findsOneWidget);
    expect(tester.takeException(), isNull);
    await closeUx(tester);
  });

  testWidgets('correctable rejection opens only edit and delete, with explicit delete cancellation', (tester) async {
    const reason = 'صحح بيانات الإعلان التجريبي قبل إعادة الإرسال.';
    final listing = _listing(images: 0, status: 'draft', canSubmit: true,
      canEdit: true, reviewStatus: 'returned_for_correction', reviewReason: reason);
    final scope = uxContainer(user: uxUser(type: 'broker'), extra: [
      myListingsPagesProvider.overrideWith((ref) => fixedMyListings([listing])),
    ]);
    await pumpUx(tester, scope, const MyListingsScreen());
    expect(find.text(listing.title).hitTestable(), findsOneWidget);
    expect(find.text('سبب الرفض: $reason').hitTestable(), findsOneWidget);
    expect(find.text('تعديل الإعلان'), findsNothing);
    expect(find.text('إعادة الإرسال'), findsNothing);
    await tester.tap(find.byTooltip('خيارات البطاقة'));
    await uxFrames(tester);
    expect(find.text('إعادة الإرسال'), findsNothing);
    expect(find.text('تعديل').hitTestable(), findsOneWidget);
    expect(find.text('حذف').hitTestable(), findsOneWidget);
    expect(find.text('عرض'), findsNothing);
    await tester.tap(find.text('حذف'));
    await uxFrames(tester);
    expect(find.text('حذف الإعلان؟'), findsOneWidget);
    await tester.tap(find.text('إلغاء'));
    await uxFrames(tester);
    expect(tester.takeException(), isNull);
    await closeUx(tester);
  });

  testWidgets('returned owner card withholds submission without backend permission', (tester) async {
    final scope = uxContainer(user: uxUser(type: 'broker'), extra: [
      myListingsPagesProvider.overrideWith((ref) => fixedMyListings([
        _listing(images: 0, status: 'draft', reviewStatus: 'returned_for_correction',
          canEdit: true, canSubmit: false),
      ])),
    ]);
    await pumpUx(tester, scope, const MyListingsScreen());
    expect(find.text('تعديل الإعلان'), findsNothing);
    await tester.tap(find.byTooltip('خيارات البطاقة'));
    await uxFrames(tester);
    expect(find.text('نشر الإعلان'), findsNothing);
    expect(find.text('إعادة الإرسال'), findsNothing);
    expect(find.text('عرض'), findsNothing);
    expect(find.text('حذف').hitTestable(), findsOneWidget);
    expect(tester.takeException(), isNull);
    await closeUx(tester);
  });

  for (final reviewStatus in ['submitted', 'under_review']) {
    testWidgets('$reviewStatus card remains noneditable while pending review', (tester) async {
      final scope = uxContainer(user: uxUser(type: 'broker'), extra: [
        myListingsPagesProvider.overrideWith((ref) => fixedMyListings([
          _listing(images: 0, reviewStatus: reviewStatus, canSubmit: false, canEdit: false),
        ])),
      ]);
      await pumpUx(tester, scope, const MyListingsScreen());
      expect(find.text('إعلان اختبار الصورة الخاصة').hitTestable(), findsOneWidget);
      for (final label in ['نشر الإعلان', 'إعادة الإرسال', 'تعديل الإعلان', 'تعديل', 'حذف', 'عرض']) {
        expect(find.text(label), findsNothing);
      }
      expect(find.byTooltip('خيارات البطاقة'), findsNothing);
      expect(tester.takeException(), isNull);
      await closeUx(tester);
    });
  }
}
