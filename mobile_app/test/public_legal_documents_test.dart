import 'dart:convert';
import 'dart:io';
import 'dart:ui' as ui;

import 'package:crypto/crypto.dart';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/network/legal_documents.dart';
import 'package:real_estate_mobile/core/theme/app_theme.dart';
import 'package:real_estate_mobile/core/widgets/public_policy_links.dart';

const _titles = {
  'terms': 'اتفاقية المستخدم وشروط الاستخدام',
  'privacy': 'سياسة الخصوصية',
  'ugc': 'قواعد نشر الإعلانات والمحتوى',
  'reports': 'سياسة البلاغات والحظر والعقوبات',
  'deletion': 'سياسة حذف الحساب والاحتفاظ بالبيانات',
  'ai': 'سياسة استخدام الذكاء الاصطناعي',
  'financial': 'سياسة السعي والرسوم والالتزامات المالية',
  'intellectual-property': 'سياسة حقوق الملكية الفكرية',
  'support': 'سياسة الدعم الفني والشكاوى والاعتراضات',
  'about': 'معلومات منصة عقاري والجهة المشغلة',
};

const _text =
    'وثيقة اختبارية لعرض السياسات. يمكنك تصفح العقارات وقراءة الحقوق قبل إنشاء الحساب.';

Map<String, dynamic> _metadata(String key, {String version = 'fixture-v2'}) => {
  'key': key,
  'version': version,
  'title': _titles[key],
  'url': '${publicLegalOrigin().origin}/legal/$key/$version',
  'locale': 'ar',
  'effective_at': '2026-12-13T00:00:00+03:00',
  'updated_at': '2026-12-12T00:00:00+03:00',
  'sha256': sha256.convert(utf8.encode(_text)).toString(),
};

LegalDocumentsRepository _repository(
  List<RequestOptions> requests, {
  bool corrupt = false,
}) {
  final dio = Dio(BaseOptions(baseUrl: 'https://api.example.test/api'));
  dio.interceptors.add(
    InterceptorsWrapper(
      onRequest: (request, handler) {
        requests.add(request);
        final segments = request.path.split('/');
        if (request.path == '/legal-documents') {
          final current = _titles.keys.map(_metadata).toList();
          handler.resolve(
            Response(
              requestOptions: request,
              data: {
                'data': current,
                'archive': [
                  ...current,
                  _metadata('terms', version: 'fixture-v1'),
                ],
              },
            ),
          );
          return;
        }
        final key = segments[2];
        final version = segments[3];
        handler.resolve(
          Response(
            requestOptions: request,
            data: {
              'data': {
                ..._metadata(key, version: version),
                'text': corrupt ? 'وثيقة مختلفة' : _text,
                'sections': [
                  {
                    'title': 'ملخص الوثيقة',
                    'id': 'summary',
                    'paragraphs': [
                      [
                        {'text': _text},
                      ],
                    ],
                  },
                  if (key == 'terms')
                    {
                      'title': 'وثائق ذات صلة',
                      'id': 'related',
                      'paragraphs': [
                        for (final target in _titles.keys.where(
                          (target) => target != 'terms',
                        ))
                          [
                            {
                              'text': _titles[target],
                              'url': '/legal/$target#reference',
                            },
                          ],
                      ],
                    },
                  {
                    'title': 'حقوقك في عقاري',
                    'id': 'reference',
                    'paragraphs': [
                      [
                        {
                          'text':
                              'اقرأ الوثائق من داخل التطبيق أو شارك رابط الإصدار.',
                        },
                      ],
                    ],
                  },
                ],
              },
            },
          ),
        );
      },
    ),
  );
  return LegalDocumentsRepository(dio);
}

Widget _app(
  LegalDocumentsRepository repository,
  Widget home, {
  double scale = 1,
  GlobalKey? boundary,
  bool dark = false,
}) => ProviderScope(
  overrides: [legalDocumentsRepositoryProvider.overrideWithValue(repository)],
  child: MaterialApp(
    theme: dark ? AppTheme.dark : AppTheme.light,
    locale: const Locale('ar'),
    supportedLocales: const [Locale('ar')],
    localizationsDelegates: GlobalMaterialLocalizations.delegates,
    builder: (context, child) => MediaQuery(
      data: MediaQuery.of(
        context,
      ).copyWith(textScaler: TextScaler.linear(scale)),
      child: RepaintBoundary(key: boundary, child: child!),
    ),
    home: home,
  ),
);

Future<void> _tap(WidgetTester tester, Finder finder) async {
  await tester.ensureVisible(finder);
  await tester.pumpAndSettle();
  await tester.tap(finder);
  await tester.pumpAndSettle();
}

