import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../features/account/data/auth_repository.dart';
import '../network/api_client.dart';
import 'firebase_signals.dart';

class FirebaseAcceptanceControls extends ConsumerStatefulWidget {
  const FirebaseAcceptanceControls({super.key, required this.signedIn});

  final bool signedIn;

  @override
  ConsumerState<FirebaseAcceptanceControls> createState() =>
      _FirebaseAcceptanceControlsState();
}

class _FirebaseAcceptanceControlsState
    extends ConsumerState<FirebaseAcceptanceControls> {
  bool _busy = false;
  String? _status;

  Future<void> _report(Future<String> Function() operation) async {
    setState(() => _busy = true);
    String status;
    try {
      status = await operation();
    } catch (_) {
      status = 'تعذر إكمال الفحص.';
    }
    if (!mounted) return;
    setState(() {
      _busy = false;
      _status = status;
    });
  }

  Future<String> _proof() async {
    final dio = ref.read(dioProvider);
    final options = await ref
        .read(authRepositoryProvider)
        .requiredAuthOptions();
    final response = await dio.post<Map<String, dynamic>>(
      '/app-check/verify',
      options: options,
    );
    final data = response.data?['data'];
    return switch (data is Map ? data['app_check'] : null) {
      'valid' => 'تحقق الخادم من إثبات App Check.',
      'missing' => 'لم يصل إثبات App Check إلى الخادم.',
      'invalid' => 'رفض الخادم إثبات App Check.',
      'off' => 'مراقبة App Check غير مفعّلة على الخادم.',
      _ => 'تعذر التحقق من إثبات App Check.',
    };
  }

  Future<String> _smoke() async {
    final result = await FirebaseSignals.runAcceptanceSmoke();
    if (result == null) return 'فحص Firebase غير مفعّل.';
    String status(bool accepted) =>
        accepted ? 'سجّل SDK الإشارة' : 'تعذر التسجيل';
    return 'Analytics — ${status(result.analytics)}\n'
        'Crashlytics — ${status(result.crashlytics)}\n'
        'Performance — ${status(result.performance)}';
  }

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      if (FirebaseSignals.debugAppCheck && widget.signedIn)
        TextButton(
          onPressed: _busy ? null : () => _report(_proof),
          child: const Text('فحص App Check للقبول'),
        ),
      if (FirebaseSignals.acceptanceSmoke)
        TextButton(
          onPressed: _busy ? null : () => _report(_smoke),
          child: const Text('تسجيل إشارات Firebase اختبارية'),
        ),
      if (_status != null) Text(_status!),
    ],
  );
}
