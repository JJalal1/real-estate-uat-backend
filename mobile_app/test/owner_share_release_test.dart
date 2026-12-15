import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/local/stage6_secure_session_store.dart';
import 'package:real_estate_mobile/core/network/api_client.dart';
import 'package:real_estate_mobile/core/release/release_gate.dart';
import 'package:real_estate_mobile/core/theme/app_theme.dart';
import 'package:real_estate_mobile/core/widgets/app_components.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/discovery/data/ai_repository.dart';
import 'package:real_estate_mobile/features/properties/data/favorites_repository.dart';
import 'package:real_estate_mobile/features/properties/data/recent_properties_store.dart';
import 'package:real_estate_mobile/features/properties/domain/property_details.dart';
import 'package:real_estate_mobile/features/properties/presentation/property_details_screen.dart';
import 'package:real_estate_mobile/features/properties/presentation/property_location_preview.dart';
import 'package:real_estate_mobile/features/properties/presentation/property_question_section.dart';

import 'support/wave3_fakes.dart';

class _Guest extends AuthController {
  @override
  Future<AuthUser?> build() async => null;
}

class _QuestionActor extends AuthController {
  AuthUser user(int id) => AuthUser.fromJson({'id': id, 'name': 'Synthetic', 'account_status': 'active'});

  @override
  Future<AuthUser?> build() async => user(1);

  void switchAccount() {
    Stage6SecureSessionStore.instance.beginSessionChange();
    state = AsyncData(user(2));
  }
}

class _PropertyQuestions extends Wave3AiFake {
  final asked = <(int, String)>[];
  final replies = <Completer<Map<String, dynamic>>>[];

  @override
  Future<Map<String, dynamic>> question(int id, String question) {
    asked.add((id, question));
    final reply = Completer<Map<String, dynamic>>();
    replies.add(reply);
    return reply.future;
  }
}