Future<void> _loadPreviewFonts() async {
  for (final (family, directory, title) in const [
    ('Cairo', 'assets/fonts', 'Cairo'),
    ('NotoSansArabic', 'assets/fonts', 'NotoSansArabic'),
    ('PrimaryFont', 'assets/ebroker/fonts', 'Manrope'),
    ('sans-serif', 'assets/ebroker/fonts', 'Manrope'),
  ]) {
    final fonts = FontLoader(family);
    for (final weight in ['Regular', 'Medium', 'SemiBold', 'Bold']) {
      fonts.addFont(rootBundle.load('$directory/$title-$weight.ttf'));
    }
    await fonts.load();
  }
  final icons = await File(
    '${Platform.environment['FLUTTER_ROOT']}/bin/cache/artifacts/material_fonts/MaterialIcons-Regular.otf',
  ).readAsBytes();
  await (FontLoader(
    'MaterialIcons',
  )..addFont(Future.value(icons.buffer.asByteData()))).load();
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test(
    'policy links validate origin, document versions, locale and section',
    () {
      expect(
        LegalDocumentLocation.fromUri(
          Uri.parse('/legal/terms/v2?locale=en#summary'),
        )?.section,
        'summary',
      );
      expect(
        LegalDocumentLocation.fromUri(
          Uri.parse('/legal/terms/v2?locale=en#summary'),
        )?.locale,
        'en',
      );
      expect(
        LegalDocumentLocation.fromUri(Uri.parse('/legal#financial'))?.key,
        'financial',
      );
      for (final url in [
        'https://somewhere.example/legal/terms/v2',
        'https://old.onrender.com/legal/terms/v2',
        '//somewhere.example/legal/terms/v2',
        '/legal/terms/v2?token=secret',
        '/legal/terms/v2?locale=%FF',
        '/legal/terms/%2Foutside',
        '/account-deletion',
      ]) {
        expect(
          LegalDocumentLocation.fromUri(Uri.parse(url)),
          isNull,
          reason: url,
        );
      }
    },
  );

  test(
    'the reader rejects text which does not match the approved fingerprint',
    () async {
      final repository = _repository([], corrupt: true);
      await expectLater(
        repository.document(
          const LegalDocumentLocation(key: 'terms', version: 'fixture-v2'),
        ),
        throwsFormatException,
      );
    },
  );

  testWidgets(
    'guest opens all ten linked policies and archive and returns to existing form',
    (tester) async {
      final requests = <RequestOptions>[];
      await tester.pumpWidget(
        _app(
          _repository(requests),
          Scaffold(
            body: Column(
              children: [
                const TextField(key: ValueKey('guest-form')),
                TextButton(
                  onPressed: () {},
                  child: const Text('تصفح العقارات'),
                ),
                const PublicPolicyLinks(),
              ],
            ),
          ),
        ),
      );
      final input = find.byKey(const ValueKey('guest-form'));
      await tester.enterText(input, 'بيانات مؤقتة');
      await _tap(tester, find.text('السياسات والمعلومات القانونية'));
      await _tap(tester, find.text(_titles['terms']!));
      for (final key in _titles.keys.where((key) => key != 'terms')) {
        await _tap(tester, find.text(_titles[key]!));
        expect(find.text('الإصدار fixture-v2'), findsOneWidget);
        expect(find.text('تاريخ السريان 2026-12-13'), findsOneWidget);
        expect(find.text('حقوقك في عقاري'), findsOneWidget);
        expect(
          tester
              .widget<PublicLegalScreen>(find.byType(PublicLegalScreen))
              .location
              .key,
          key,
        );
        await _tap(tester, find.byType(BackButton));
      }
      await _tap(tester, find.byType(BackButton));
      await _tap(tester, find.text('الإصدارات السابقة'));
      await _tap(tester, find.text('الإصدار fixture-v1'));
      expect(find.text('الإصدار fixture-v1'), findsOneWidget);
      await _tap(tester, find.byType(BackButton));
      await _tap(tester, find.byType(BackButton));
      expect(
        tester.widget<TextField>(input).controller?.text ??
            tester
                .widget<EditableText>(find.byType(EditableText))
                .controller
                .text,
        'بيانات مؤقتة',
      );
      expect(
        requests.every((request) => request.headers['Authorization'] == null),
        isTrue,
      );
    },
  );

  for (final configuration in [
    (
      platform: TargetPlatform.android,
      width: 390.0,
      height: 844.0,
      dark: false,
    ),
    (platform: TargetPlatform.iOS, width: 430.0, height: 932.0, dark: true),
  ]) {
    testWidgets(
      'AI policy uses large RTL text on ${configuration.platform.name}',
      (tester) async {
        tester.view.physicalSize = Size(
          configuration.width,
          configuration.height,
        );
        tester.view.devicePixelRatio = 1;
        addTearDown(tester.view.resetPhysicalSize);
        addTearDown(tester.view.resetDevicePixelRatio);
        final preview = GlobalKey();
        if (const bool.fromEnvironment('AQARI_POLICY_CAPTURE')) {
          await tester.runAsync(_loadPreviewFonts);
        }
        await tester.pumpWidget(
          _app(
            _repository([]),
            const PublicLegalScreen(
              location: LegalDocumentLocation(key: 'ai', version: 'fixture-v2'),
            ),
            scale: 1.45,
            boundary: preview,
            dark: configuration.dark,
          ),
        );
        await tester.pumpAndSettle();
        expect(find.text(_titles['ai']!), findsOneWidget);
        expect(find.text('الإصدار fixture-v2'), findsOneWidget);
        expect(
          Directionality.of(tester.element(find.text(_text))),
          TextDirection.rtl,
        );
        expect(tester.takeException(), isNull);
        if (const bool.fromEnvironment('AQARI_POLICY_CAPTURE')) {
          await tester.runAsync(() async {
            final rendering =
                preview.currentContext!.findRenderObject()!
                    as RenderRepaintBoundary;
            final picture = await rendering.toImage(pixelRatio: 2);
            final bytes = await picture.toByteData(
              format: ui.ImageByteFormat.png,
            );
            final file = File(
              'build/policy-previews/legal-ai-${configuration.platform.name}.png',
            );
            await file.parent.create(recursive: true);
            await file.writeAsBytes(bytes!.buffer.asUint8List());
            picture.dispose();
          });
        }
      },
      variant: TargetPlatformVariant.only(configuration.platform),
    );
  }
}
