import 'dart:async';
import 'dart:io';
import 'dart:ui' as ui;
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:real_estate_mobile/core/theme/app_theme.dart';
import 'package:real_estate_mobile/core/widgets/app_components.dart';
import 'package:real_estate_mobile/core/widgets/property_card_gallery.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/account/domain/registration_terms.dart';
import 'package:real_estate_mobile/features/account/presentation/auth_screen.dart';
import 'package:real_estate_mobile/features/account/presentation/phone_verification_screen.dart';
import 'package:real_estate_mobile/features/properties/domain/property_details.dart';
import 'package:real_estate_mobile/features/properties/presentation/property_compare_actions.dart';
import 'package:real_estate_mobile/features/properties/presentation/property_summary_card.dart';

const _name = 'أحمد علي محمد صالح';
AuthUser _user() => AuthUser.fromJson({'id':9,'name':_name,'email':'person@example.test','phone':null,
  'email_verified_at':'2026-10-20T00:00:00Z','profile_completed_at':'2026-10-20T00:00:00Z',
  'account_status':'pending_verification','roles':['registered_user'],'permissions':[]});
class _Auth extends AuthController {
  String? channel, name, destination;
  Completer<void>? hold;
  Object? failure;
  int requests = 0;

  Future<void> _request() async {
    requests++;
    if (hold != null) await hold!.future;
    final error = failure;
    if (error != null) throw error;
  }
  @override
  Future<AuthUser?> build() async => null;
  @override
  Future<WhatsAppAuthPending> startEmail({required String email, String? name, RegistrationTerms? registrationTerms}) async {
    await _request();
    channel='email'; this.name=name; destination=email;
    final pending=WhatsAppAuthPending(phone:'',email:email,name:name,isNewAccount:true,registrationTerms:registrationTerms);
    ref.read(whatsAppAuthPendingProvider.notifier).state=pending; return pending;
  }
  @override
  Future<WhatsAppAuthPending> startWhatsApp({required String phone, String? name, RegistrationTerms? registrationTerms}) async {
    await _request();
    channel='whatsapp'; this.name=name; destination=phone;
    final pending=WhatsAppAuthPending(phone:phone,name:name,isNewAccount:true,registrationTerms:registrationTerms);
    ref.read(whatsAppAuthPendingProvider.notifier).state=pending; return pending;
  }
}
PropertySummary _property(int id) => PropertySummary.fromJson({'id':id,'title':'منزل واسع بإطلالة هادئة',
  'type':'house','purpose':'sale','status':'published','price':125000000,'currency':'YER',
  'address':'إب، شارع السبل','bedrooms':3,'bathrooms':2,'area_value':180,'area_unit':'sqm',
  'has_parking':true,'price_display_note':'السعي YER 2500000'});

Future<void> _capture(WidgetTester tester, GlobalKey key, String name, {String directory = 'compact-cards-preview'}) async {
  await tester.runAsync(() async {
    final picture=await (key.currentContext!.findRenderObject()! as RenderRepaintBoundary).toImage(pixelRatio:2);
    final bytes=await picture.toByteData(format:ui.ImageByteFormat.png);
    final file=File('build/$directory/$name.png');
    await file.parent.create(recursive:true); await file.writeAsBytes(bytes!.buffer.asUint8List()); picture.dispose();
  });
}
Future<void> _pump(WidgetTester tester, Widget child,{double width=412,double scale=1,GlobalKey? boundary}) async {
  tester.view.physicalSize=Size(width,915); tester.view.devicePixelRatio=1;
  addTearDown(tester.view.resetPhysicalSize); addTearDown(tester.view.resetDevicePixelRatio);
  await tester.pumpWidget(const SizedBox.shrink());
  await tester.pumpWidget(ProviderScope(overrides:[authControllerProvider.overrideWith(_Auth.new)],
    child:MaterialApp(theme:AppTheme.light,builder:(context,child)=>MediaQuery(
      data:MediaQuery.of(context).copyWith(textScaler:TextScaler.linear(scale)),
      child:RepaintBoundary(key:boundary,child:child!)),home:Directionality(textDirection:TextDirection.rtl,child:child))));
  await tester.pumpAndSettle();
}

