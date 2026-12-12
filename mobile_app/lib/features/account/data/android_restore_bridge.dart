import 'dart:io';

import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/services.dart';

class AndroidRestoreBridge {
  const AndroidRestoreBridge();

  static const _enabled = bool.fromEnvironment(
    'ANDROID_RESTORE_CLIENT_ENABLED',
  );
  static const _channel = MethodChannel('real_estate/android_restore');
  static bool get enabledOnDevice => _enabled && !kIsWeb && Platform.isAndroid;

  Future<bool> canEnroll() async =>
      enabledOnDevice && (await _invoke<bool>('canEnroll') ?? false);
  Future<bool> canRestore() async =>
      enabledOnDevice && (await _invoke<bool>('canRestore') ?? false);

  Future<String?> create(String options) =>
      _invoke<String>('create', {'options': options});
  Future<String?> retrieve(String options) =>
      _invoke<String>('get', {'options': options});

  Future<bool> markSynced(String revocation) async =>
      await _invoke<bool>('markSynced', {'revocation': revocation}) ?? false;

  Future<void> queueRevocation(String revocation) async {
    await _invoke<bool>('queueRevocation', {'revocation': revocation});
  }

  Future<List<String>> pendingRevocations() async {
    final values = await _invoke<List<Object?>>('pendingRevocations');
    return values?.whereType<String>().toList() ?? const [];
  }

  Future<void> confirmRevocation(String revocation) async {
    await _invoke<bool>('confirmRevocation', {'revocation': revocation});
  }

  Future<void> clear() async {
    await _invoke<bool>('clear');
  }

  Future<T?> _invoke<T>(String method, [Map<String, String>? arguments]) async {
    if (kIsWeb || !Platform.isAndroid) return null;
    try {
      return await _channel.invokeMethod<T>(method, arguments);
    } on PlatformException {
      return null;
    } on MissingPluginException {
      return null;
    }
  }
}
