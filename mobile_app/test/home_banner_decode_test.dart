import 'dart:async';
import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/core/widgets/ebroker_screen_sections.dart';

void main() {
  testWidgets('banner decodes at the physical resolution needed for cover', (tester) async {
    const pixelRatio = 2.0;
    await tester.pumpWidget(MaterialApp(home: Center(child: SizedBox(
      width: 390,
      child: MediaQuery(
        data: const MediaQueryData(size: Size(390, 800), devicePixelRatio: pixelRatio),
        child: EbrokerHomeBanner(onTap: () {}),
      ),
    ))));
    final image = find.byType(Image);
    final view = tester.widget<Image>(image);
    final display = tester.getSize(image);
    final expectedWidth =
        (math.max(display.width, display.height * 4.8) * pixelRatio).ceil();
    final expectedHeight = (expectedWidth / 4.8).round();
    expect(view.fit, BoxFit.cover);

    final configuration = createLocalImageConfiguration(tester.element(image));
    final dimensions = await tester.runAsync(() async {
      final received = Completer<(int, int)>();
      final stream = view.image.resolve(configuration);
      final listener = ImageStreamListener((info, _) {
        if (!received.isCompleted) received.complete((info.image.width, info.image.height));
        info.dispose();
      }, onError: (error, stack) {
        if (!received.isCompleted) received.completeError(error, stack);
      });
      stream.addListener(listener);
      try {
        return await received.future.timeout(const Duration(seconds: 5));
      } finally {
        stream.removeListener(listener);
      }
    });
    expect(dimensions, (expectedWidth, expectedHeight));
    expect(expectedWidth, lessThan(3840));
  });
}
