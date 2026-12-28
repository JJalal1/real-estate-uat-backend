import 'dart:async';
import 'dart:io';

import 'package:flutter/widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:path_provider/path_provider.dart';

enum AppLanguage {
  arabic('ar', 'العربية'),
  english('en', 'English');

  const AppLanguage(this.code, this.label);

  final String code;
  final String label;
  Locale get locale => Locale(code);
}

final appLanguageProvider =
    StateNotifierProvider<AppLanguageController, AppLanguage>((ref) {
      return AppLanguageController();
    });

class AppLanguageController extends StateNotifier<AppLanguage> {
  AppLanguageController({
    Future<String?> Function()? loadPreference,
    Future<void> Function(String)? savePreference,
  }) : _loadPreference = loadPreference ?? _read,
       _savePreference = savePreference ?? _write,
       super(AppLanguage.arabic) {
    unawaited(_load());
  }

  final Future<String?> Function() _loadPreference;
  final Future<void> Function(String) _savePreference;
  int _revision = 0;
  Future<void> _pendingWrite = Future<void>.value();

  static Future<File> _file() async {
    final directory = await getApplicationSupportDirectory();
    return File('${directory.path}/aqer_language.txt');
  }

  static Future<String?> _read() async {
    final file = await _file();
    return await file.exists() ? (await file.readAsString()).trim() : null;
  }

  static Future<void> _write(String value) async {
    final file = await _file();
    await file.parent.create(recursive: true);
    final pending = File('${file.path}.pending');
    await pending.writeAsString(value, flush: true);
    await pending.rename(file.path);
  }

  Future<void> _load() async {
    final revision = _revision;
    try {
      final stored = await _loadPreference();
      if (mounted && revision == _revision) {
        state = stored == 'en' ? AppLanguage.english : AppLanguage.arabic;
      }
    } on Exception {
      // Keep the current locale if preference storage is unavailable.
    }
  }

  Future<void> select(AppLanguage language) {
    if (!mounted) return Future<void>.value();
    _revision++;
    state = language;
    _pendingWrite = _pendingWrite.then((_) async {
      try {
        await _savePreference(language.code);
      } on Exception {
        // The in-memory selection remains usable during a storage error.
      }
    });
    return _pendingWrite;
  }
}
