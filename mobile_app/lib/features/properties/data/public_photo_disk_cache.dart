import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:path_provider/path_provider.dart';

import '../../../core/network/api_client.dart';
import 'property_repository.dart';

class PublicPhotoRecord {
  const PublicPhotoRecord({required this.bytes, required this.etag, required this.expiresAt});
  final Uint8List bytes;
  final String etag;
  final DateTime expiresAt;
}

/// Only published API derivatives with an explicit public response contract.
/// Exact URL/variant/version identity is retained; signed and private URLs are
/// ineligible. Historical previews can render offline or during background
/// validation. IO is serialized, bounded and best effort, never a browsing gate.
class PublicPhotoDiskCache {
  PublicPhotoDiskCache({required this.origin, Future<Directory> Function()? directory,
    DateTime Function()? clock, this.maxEntries = 512, this.maxBytes = 96 * 1024 * 1024,
    this.maxImageBytes = 2 * 1024 * 1024})
    : _directory = directory ?? (() async => Directory('${(await getApplicationSupportDirectory()).path}/aqer-public-photos-v1')),
      _clock = clock ?? DateTime.now;
  final Uri origin;
  final Future<Directory> Function() _directory;
  final DateTime Function() _clock;
  final int maxEntries, maxBytes, maxImageBytes;
  Future<void> _tail = Future.value();
  int? _knownCount, _knownBytes;
  final _validated = <String, DateTime>{};
  bool needsValidation(String url) {
    final at = _validated[url];
    if (at != null && _clock().difference(at) < const Duration(minutes: 5))
      { return false; }
    _validated[url] = _clock();
    while (_validated.length > maxEntries) { _validated.remove(_validated.keys.first); }
    return true;
  }

  int _epoch = 0;
  int get epoch => _epoch;
  Future<void> get idle => _tail;
  int hits = 0, writes = 0, invalidations = 0;

  bool eligible(String url) {
    final uri = Uri.tryParse(url);
    if (uri == null || uri.scheme != 'https' || uri.userInfo.isNotEmpty || uri.hasFragment ||
        uri.host != origin.host || uri.port != origin.port ||
        !RegExp(r'^/api/property-media/[1-9][0-9]*$').hasMatch(uri.path) ||
        uri.queryParametersAll.values.any((values) => values.length != 1) ||
        uri.queryParameters.keys.any((key) => key != 'variant' && key != 'v')) { return false; }
    final variant = uri.queryParameters['variant'];
    final version = uri.queryParameters['v'];
    return (variant == null || const ['thumb','card','preview','detail','gallery'].contains(variant)) &&
      (version == null || RegExp(r'^[A-Za-z0-9_.-]{1,96}$').hasMatch(version));
  }

  // Hashes only bound file-name length. Exact URL equality in metadata is the
  // identity check, so a hash collision cannot return another image's bytes.
  String _key(String url) {
    var first = 0x811c9dc5, second = 0x9e3779b9;
    for (final unit in utf8.encode(url)) {
      first = ((first ^ unit) * 0x01000193) & 0xffffffff;
      second = ((second ^ unit) * 0x85ebca6b) & 0xffffffff;
    }
    return '${first.toRadixString(16).padLeft(8, '0')}${second.toRadixString(16).padLeft(8, '0')}';
  }

  Future<T?> _serial<T>(Future<T?> Function() action) {
    final result = Completer<T?>();
    _tail = _tail.then((_) async {
      try { result.complete(await action()); } catch (_) { result.complete(null); }
    });
    return result.future;
  }

  Future<PublicPhotoRecord?> read(String url, {bool allowStale = false}) {
    if (!eligible(url)) return Future.value();
    final epoch = _epoch;
    return _serial(() async {
      if (epoch != _epoch) return null;
      final root = await _directory(), key = _key(url);
      final metadata = File('${root.path}/$key.json');
      final image = File('${root.path}/$key.img');
      if (!await metadata.exists() || !await image.exists()) return null;
      final raw = jsonDecode(await metadata.readAsString());
      if (raw is! Map || raw['url'] != url || raw['etag'] is! String ||
          raw['expires_at'] is! String) { return null; }
      final expires = DateTime.tryParse(raw['expires_at'] as String);
      final length = await image.length();
      if (expires == null || expires.add(const Duration(days: 30)).isBefore(_clock()) || length < 1 || length > maxImageBytes || raw['bytes'] != length) {
        await _remove(root, key); return null;
      }
      if (!allowStale && !expires.isAfter(_clock())) return null;
      final bytes = await image.readAsBytes();
      await metadata.setLastModified(_clock());
      if (epoch != _epoch) return null;
      hits++;
      return PublicPhotoRecord(bytes: bytes, etag: raw['etag'] as String, expiresAt: expires);
    });
  }

