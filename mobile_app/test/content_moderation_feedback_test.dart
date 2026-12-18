import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/local/stage6_secure_session_store.dart';
import 'package:real_estate_mobile/core/network/api_error_message.dart';
import 'package:real_estate_mobile/core/network/content_moderation_response.dart';
import 'package:real_estate_mobile/core/offline/offline_store.dart';
import 'package:real_estate_mobile/core/theme/app_theme.dart';
import 'package:real_estate_mobile/core/widgets/content_moderation_notice.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/community/presentation/community_dialogs.dart';
import 'package:real_estate_mobile/features/developments/presentation/development_admin_screen.dart';
import 'package:real_estate_mobile/features/messages/data/message_outbox.dart';
import 'package:real_estate_mobile/features/properties/domain/listing_account_draft.dart';
import 'package:real_estate_mobile/features/properties/domain/property_details.dart';
import 'package:real_estate_mobile/features/properties/presentation/listing_editor_screen.dart';
import 'support/content_moderation_fixtures.dart';
import 'support/owner_ux_fixtures.dart' show loadUxFixtures, closeUx;
import 'support/wave6_fakes.dart';
import 'wave6_product_ui_test.dart' show editorSnapshot, finishWave6, pumpWave6;

const _heldMessage =
    'أُرسل النص للمراجعة. لم يُحفظ المحتوى أو يُنشر؛ أعد المحاولة بعد الموافقة.';
DioException _failure(String code,
    {int status = 422, String? message, Map<String, Object?>? errors}) {
  final options = RequestOptions(path: '/synthetic/content');
  final response = Response(requestOptions: options, statusCode: status, data: {
    'code': code,
    'message': message ??
        (status == 202 ? _heldMessage : 'عدّل النص المحدد ثم حاول مرة أخرى.'),
    if (errors != null) 'errors': errors,
    'moderation': {
      'action': status == 202 ? 'review' : 'block',
      'event_id': status == 202 ? 11 : null
    },
  });
  return status == 202
      ? ContentModerationReviewException(response)
      : DioException(
          requestOptions: options,
          response: response,
          type: DioExceptionType.badResponse);
}

Future<void> _tap(WidgetTester tester, Finder finder) async {
  await tester.ensureVisible(finder);
  await tester.pumpAndSettle();
  await tester.tap(finder);
  await tester.pumpAndSettle();
}

class _ModeratedProperties extends Wave6Properties {
  _ModeratedProperties(this.failure);
  final Object failure;
  final inputs = <Map<String, dynamic>>[];
  @override
  Future<PropertyDetails> createListing(PropertyListingInput input,
      {List<String> imagePaths = const [],
      bool submitForReview = false,
      List<String> proofPaths = const [],
      String? ownerIdFrontPath,
      String? ownerIdBackPath,
      String? ownerSelfiePath,
      String? ownershipProofPath,
      String? editorDraftKey,
      int? editorDraftRevision}) async {
    inputs.add(input.toMap());
    expect(editorDraftKey, isNotNull);
    expect(editorDraftRevision, greaterThan(0));
    throw failure;
  }
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUpAll(loadUxFixtures);
  const channel = MethodChannel('real_estate/media');
  final messenger =
      TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
  setUp(() => messenger.setMockMethodCallHandler(channel, (call) async {
        if (call.method == 'labelListingPhoto') return {'building': .95};
        if (call.method == 'clearTemporaryFiles') return null;
        throw MissingPluginException(call.method);
      }));
  tearDown(() => messenger.setMockMethodCallHandler(channel, null));

