import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/features/account/data/auth_controller.dart';
import 'package:real_estate_mobile/features/account/domain/auth_user.dart';
import 'package:real_estate_mobile/features/properties/presentation/listing_video_draft_panel.dart';

class _SignedIn extends AuthController {
  @override
  Future<AuthUser?> build() async => AuthUser.fromJson({'id': 54});
}

void main() {
  testWidgets('a denied camera keeps the system video picker available', (
    tester,
  ) async {
    const channel = MethodChannel('real_estate/video');
    final messenger =
        TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
    final calls = <String>[];
    Map<String, dynamic>? checkpoint;
    messenger.setMockMethodCallHandler(channel, (call) async {
      calls.add(call.method);
      expect((call.arguments as Map)['actor'], 54);
      if (call.method == 'recordVideo') {
        throw PlatformException(code: 'VIDEO_PERMISSION_DENIED');
      }
      expect(call.method, 'pickVideo');
      return {
        'path': '/private/synthetic-clip.mp4',
        'mime': 'video/mp4',
        'bytes': 4096,
        'duration_ms': 3000,
        'width': 320,
        'height': 240,
      };
    });
    addTearDown(() => messenger.setMockMethodCallHandler(channel, null));

    final session = ProviderContainer(
      overrides: [authControllerProvider.overrideWith(_SignedIn.new)],
    );
    addTearDown(session.dispose);
    await session.read(authControllerProvider.future);
    await tester.pumpWidget(
      UncontrolledProviderScope(
        container: session,
        child: MaterialApp(
          home: Directionality(
            textDirection: TextDirection.rtl,
            child: Scaffold(
              body: ListingVideoDraftPanel(
                draftKey: 'test-draft',
                limits: const {
                  'max_bytes': 52428800,
                  'max_seconds': 90,
                  'types': ['video/mp4'],
                },
                local: null,
                remote: null,
                offline: true,
                disabled: false,
                onLocal: (clip) async {
                  checkpoint = clip;
                  return true;
                },
                onRemote: (_) {},
              ),
            ),
          ),
        ),
      ),
    );

    await tester.tap(find.text('صوّر فيديو'));
    await tester.pumpAndSettle();
    expect(
      find.text('لم يُتح التصوير. يمكنك اختيار فيديو من الجهاز.'),
      findsOneWidget,
    );
    await tester.tap(find.text('اختر فيديو'));
    await tester.pumpAndSettle();
    expect(calls, ['recordVideo', 'pickVideo']);
    expect(checkpoint?['path'], '/private/synthetic-clip.mp4');
  });
}