Future<void> _pumpAuth(WidgetTester tester, _Auth auth, {double scale=1, bool register=false, double width=412, GlobalKey? boundary, RegistrationTerms? terms}) async {
  tester.view.physicalSize=Size(width,915); tester.view.devicePixelRatio=1;
  addTearDown(tester.view.resetPhysicalSize); addTearDown(tester.view.resetDevicePixelRatio);
  final router=GoRouter(routes:[
    GoRoute(path:'/',builder:(_,__)=>AuthScreen(startWithRegister:register)),
    GoRoute(path:'/verify-phone',builder:(_,__)=>const PhoneVerificationScreen()),
  ]);
  addTearDown(router.dispose);
  await tester.pumpWidget(ProviderScope(overrides:[authControllerProvider.overrideWith(()=>auth),
    registrationTermsProvider.overrideWith((_) async => terms)],
    child:MaterialApp.router(theme:AppTheme.light,routerConfig:router,
      builder:(context,child)=>MediaQuery(data:MediaQuery.of(context).copyWith(textScaler:TextScaler.linear(scale)),
        child:RepaintBoundary(key:boundary,child:child!)))));
  await tester.pumpAndSettle();
}

Future<void> _show(WidgetTester tester, Finder finder) async {
  await tester.ensureVisible(finder);
  await tester.pumpAndSettle();
  expect(finder.hitTestable(),findsOneWidget);
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUpAll(() async {
    for(final family in ['sans-serif','NotoSansArabic']) {
      await (FontLoader(family)..addFont(rootBundle.load('assets/fonts/NotoSansArabic-Regular.ttf'))).load();
    }
    final font=FontLoader('PrimaryFont');
    for(final weight in ['Regular','Medium','SemiBold','Bold','ExtraBold']) { font.addFont(rootBundle.load('assets/ebroker/fonts/Manrope-$weight.ttf')); }
    await font.load();
    final icons=await File('${Platform.environment['FLUTTER_ROOT']}/bin/cache/artifacts/material_fonts/MaterialIcons-Regular.otf').readAsBytes();
    await (FontLoader('MaterialIcons')..addFont(Future.value(icons.buffer.asByteData()))).load();
  });
  testWidgets('signup requires explicit current terms and age before starting either OTP channel', (tester) async {
    const terms = RegistrationTerms(id: 'synthetic-id', title: 'شروط الاستخدام', version: 'fixture-v1',
      locale: 'ar', url: '/legal/terms/fixture-v1', privacyUrl: '/legal/privacy/fixture-v1');
    final auth = _Auth();
    await _pumpAuth(tester, auth, register: true, terms: terms);
    final name = find.byKey(const ValueKey('auth-name'));
    await _show(tester, name);
    await tester.enterText(name, _name);
    final agreed = find.byKey(const ValueKey('auth-terms-accepted'));
    final age = find.byKey(const ValueKey('auth-age-confirmed'));
    final submit = find.byKey(const ValueKey('auth-submit'));
    expect(tester.widget<CheckboxListTile>(agreed).value, isFalse);
    expect(tester.widget<CheckboxListTile>(age).value, isFalse);
    await _show(tester, submit);
    await tester.tap(submit);
    await tester.pumpAndSettle();
    expect(auth.requests, 0);
    await _show(tester, agreed);
    await tester.tap(agreed);
    await _show(tester, age);
    await tester.tap(age);
    await _show(tester, submit);
    await tester.tap(submit);
    await tester.pumpAndSettle();
    expect(auth.requests, 1);
    final context = tester.element(find.byType(PhoneVerificationScreen));
    final pending = ProviderScope.containerOf(context).read(whatsAppAuthPendingProvider);
    expect(pending?.registrationTerms?.id, terms.id);
  });
  test('verified email does not satisfy the phone or publishing gates',() {
    final user=_user(); expect(user.isEmailVerified,isTrue); expect(user.isActive,isFalse);
    expect(user.needsPhoneVerification,isTrue); expect(user.canCreateListing,isFalse);
  });
  test('repository preserves the name and email channel, stores a token only after OTP verification',() async {
    final calls=<RequestOptions>[], writes=<String>[];
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(
      const MethodChannel('real_estate/secure_store'),(call) async { if(call.method=='writeToken')writes.add((call.arguments as Map)['token'] as String); return null; });
    addTearDown(()=>TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(const MethodChannel('real_estate/secure_store'),null));
    final dio=Dio()..interceptors.add(InterceptorsWrapper(onRequest:(options,handler) {
      calls.add(options);
      handler.resolve(Response(requestOptions:options,statusCode:200,data:{'data':options.path.endsWith('/start')
        ? {'email':'person@example.test'} : {'token':'synthetic-session-token','user':{'id':9,'name':_name,'email':'person@example.test','email_verified_at':'2026-10-20T00:00:00Z','account_status':'pending_verification'}}}));
    }));
    final repo=AuthRepository(dio), pending=await repoStart(dio);
    expect(pending.isEmail,isTrue); expect(pending.name,_name); expect(writes,isEmpty);
    expect((calls.first.data as Map)['intent'],'continue');
    await repo.verifyWhatsApp(pending,'123456');
    expect(calls.map((c)=>c.path),['/auth/email/start','/auth/email/login']);
    expect(calls.last.data,{'email':'person@example.test','code':'123456','name':_name});
    expect(writes,['synthetic-session-token']);
  });
  test('accepted signup version is submitted with a resend and the email code', () async {
    const terms = RegistrationTerms(id: 'fixture-current-terms', title: 'شروط الاستخدام', version: 'fixture-v2',
      locale: 'ar', url: '/legal/terms/fixture-v2', privacyUrl: '/legal/privacy/fixture-v2');
    final requests = <RequestOptions>[];
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(
      const MethodChannel('real_estate/secure_store'), (_) async => null);
    addTearDown(() => TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(
      const MethodChannel('real_estate/secure_store'), null));
    final dio = Dio()..interceptors.add(InterceptorsWrapper(onRequest: (request, handler) {
      requests.add(request);
      handler.resolve(Response(requestOptions: request, data: {'data': request.path.endsWith('/start')
        ? {'email': 'person@example.test'}
        : {'token': 'isolated-token', 'user': {'id': 11, 'name': _name, 'email': 'person@example.test'}}}));
    }));
    final repo = AuthRepository(dio);
    final pending = await repo.startEmail(email: 'person@example.test', name: _name, registrationTerms: terms);
    final resent = await repo.startEmail(email: pending.destination, name: pending.name, registrationTerms: pending.registrationTerms);
    await repo.verifyWhatsApp(resent, '123456');
    expect(requests.map((request) => request.path), ['/auth/email/start', '/auth/email/start', '/auth/email/login']);
    for (final request in requests) {
      expect(request.data, containsPair('terms_id', terms.id));
      expect(request.data, containsPair('terms_locale', 'ar'));
      expect(request.data, containsPair('terms_accepted', true));
      expect(request.data, containsPair('age_confirmed', true));
    }
  });
  for(final email in [false,true]) {
    test('existing-account ${email ? 'email' : 'WhatsApp'} requests omit the name and use login intent',() async {
      late RequestOptions request;
      final dio=Dio()..interceptors.add(InterceptorsWrapper(onRequest:(options,handler) {
        request=options;
        handler.resolve(Response(requestOptions:options,statusCode:200,data:{'data':{
          'phone':'+967700000991','email':'person@example.test','is_new_account':false}}));
      }));
      final repo=AuthRepository(dio);
      final pending=email ? await repo.startEmail(email:'person@example.test') : await repo.startWhatsApp(phone:'+967700000991');
      expect((request.data as Map)['intent'],'login');
      expect((request.data as Map).containsKey('name'),isFalse);
      expect(pending.name,isNull); expect(pending.isNewAccount,isFalse);
    });
  }
  for (final width in [320.0, 390.0]) {
    testWidgets('consumer listing keeps facts beside the RTL photo and its own actions at $width', (tester) async {
      var opened = false;
      await _pump(tester, Scaffold(body: ListView(padding: const EdgeInsets.all(16), children: [
        PropertySummaryCard(property: _property(1), compact: true, onTap: () => opened = true),
      ])), width: width);

      final gallery = tester.getRect(find.byType(PropertyCardGallery));
      final facts = tester.getRect(find.byType(CompactPropertyFacts));
      expect(facts.right, lessThan(gallery.left));
      expect(gallery.height, 122);
      expect(find.text('منشور'), findsOneWidget);
      final menu = find.byTooltip('خيارات البطاقة');
      await tester.tap(menu);
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('favorite-property-1')).hitTestable(), findsOneWidget);

      final compare = find.byKey(const ValueKey('compare-property-1'));
      await tester.tap(compare);
      await tester.pumpAndSettle();
      await tester.tap(menu);
      await tester.pumpAndSettle();
      expect(find.text('مضاف للمقارنة'), findsOneWidget);
      await tester.binding.handlePopRoute();
      await tester.pumpAndSettle();
      expect(opened, isFalse);
      await tester.tap(find.text(_property(1).title));
      expect(opened, isTrue);
      expect(tester.takeException(), isNull);
    });
  }
  for(final scale in [1.0,2.4]) {
    testWidgets('compact RTL cards keep inline facts, price and two-property actions at $scale',(tester) async {
      final key=GlobalKey();
      await _pump(tester,Scaffold(body:ListView(padding:const EdgeInsets.all(16),children:[
        for(final id in [1,2,3]) Padding(padding:const EdgeInsets.only(bottom:10),child:PropertySummaryCard(property:_property(id))),
      ]),bottomNavigationBar:const Padding(padding:EdgeInsets.all(12),child:PropertyCompareTray())),scale:scale,boundary:key);
      expect(find.textContaining('السعي'),findsNothing);
      if(scale==1)expect(tester.getSize(find.byType(PropertySummaryCard).first).height,lessThan(260));
      final action=find.byKey(const ValueKey('compare-property-1'));
      expect(tester.getRect(find.byType(PropertyCardGallery).first).contains(tester.getCenter(action)),isFalse);
      await tester.ensureVisible(action);await tester.tap(action);await tester.pumpAndSettle();
      expect(find.text('اختر العقار الثاني (١/٢)'),findsOneWidget);
      final second=find.byKey(const ValueKey('compare-property-2'));
      await Scrollable.ensureVisible(tester.element(second), alignment: .25);
      await tester.pumpAndSettle();
      expect(second.hitTestable(), findsOneWidget);
      await tester.tap(second);await tester.pumpAndSettle();
      expect(find.text('قارن العقارين (٢/٢)'),findsOneWidget);
      await tester.pump(const Duration(seconds: 5));
      await tester.pumpAndSettle();
      final third=find.byKey(const ValueKey('compare-property-3'));
      await Scrollable.ensureVisible(tester.element(third), alignment: .25);
      await tester.pumpAndSettle();
      expect(third.hitTestable(), findsOneWidget);
      await tester.tap(third);await tester.pumpAndSettle();
      final container=ProviderScope.containerOf(tester.element(third));
      expect(container.read(propertyCompareSelectionProvider),{1,2});
      await _capture(tester,key,'cards-selected-$scale'); expect(tester.takeException(),isNull);
    });
    testWidgets('featured price stays on the photo and compact icons remain visible at $scale',(tester) async {
      final key=GlobalKey(); await _pump(tester,Scaffold(body:ListView(padding:const EdgeInsets.all(16),children:[PropertySummaryCard(property:_property(1),imageFirst:true)]),
        bottomNavigationBar:AppNavigationBar(destinations:const [AppNavDestination(label:'الرئيسية',icon:Icons.home_outlined),
          AppNavDestination(label:'عملي',icon:Icons.work_outline),AppNavDestination(label:'العملاء',icon:Icons.people_outline),
          AppNavDestination(label:'حسابي',icon:Icons.account_circle_outlined)],selectedIndex:0,onSelected:(_) {},onCreate:() {})),scale:scale,boundary:key);
      final badge=find.byKey(const ValueKey('property-photo-price'));
      expect(tester.getRect(find.byType(PropertyCardGallery)).contains(tester.getCenter(badge)),isTrue);
      expect(tester.getRect(badge).right,closeTo(tester.getRect(find.byType(PropertyCardGallery)).right-8,.1));
      expect(find.byIcon(Icons.work_outline),findsOneWidget); expect(find.byIcon(Icons.people_outline),findsOneWidget);
      expect(find.byIcon(Icons.account_circle_outlined),findsOneWidget);
      await _capture(tester,key,'featured-and-navigation-$scale'); expect(tester.takeException(),isNull);
    });
    for(final email in [false,true]) {
    testWidgets('existing-account ${email ? 'email' : 'WhatsApp'} login needs only OTP at $scale',(tester) async {
      final auth=_Auth(), key=GlobalKey();
      await _pumpAuth(tester,auth,scale:scale,boundary:key);
      expect(find.byKey(const ValueKey('auth-name')),findsNothing);
      expect(find.text('مرحبًا بك في عقاري'),findsOneWidget);
      if (!email) await _capture(tester,key,'auth-entry-$scale',directory:'wave2-preview');
      // A name typed in registration must never leak into a subsequent login.
      await _show(tester,find.byKey(const ValueKey('auth-mode-register')));
      await tester.tap(find.byKey(const ValueKey('auth-mode-register'))); await tester.pumpAndSettle();
      await _show(tester,find.byKey(const ValueKey('auth-name')));
      await tester.enterText(find.byKey(const ValueKey('auth-name')),'اسم');
      await _show(tester,find.byKey(const ValueKey('auth-mode-login')));
      await tester.tap(find.byKey(const ValueKey('auth-mode-login'))); await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('auth-name')),findsNothing);
      if(email) {
        await _show(tester,find.byKey(const ValueKey('auth-channel-email')));
        await tester.tap(find.byKey(const ValueKey('auth-channel-email'))); await tester.pumpAndSettle();
        await _show(tester,find.byKey(const ValueKey('auth-email')));
        await tester.enterText(find.byKey(const ValueKey('auth-email')),'person@example.test');
      } else {
        final phone = find.byKey(const ValueKey('auth-phone'));
        await _show(tester, phone);
        await tester.tap(phone);
        await tester.pumpAndSettle();
        final decorator = tester.widget<InputDecorator>(find.descendant(
          of: phone,
          matching: find.byType(InputDecorator),
        ));
        expect(decorator.isFocused, isTrue);
        final focusedBorder = decorator.decoration.focusedBorder as OutlineInputBorder;
        expect(focusedBorder.borderRadius, BorderRadius.circular(16));
        await tester.enterText(phone, '+967700000991');
      }
      await _show(tester,find.byKey(const ValueKey('auth-submit'))); await tester.pumpAndSettle();
      await _capture(tester,key,'${email ? 'email' : 'whatsapp'}-login-$scale',directory:'wave2-preview');
      await tester.tap(find.byKey(const ValueKey('auth-submit'))); await tester.pumpAndSettle();
      expect(auth.channel,email ? 'email' : 'whatsapp'); expect(auth.name,isNull);
      expect(auth.destination,email ? 'person@example.test' : '+967700000991');
      expect(find.text(email ? 'رمز التحقق عبر البريد' : 'رمز التحقق عبر واتساب'),findsOneWidget);
      expect(tester.takeException(),isNull);
    });
    }
    testWidgets('registration alone collects the name and validates it at $scale',(tester) async {
      final auth=_Auth(), key=GlobalKey();
      await _pumpAuth(tester,auth,scale:scale,register:true,boundary:key);
      expect(find.text('أنشئ حسابك'),findsOneWidget);
      expect(find.byKey(const ValueKey('auth-name')),findsOneWidget);
      await _show(tester,find.byKey(const ValueKey('auth-submit')));
      await tester.tap(find.byKey(const ValueKey('auth-submit')));
      await tester.pumpAndSettle();
      expect(auth.channel,isNull);
      expect(find.text('أدخل الاسم الرباعي كما هو في وثيقة الهوية.'),findsOneWidget);
      await _show(tester,find.byKey(const ValueKey('auth-name')));await tester.enterText(find.byKey(const ValueKey('auth-name')),_name);
      await _show(tester,find.byKey(const ValueKey('auth-channel-email')));await tester.tap(find.byKey(const ValueKey('auth-channel-email')));await tester.pumpAndSettle();
      await _show(tester,find.byKey(const ValueKey('auth-email')));await tester.enterText(find.byKey(const ValueKey('auth-email')),'person@example.test');
      await _show(tester,find.byKey(const ValueKey('auth-submit')));await tester.pumpAndSettle();await _capture(tester,key,'email-registration-$scale',directory:'wave2-preview');
      await tester.tap(find.byKey(const ValueKey('auth-submit')));await tester.pumpAndSettle();
      expect(auth.channel,'email');expect(auth.name,_name);expect(auth.destination,'person@example.test');
      expect(find.text('رمز التحقق عبر البريد'),findsOneWidget);expect(tester.takeException(),isNull);
    });
  }
  for (final email in [false, true]) {
    testWidgets('compact login retains input through a pending request, failure and retry (${email ? 'email' : 'WhatsApp'})', (tester) async {
      final auth = _Auth()..hold = Completer<void>();
      await _pumpAuth(tester, auth, width: 320, scale: 2.4);
      if (email) {
        await _show(tester, find.byKey(const ValueKey('auth-channel-email')));
        await tester.tap(find.byKey(const ValueKey('auth-channel-email')));
        await tester.pumpAndSettle();
      }
      final contact = find.byKey(ValueKey(email ? 'auth-email' : 'auth-phone'));
      final destination = email ? 'person@example.test' : '+967700000991';
      await _show(tester, contact);
      await tester.enterText(contact, destination);
      final submit = find.byKey(const ValueKey('auth-submit'));
      await _show(tester, submit);
      await tester.tap(submit);
      await tester.pump();
      expect(auth.requests, 1);
      expect(tester.widget<TextField>(contact).enabled, isFalse);
      expect(tester.widget<FilledButton>(submit).onPressed, isNull);
      expect(tester.widget<ChoiceChip>(find.byKey(const ValueKey('auth-channel-email'))).onSelected, isNull);
      expect(tester.widget<TextButton>(find.byKey(const ValueKey('auth-mode-register'))).onPressed, isNull);
      expect(find.byType(CircularProgressIndicator), findsOneWidget);
      await tester.tap(submit);
      await tester.pump();
      expect(auth.requests, 1);
      auth.failure = DioException(requestOptions: RequestOptions(path: '/auth/start'),
        type: DioExceptionType.connectionError);
      auth.hold!.complete();
      await tester.pumpAndSettle();
      expect(find.textContaining('تعذر الاتصال بالخادم.'), findsOneWidget);
      expect(tester.widget<TextField>(contact).controller!.text, destination);
      expect(tester.widget<TextField>(contact).enabled, isTrue);
      expect(find.byType(PhoneVerificationScreen), findsNothing);
      expect(tester.widget<FilledButton>(submit).onPressed, isNotNull);
      expect(tester.takeException(), isNull);
      auth.hold = null;
      auth.failure = null;
      await _show(tester, submit);
      await tester.tap(submit);
      await tester.pumpAndSettle();
      expect(auth.requests, 2);
      expect(auth.name, isNull);
      expect(auth.destination, destination);
      expect(find.byType(PhoneVerificationScreen), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }
  testWidgets('320-wide card has readable controls and no overflow',(tester) async {
    await _pump(tester,Scaffold(body:ListView(children:[PropertySummaryCard(property:_property(1))])),width:320);
    expect(find.text('أضف للمقارنة'),findsOneWidget);expect(tester.takeException(),isNull);
  });
}
Future<WhatsAppAuthPending> repoStart(Dio dio) => AuthRepository(dio).startEmail(email:'person@example.test',name:_name);