  test('202 public review becomes a domain failure before any success parser',
      () async {
    final notices = <ContentModerationReviewNotice>[];
    final dio = Dio(BaseOptions(baseUrl: 'https://synthetic.example'));
    addTearDown(() => dio.close(force: true));
    dio.httpClientAdapter = CmsAdapter((_) => const CmsReply({
          'code': 'content_moderation_review_required',
          'message': _heldMessage,
          'moderation': {'event_id': 11, 'action': 'review'}
        }, status: 202));
    dio.interceptors.add(ContentModerationInterceptor(
        onMasked: (_) => fail('Must not mask a review'),
        onReview: notices.add));
    var saved = false;
    try {
      await dio.post('/properties', data: {'title': 'synthetic original'});
      saved = true;
    } catch (error) {
      expect(error, isA<ContentModerationReviewException>());
      expect(friendlyApiError(error), _heldMessage);
    }
    expect(saved, isFalse);
    expect(notices.single.eventId, 11);
  });
  test(
      'unrelated accepted response and allow responses preserve the original contract',
      () async {
    final h = CmsHarness(
        reply: (_) => const CmsReply({
              'data': {'id': 50},
              'moderation': {'action': 'allow'}
            }, status: 202));
    h.dio.interceptors.add(ContentModerationInterceptor(
        onMasked: (_) => fail('allow is quiet'),
        onReview: (_) => fail('unrelated 202 is not held')));
    final response = await h.dio.post('/synthetic');
    expect(response.statusCode, 202);
    expect(response.data['data']['id'], 50);
  });
  test(
      'hide receipt contains no submitted or masked fields and uses the server result',
      () async {
    final notices = <ContentModerationNotice>[];
    final h = CmsHarness(
        reply: (_) => const CmsReply({
              'data': {'id': 1, 'body': 'نص ***'},
              'moderation': {
                'action': 'hide',
                'masked_fields': ['body'],
                'receipts': [
                  {'body': 'MUST_NOT_RETAIN'}
                ]
              }
            }));
    h.dio.interceptors.add(ContentModerationInterceptor(onMasked: notices.add));
    final response =
        await h.dio.post('/synthetic', data: {'body': 'ORIGINAL_PRIVATE_TEXT'});
    expect(response.data['data']['body'], 'نص ***');
    expect(notices, hasLength(1));
    expect(notices.single.message,
        'قُبل النص مع إخفاء بعض العبارات وفق سياسة المحتوى.');
    await h.dio.get('/synthetic');
    expect(notices, hasLength(1));
  });
  for (final action in ['hide', 'review']) {
    test('late $action response cannot notify a replacement session', () async {
      final response = Completer<CmsReply>(), started = Completer<void>();
      final h = CmsHarness(reply: (_) {
        started.complete();
        return response.future;
      });
      h.dio.interceptors.add(ContentModerationInterceptor(
          onMasked: (_) => fail('stale mask'),
          onReview: (_) => fail('stale review')));
      final future = h.dio.post('/synthetic');
      final result = action == 'review'
          ? expectLater(
              future, throwsA(isA<ContentModerationReviewException>()))
          : future;
      await started.future;
      Stage6SecureSessionStore.instance.beginSessionChange();
      response.complete(CmsReply({
        'if_unused': 1,
        if (action == 'review') 'code': 'content_moderation_review_required',
        'moderation': {'event_id': 11, 'action': action}
      }, status: action == 'review' ? 202 : 200));
      await result;
    });
  }
  test(
      'only recognized moderation errors use safe Arabic fallback or server message',
      () {
    expect(
        friendlyApiError(_failure('content_moderation_private_review_required',
            message: 'English technical message')),
        contains('لم تُرسل الرسالة'));
    expect(friendlyApiError(_failure('content_moderation_blocked')),
        'عدّل النص المحدد ثم حاول مرة أخرى.');
    expect(contentModerationFailureMessage(_failure('unrelated_code')), isNull);
  });
  test('a scoped 403 retains only the authenticated owner decision receipt', () async {
    final receipts = <AccountRestrictionNotice>[];
    final h = CmsHarness(reply: (_) => const CmsReply({
      'code': 'ACCOUNT_MODERATED', 'scope': 'messaging', 'notice_id': 25,
      'reason': 'PRIVATE_REASON',
    }, status: 403));
    h.dio.interceptors.add(ContentModerationInterceptor(onMasked: (_) {}, onRestricted: receipts.add));
    await expectLater(h.dio.post('/messages/threads/8/messages',
        options: Options(headers: {'Authorization': 'Bearer synthetic'})), throwsA(isA<DioException>()));
    expect(receipts.single.noticeId, 25);
    expect(receipts.single.message, contains('إرسال الرسائل'));
    expect(receipts.single.message, isNot(contains('PRIVATE_REASON')));
    await expectLater(h.dio.post('/messages/threads/8/messages'), throwsA(isA<DioException>()));
    expect(receipts, hasLength(1));
  });