void main() {
  WidgetController.hitTestWarningShouldBeFatal = true;
  testWidgets('iOS requests its own release and ignores legacy Android limits', (tester) async {
    final dio = Dio();
    RequestOptions? releaseRequest;
    dio.interceptors.add(InterceptorsWrapper(onRequest: (request, handler) {
      releaseRequest = request;
      handler.resolve(Response<Map<String, dynamic>>(
        requestOptions: request,
        statusCode: 200,
        data: const {'data': {'platform': 'android', 'minimum_supported_build': 999999}},
      ));
    }));
    addTearDown(() => dio.close(force: true));
    await tester.pumpWidget(ProviderScope(
      overrides: [dioProvider.overrideWithValue(dio)],
      child: const MaterialApp(
        home: ReleaseGate(child: Scaffold(body: Text('iOS app'))),
      ),
    ));
    await tester.pumpAndSettle();
    expect(releaseRequest?.path, '/release');
    expect(releaseRequest?.queryParameters, {'platform': 'ios'});
    expect(find.text('iOS app'), findsOneWidget);
    expect(find.text('يلزم تحديث عقار'), findsNothing);
    expect(tester.takeException(), isNull);
  }, variant: const TargetPlatformVariant({TargetPlatform.iOS}));

  for (final forced in [false, true]) {
    testWidgets('${forced ? 'mandatory' : 'optional'} release gate is accessible and retries or dismisses', (tester) async {
      tester.view.physicalSize = const Size(320, 500); tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.resetPhysicalSize); addTearDown(tester.view.resetDevicePixelRatio);
      var minimum = forced ? 2 : 1;
      final dio = Dio();
      dio.interceptors.add(InterceptorsWrapper(onRequest: (request, handler) => handler.resolve(
        Response<Map<String, dynamic>>(requestOptions: request, statusCode: 200, data: {'data': {
          'minimum_supported_build': minimum, 'latest_build': 2,
          if (!forced) 'store_url': 'https://play.google.com/store/apps/details?id=com.aqer.yemen.uat',
        }}))));
      addTearDown(() => dio.close(force: true));
      await tester.pumpWidget(ProviderScope(overrides: [dioProvider.overrideWithValue(dio)],
        child: MaterialApp(theme: AppTheme.dark, builder: (context, child) => MediaQuery(
          data: MediaQuery.of(context).copyWith(textScaler: TextScaler.linear(2.4), padding: const EdgeInsets.only(top:24,bottom:34)),
          child: child!), home: const ReleaseGate(child: Scaffold(body: Text('Synthetic current app'))))));
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);
      if (forced) {
        expect(find.text('Synthetic current app'), findsNothing);
        expect(find.text('يلزم تحديث عقار'), findsOneWidget);
        minimum = 1;
        await tester.ensureVisible(find.text('إعادة التحقق')); await tester.tap(find.text('إعادة التحقق'));
      } else {
        expect(find.text('Synthetic current app'), findsOneWidget);
        expect(find.byType(MaterialBanner), findsOneWidget);
        await tester.ensureVisible(find.text('لاحقًا')); await tester.tap(find.text('لاحقًا'));
      }
      await tester.pumpAndSettle();
      expect(find.text('Synthetic current app'), findsOneWidget);
      expect(find.byType(MaterialBanner), findsNothing);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('share bridge follows the current property and refuses a private draft', (tester) async {
    final calls = <MethodCall>[];
    const channel = MethodChannel('real_estate/share');
    tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(channel, (call) async { calls.add(call); return null; });
    addTearDown(() => tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(channel, null));
    final id = ValueNotifier(42); addTearDown(id.dispose);
    var status = 'published';
    final container = ProviderContainer(overrides: [
      authControllerProvider.overrideWith(_Guest.new),
      recentPropertiesStoreProvider.overrideWithValue(RecentPropertiesStore(enabled: false)),
      propertyDetailsProvider.overrideWith((ref, propertyId) async => PropertyDetails.fromJson({
        'id': propertyId, 'title': 'Synthetic $propertyId', 'status': status, 'availability_status': 'available',
        'is_owner': true, 'type': 'office', 'purpose': 'rent', 'price': 75000, 'currency': 'YER',
        'latitude': 15.1, 'longitude': 44.6, 'images': <Object>[],
      })),
    ]);
    addTearDown(container.dispose); await container.read(authControllerProvider.future);
    await tester.pumpWidget(UncontrolledProviderScope(container: container, child: MaterialApp(theme: AppTheme.light,
      home: ValueListenableBuilder<int>(valueListenable: id, builder: (_, value, __) => PropertyDetailsScreen(propertyId: value)))));
    await tester.pumpAndSettle(); await tester.tap(find.byTooltip('مشاركة العقار')); await tester.pump();
    expect(calls.single.method, 'shareText');
    expect((calls.single.arguments as Map)['text'], contains('/l/properties/42'));
    id.value = 84; await tester.pumpAndSettle();
    await tester.tap(find.byTooltip('مشاركة العقار')); await tester.pump();
    expect((calls.last.arguments as Map)['text'], contains('/l/properties/84'));
    expect((calls.last.arguments as Map)['text'], isNot(contains('/l/properties/42')));
    status = 'draft'; container.invalidate(propertyDetailsProvider(84)); await tester.pumpAndSettle();
    final action = tester.widget<AppIconButton>(find.ancestor(of: find.byTooltip('مشاركة العقار'), matching: find.byType(AppIconButton)));
    expect(action.onPressed, isNull);
    expect(calls, hasLength(2));
    expect(tester.takeException(), isNull);
  });

  testWidgets('public details ask through the existing repository and discard the previous account reply', (tester) async {
    final questions = _PropertyQuestions();
    final actor = _QuestionActor();
    var status = 'published';
    final container = ProviderContainer(overrides: [
      authControllerProvider.overrideWith(() => actor),
      favoritePropertyIdsProvider.overrideWith((_) async => <int>{}),
      aiRepositoryProvider.overrideWithValue(questions),
      recentPropertiesStoreProvider.overrideWithValue(RecentPropertiesStore(enabled: false)),
      propertyMapPreviewBuilderProvider.overrideWithValue((context, lat, lon) => const SizedBox()),
      propertyDetailsProvider.overrideWith((ref, id) async => PropertyDetails.fromJson({
        'id': id, 'title': 'Synthetic listing', 'status': status, 'availability_status': 'available',
        'is_owner': true, 'type': 'apartment', 'purpose': 'sale', 'price': 75000, 'currency': 'YER',
      })),
    ]);
    addTearDown(container.dispose);
    await container.read(authControllerProvider.future);
    await tester.pumpWidget(UncontrolledProviderScope(
      container: container,
      child: const MaterialApp(home: PropertyDetailsScreen(propertyId: 42)),
    ));
    await tester.pumpAndSettle();
    final section = find.byType(PropertyQuestionSection);
    await tester.scrollUntilVisible(section, 250, scrollable: find.byType(Scrollable).first);
    final field = find.descendant(of: section, matching: find.byType(TextField));
    final ask = find.text('عرض الإجابة');
    await tester.enterText(field, 'هل يوجد مصعد؟');
    await tester.ensureVisible(ask);
    await tester.tap(ask);
    await tester.pump();
    expect(questions.asked, [(42, 'هل يوجد مصعد؟')]);
    actor.switchAccount();
    await tester.pump();
    questions.replies.single.complete({
      'answer': 'إجابة من الجلسة السابقة',
      'ai_receipt': '11111111-1111-1111-1111-111111111111',
    });
    await tester.pumpAndSettle();
    expect(find.text('إجابة من الجلسة السابقة'), findsNothing);
    expect(tester.widget<TextField>(field).controller?.text, isEmpty);

    await tester.enterText(field, 'ما المساحة؟');
    await tester.ensureVisible(ask);
    await tester.tap(ask);
    await tester.pump();
    questions.replies.last.complete({'answer': 'المساحة ١٠٠ متر مربع'});
    await tester.pumpAndSettle();
    expect(find.text('المساحة ١٠٠ متر مربع'), findsOneWidget);

    status = 'draft';
    container.invalidate(propertyDetailsProvider(42));
    await tester.pumpAndSettle();
    expect(section, findsNothing);
    expect(tester.takeException(), isNull);
  });
}