  Duration? _lifetime(Headers headers) {
    // Cache-Control is a list-valued HTTP field. Doha's gateway and Laravel can
    // each supply one; Headers.value throws before valid foreground bytes render.
    final directives = (headers['cache-control'] ?? const <String>[])
        .join(',').toLowerCase().split(',').map((v) => v.trim()).toList();
    final rules = directives.toSet();
    final mime = headers['content-type'];
    final etag = headers['etag'];
    if (!rules.contains('public') || rules.any((v) => v == 'private' || v.startsWith('private=')) || rules.contains('no-store') ||
        rules.contains('no-cache') || headers['set-cookie']?.isNotEmpty == true ||
        mime == null || mime.length != 1 || !mime.single.toLowerCase().startsWith('image/') ||
        mime.single.contains(',') || etag == null || etag.length != 1 || etag.single.isEmpty) { return null; }
    final ages = directives.where((v) => v.startsWith('max-age=')).toList();
    // Conflicting/duplicate freshness directives never authorize persistence.
    if (ages.length != 1) { return null; }
    final seconds = int.tryParse(ages.single.substring(8));
    return seconds != null && seconds > 0
        ? Duration(seconds: seconds.clamp(1, 86400).toInt()) : null;
  }
  bool accepts(Headers headers) => _lifetime(headers) != null;

  Future<void> put(String url, Uint8List bytes, Headers headers, {required int expectedEpoch}) async {
    final lifetime = _lifetime(headers);
    if (!eligible(url) || lifetime == null || bytes.isEmpty || bytes.lengthInBytes > maxImageBytes) return;
    await _serial<void>(() async {
      if (_epoch != expectedEpoch) return;
      final root = await _directory(); await root.create(recursive: true);
      if (_knownCount == null) await _trim(root);
      final key = _key(url), image = File('${root.path}/$key.img'), metadata = File('${root.path}/$key.json');
      final replacing = await image.exists() && await metadata.exists();
      final oldBytes = replacing ? await image.length() : 0;
      final staged = File('${image.path}.tmp');
      await staged.writeAsBytes(bytes, flush: true);
      await staged.rename(image.path);
      final stagedMetadata = File('${metadata.path}.tmp');
      await stagedMetadata.writeAsString(jsonEncode({'url': url, 'etag': headers.value('etag'),
        'bytes': bytes.lengthInBytes, 'expires_at': _clock().add(lifetime).toIso8601String(),
        'stored_at': _clock().toIso8601String()}), flush: true);
      await stagedMetadata.rename(metadata.path);
      await metadata.setLastModified(_clock());
      writes++;
      _knownCount = _knownCount! + (replacing ? 0 : 1);
      _knownBytes = _knownBytes! + bytes.lengthInBytes - oldBytes;
      if (_knownCount! > maxEntries || _knownBytes! > maxBytes)
        { await _trim(root); }
    });
  }

  Future<void> forget(String url, {int? expectedEpoch}) async {
    if (!eligible(url)) return;
    final epoch = expectedEpoch ?? _epoch;
    await _serial<void>(() async {
      if (epoch != _epoch) return;
      await _remove(await _directory(), _key(url));
      invalidations++;
    });
  }

  void invalidate() {
    _epoch++;
    _validated.clear();
  }

  Future<void> clear() async {
    _epoch++;
    await _serial<void>(() async {
      final root = await _directory();
      if (await root.exists()) await root.delete(recursive: true);
      _knownCount = null;
      _knownBytes = null;
      _validated.clear();
      invalidations++;
    });
  }

  Future<void> _remove(Directory root, String key) async {
    _knownCount = null;
    _knownBytes = null;
    for (final suffix in ['json', 'img', 'json.tmp', 'img.tmp']) {
      final file = File('${root.path}/$key.$suffix');
      if (await file.exists()) await file.delete();
    }
  }

  Future<void> _trim(Directory root) async {
    final entries = <({String key, DateTime at, int bytes})>[];
    await for (final file in root.list(followLinks: false)) {
      if (file is! File) continue;
      if (file.path.endsWith('.tmp') || (file.path.endsWith('.img') &&
          !await File(file.path.replaceFirst(RegExp(r'\.img$'), '.json')).exists())) {
        await file.delete(); continue;
      }
      if (!file.path.endsWith('.json')) continue;
      final key = file.uri.pathSegments.last.replaceAll('.json', '');
      try {
        final data = jsonDecode(await file.readAsString()) as Map;
        final expiry = DateTime.parse(data['expires_at'] as String);
        final image = File('${root.path}/$key.img');
        if (expiry.add(const Duration(days: 30)).isBefore(_clock()) || !await image.exists()) { await _remove(root, key); continue; }
        entries.add((key: key, at: await file.lastModified(), bytes: await image.length()));
      } catch (_) { await _remove(root, key); }
    }
    entries.sort((a, b) => a.at.compareTo(b.at));
    var count = entries.length, bytes = entries.fold<int>(0, (sum, entry) => sum + entry.bytes);
    for (final entry in entries) {
      if (count <= maxEntries && bytes <= maxBytes) break;
      await _remove(root, entry.key); count--; bytes -= entry.bytes;
    }
  _knownCount = count;
    _knownBytes = bytes;
  }
}

final publicPhotoDiskCacheProvider = Provider<PublicPhotoDiskCache>((ref) {
  final cache = PublicPhotoDiskCache(origin: Uri.parse(ref.watch(dioProvider).options.baseUrl));
  ref.listen(propertyDataRevisionProvider, (_, __) { cache.invalidate(); });
  return cache;
});