  test('a delayed restriction cannot give the replacement account an appeal link', () async {
    final response = Completer<CmsReply>();
    final started = Completer<void>();
    final h = CmsHarness(reply: (_) {
      started.complete();
      return response.future;
    });
    h.dio.interceptors.add(ContentModerationInterceptor(
      onMasked: (_) {}, onRestricted: (_) => fail('stale restriction'),
    ));
    final result = expectLater(h.dio.post('/properties',
        options: Options(headers: {'Authorization': 'Bearer synthetic'})), throwsA(isA<DioException>()));
    await started.future;
    Stage6SecureSessionStore.instance.beginSessionChange();
    response.complete(const CmsReply({
      'code': 'ACCOUNT_MODERATED', 'scope': 'publication', 'notice_id': 26,
    }, status: 403));
    await result;
  });

  testWidgets('scope notice opens the existing decision without changing the input field', (tester) async {
    final h = CmsHarness();
    final controller = TextEditingController(text: 'تعليق اصطناعي محفوظ');
    addTearDown(controller.dispose);
    await h.container.read(authControllerProvider.future);
    final opened = <int>[];
    await tester.pumpWidget(UncontrolledProviderScope(
      container: h.container,
      child: MaterialApp(
        scaffoldMessengerKey: h.container.read(contentModerationMessengerKeyProvider),
        builder: (_, child) => ContentModerationNoticeHost(
          openRestriction: opened.add,
          child: Directionality(textDirection: TextDirection.rtl, child: child!),
        ),
        home: Scaffold(body: TextField(controller: controller)),
      ),
    ));
    await tester.pumpAndSettle();
    h.container.read(accountRestrictionNoticeProvider.notifier).state = AccountRestrictionNotice(
      noticeId: 32, scope: 'comments', sessionEpoch: Stage6SecureSessionStore.instance.sessionEpoch,
    );
    await tester.pumpAndSettle();
    expect(find.textContaining('التعليقات والتقييمات'), findsOneWidget);
    await _tap(tester, find.text('عرض القرار'));
    expect(opened, [32]);
    expect(controller.text, 'تعليق اصطناعي محفوظ');
    await closeUx(tester);
  });
  for (final status in [202, 422]) {
    for (final rating in [false, true]) {
      testWidgets(
          '${rating ? 'rating' : 'comment'} keeps ${rating ? 'stars and comment' : 'text'} after $status until explicit successful retry',
          (tester) async {
        var calls = 0;
        Object? result;
        final values = <Object>[];
        final h = CmsHarness();
        Future<void> submit(Object value) async {
          calls++;
          values.add(value);
          if (calls == 1) {
            throw _failure(
                status == 202
                    ? 'content_moderation_review_required'
                    : 'content_moderation_blocked',
                status: status);
          }
        }

        await h.pump(
            tester,
            Consumer(
                builder: (context, ref, _) => Scaffold(
                    body: TextButton(
                        onPressed: () async {
                          result = rating
                              ? await showAdvertiserRatingDialog(context,
                                  ref: ref,
                                  initialRating: 0,
                                  useStars: true,
                                  onSubmit: submit)
                              : await showCommunityTextDialog(context,
                                  ref: ref,
                                  title: 'تعليق عام',
                                  hint: 'اكتب تعليقك',
                                  onSubmit: submit);
                        },
                        child: const Text('افتح المحرر')))));
        await _tap(tester, find.text('افتح المحرر'));
        if (rating) await _tap(tester, find.byTooltip('4 نجوم'));
        await tester.enterText(find.byType(TextField), 'نص اصطناعي محفوظ');
        await _tap(tester, find.text('حفظ'));
        expect(result, isNull);
        expect(find.byType(AlertDialog), findsOneWidget);
        expect(
            tester.widget<TextField>(find.byType(TextField)).controller!.text,
            'نص اصطناعي محفوظ');
        if (rating) expect(find.byIcon(Icons.star), findsNWidgets(4));
        expect(
            find.textContaining(
                status == 202 ? 'أُرسل النص للمراجعة' : 'عدّل النص المحدد'),
            findsOneWidget);
        await _tap(tester, find.text('حفظ'));
        expect(find.byType(AlertDialog), findsNothing);
        expect(calls, 2);
        expect(result, isNotNull);
        if (rating) {
          final value = result! as CommunityRatingDialogResult;
          expect(value.rating, 4);
          expect(value.comment, 'نص اصطناعي محفوظ');
        } else {
          expect(values, ['نص اصطناعي محفوظ', 'نص اصطناعي محفوظ']);
        }
        await closeUx(tester);
      });
    }
  }
  testWidgets(
      'late comment acknowledgement cannot close a replacement-account dialog',
      (tester) async {
    final pending = Completer<void>();
    final h = CmsHarness();
    String? result;
    await h.pump(
        tester,
        Consumer(
            builder: (context, ref, _) => Scaffold(
                body: TextButton(
                    onPressed: () async {
                      result = await showCommunityTextDialog(context,
                          ref: ref,
                          title: 'تعليق',
                          hint: 'نص',
                          initial: 'مدخلات الحساب الأول',
                          onSubmit: (_) => pending.future);
                    },
                    child: const Text('افتح')))));
    await _tap(tester, find.text('افتح'));
    await tester.tap(find.text('حفظ'));
    await tester.pump();
    Stage6SecureSessionStore.instance.beginSessionChange();
    h.auth.change(cmsUser(id: 99));
    await tester.pumpAndSettle();
    expect(find.text('مدخلات الحساب الأول'), findsNothing);
    pending.complete();
    await tester.pumpAndSettle();
    expect(find.text('تغيّر الحساب'), findsOneWidget);
    await _tap(tester, find.text('إغلاق'));
    expect(result, isNull);
    await closeUx(tester);
  });
  for (final status in [202, 422]) {
    testWidgets(
        'real listing editor retains text, image file, order and shared draft after moderation $status',
        (tester) async {
      final directory = Directory.systemTemp.createTempSync('cms-listing-');
      addTearDown(() => directory.deleteSync(recursive: true));
      final photo = File('${directory.path}/image.png')
        ..writeAsBytesSync(base64Decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
      final key = newListingDraftKey();
      final recovery = Wave6Recovery({
        ...editorSnapshot(),
        'step': 3,
        'image_paths': [photo.path],
        'image_tokens': {photo.path: key},
        'image_order': [key],
        'media_version': 1
      });
      final properties = _ModeratedProperties(_failure(
          status == 202
              ? 'content_moderation_review_required'
              : 'content_moderation_blocked',
          status: status,
          errors: status == 422
              ? {
                  'title': ['يرجى تعديل النص المحدد.']
                }
              : null));
      final drafts = Wave6Drafts();
      await pumpWave6(tester, const ListingEditorScreen(),
          properties: properties, recovery: recovery, drafts: drafts);
      await _tap(tester, find.byTooltip('خيارات المسودة'));
      await _tap(tester, find.text('حفظ مسودة'));
      expect(properties.inputs, hasLength(1));
      expect(find.byType(ListingEditorScreen), findsOneWidget);
      expect((recovery.snapshot!['fields'] as Map)['title'], 'عقار للاختبار');
      expect(properties.inputs.single['title'], 'عقار للاختبار');
      expect(recovery.snapshot!['image_paths'], [photo.path]);
      expect(recovery.snapshot!['image_order'], [key]);
      expect(photo.existsSync(), isTrue);
      expect(drafts.drafts.values.single.images.keys, [key]);
      expect(find.textContaining('تم حفظ الإعلان كمسودة.'), findsNothing);
      if (status == 202) expect(find.text(_heldMessage), findsOneWidget);
      if (status == 422) {
        expect(find.byKey(const ValueKey('listing-server-error-title')),
            findsOneWidget);
      }
      await finishWave6(tester);
    });
  }
  test(
      'private 422 review keeps account outbox body but never auto-retries or claims delivery',
      () async {
    final directory = await Directory.systemTemp.createTemp('cms-outbox-');
    final store = OfflineStore(
        directory: () async => directory,
        seal: (s) async => base64Encode(utf8.encode(s)),
        open: (s) async => utf8.decode(base64Decode(s)));
    var online = false, calls = 0;
    final box = MessageOutbox(
        actor: 80,
        store: store,
        current: () => true,
        connected: () => online,
        resolveThread: (_, id) async => id,
        sendMessage: (_, body, key, propertyId) async {
          calls++;
          throw _failure('content_moderation_private_review_required',
              message:
                  'لم تُرسل الرسالة. عدّل النص أو استخدم البلاغ الصريح القائم.');
        });
    addTearDown(() async {
      box.dispose();
      await store.idle;
      await directory.delete(recursive: true);
    });
    await box.enqueue('thread', 8, 'نص خاص اصطناعي يحتفظ به المرسل');
    online = true;
    await box.flush();
    await box.flush();
    expect(calls, 1);
    expect(box.state.single.status, 'failed');
    expect(box.state.single.body, 'نص خاص اصطناعي يحتفظ به المرسل');
    expect(box.state.single.error, startsWith('لم تُرسل الرسالة.'));
  });
  testWidgets(
      'owner review receipt opens live status without publishing or clearing current input',
      (tester) async {
    var reads = 0;
    final h = CmsHarness(reply: (r) {
      expect(r.path, '/content-moderation/submissions/11');
      reads++;
      return CmsReply({
        'data': {
          'id': 11,
          'surface': 'comment',
          'status': reads == 1 ? 'pending' : 'approved',
          'can_retry': reads != 1,
          'message': reads == 1
              ? 'النص بانتظار المراجعة.'
              : 'يمكن إعادة إرسال النص نفسه.'
        }
      });
    });
    await h.container.read(authControllerProvider.future);
    final controller = TextEditingController(text: 'مدخلات بقيت في الصفحة');
    addTearDown(controller.dispose);
    await tester.pumpWidget(UncontrolledProviderScope(
        container: h.container,
        child: MaterialApp(
            theme: AppTheme.light,
            scaffoldMessengerKey:
                h.container.read(contentModerationMessengerKeyProvider),
            builder: (_, child) => ContentModerationNoticeHost(
                child: Directionality(
                    textDirection: TextDirection.rtl, child: child!)),
            home: Scaffold(body: TextField(controller: controller)))));
    await tester.pumpAndSettle();
    h.container.read(contentModerationReviewNoticeProvider.notifier).state =
        ContentModerationReviewNotice(
            eventId: 11,
            sessionEpoch: Stage6SecureSessionStore.instance.sessionEpoch);
    await tester.pumpAndSettle();
    await _tap(tester, find.text('حالة المراجعة'));
    expect(find.text('النص بانتظار المراجعة.'), findsOneWidget);
    await _tap(tester, find.text('تحديث الحالة'));
    expect(find.text('يمكن إعادة إرسال النص نفسه.'), findsOneWidget);
    expect(find.textContaining('لا تُنشر البيانات تلقائيًا'), findsOneWidget);
    expect(controller.text, 'مدخلات بقيت في الصفحة');
    expect(h.adapter.requests.every((r) => r.method == 'GET'), isTrue);
    Stage6SecureSessionStore.instance.beginSessionChange();
    h.auth.change(cmsUser(id: 81));
    await tester.pumpAndSettle();
    expect(find.text('يمكن إعادة إرسال النص نفسه.'), findsNothing);
    expect(find.text('تغيّر الحساب'), findsOneWidget);
    await closeUx(tester);
  });
  for (final scale in [1.0, 2.4]) {
    testWidgets(
        'developer public-text form preserves name and slug on 202 at scale $scale',
        (tester) async {
      // Use the existing role permission; moderation access does not grant development access.
      final h = CmsHarness(
          auth: CmsAuth(cmsUser(
              moderate: false,
              manage: false,
              extraPermissions: ['developments.manage'])),
          reply: (r) {
            if (r.method == 'POST') {
              return const CmsReply({
                'code': 'content_moderation_review_required',
                'message': _heldMessage,
                'moderation': {'event_id': 11}
              }, status: 202);
            }
            return const CmsReply({'data': []});
          });
      h.dio.interceptors.add(ContentModerationInterceptor(onMasked: (_) {}));
      await h.pump(tester, const DevelopmentAdminScreen(),
          scale: scale, size: const Size(320, 840));
      await tester.pumpAndSettle();
      await _tap(tester, find.text('إضافة'));
      await _tap(tester, find.text('إضافة مطور'));
      final name = find.byKey(const ValueKey('development-field-name')),
          slug = find.byKey(const ValueKey('development-field-slug'));
      await tester.enterText(name, 'شركة اصطناعية');
      await tester.enterText(slug, 'synthetic-company');
      await _tap(tester, find.text('حفظ'));
      expect(find.byType(AlertDialog), findsOneWidget);
      expect(tester.widget<TextField>(name).controller!.text, 'شركة اصطناعية');
      expect(
          tester.widget<TextField>(slug).controller!.text, 'synthetic-company');
      expect(find.text(_heldMessage), findsOneWidget);
      expect(find.text('تمت إضافة المطور'), findsNothing);
      expect(tester.takeException(), isNull);
      await closeUx(tester);
    });
  }
}
