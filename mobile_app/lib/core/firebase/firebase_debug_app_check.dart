import 'dart:convert';
import 'dart:io';

/// Private UAT uses a pre-registered debug secret. The stock debug factory
/// generates and logs its input secret. This provider exchanges it without
/// logging or persisting either the secret or the proof.
class FirebaseDebugAppCheck {
  FirebaseDebugAppCheck({
    required Future<Map<Object?, Object?>?> Function() loadConfiguration,
    HttpClient Function()? createClient,
    DateTime Function()? now,
  }) : _loadConfiguration = loadConfiguration,
       _createClient = createClient ?? HttpClient.new,
       _now = now ?? DateTime.now;

  static const _deadline = Duration(seconds: 3);
  static final _debugSecret = RegExp(
    r'^[a-fA-F0-9]{8}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{4}-[a-fA-F0-9]{12}$',
  );
  static final _jwt = RegExp(
    r'^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$',
  );
  final Future<Map<Object?, Object?>?> Function() _loadConfiguration;
  final HttpClient Function() _createClient;
  final DateTime Function() _now;
  String? _secret;
  int _revision = 0;
  HttpClient? _client;
  Future<String?>? _pending;
  String? _proof;
  DateTime? _renewAt;

  bool configure(String input) {
    final secret = input.trim();
    if (!_debugSecret.hasMatch(secret)) return false;
    clear();
    _secret = secret;
    return true;
  }

  void clear() {
    _revision++;
    _secret = null;
    _proof = null;
    _renewAt = null;
    _pending = null;
    _client?.close(force: true);
    _client = null;
  }

  Future<String?> proof() {
    final secret = _secret;
    if (secret == null) return Future.value(null);
    final renewAt = _renewAt;
    if (renewAt != null && _now().isBefore(renewAt)) {
      return Future.value(_proof);
    }
    final revision = _revision;
    return _pending ??= _request(secret, revision).whenComplete(() {
      if (revision == _revision) _pending = null;
    });
  }

  Future<String?> _request(String secret, int revision) async {
    HttpClient? client;
    try {
      final config = await _loadConfiguration().timeout(_deadline);
      if (config == null || revision != _revision) return null;
      final project = config['projectId'];
      final app = config['appId'];
      final key = config['apiKey'];
      if (project is! String ||
          !RegExp(r'^[a-z0-9-]{1,63}$').hasMatch(project) ||
          app is! String ||
          !RegExp(r'^1:[0-9]+:(android|ios):[a-fA-F0-9]+$').hasMatch(app) ||
          key is! String ||
          !RegExp(r'^[A-Za-z0-9_-]{20,100}$').hasMatch(key)) {
        return null;
      }
      client = _createClient();
      client.findProxy = (_) => 'DIRECT';
      client.connectionTimeout = _deadline;
      _client = client;
      final started = _now();
      final uri = Uri.https(
        'firebaseappcheck.googleapis.com',
        '/v1/projects/$project/apps/$app:exchangeDebugToken',
        {'key': key},
      );
      final result = await _exchange(
        client,
        uri,
        config,
        secret,
      ).timeout(_deadline);
      if (revision != _revision) return null;
      final token = result?['token'];
      final ttl = result?['ttl'];
      final seconds =
          ttl is String && RegExp(r'^\d+(\.\d{1,9})?s$').hasMatch(ttl)
          ? double.tryParse(ttl.substring(0, ttl.length - 1))
          : null;
      if (token is! String ||
          token.length > 8192 ||
          !_jwt.hasMatch(token) ||
          seconds == null ||
          seconds < 2 ||
          seconds > 604800) {
        return null;
      }
      final lifetime = Duration(milliseconds: (seconds * 1000).floor());
      final buffer = lifetime > const Duration(minutes: 2)
          ? const Duration(minutes: 1)
          : lifetime ~/ 2;
      final renewAt = started.add(lifetime - buffer);
      if (!_now().isBefore(renewAt)) return null;
      _proof = token;
      _renewAt = renewAt;
      return token;
    } catch (_) {
      return null;
    } finally {
      client?.close(force: true);
      if (revision == _revision) {
        _client = null;
        // Coalesce and back off failed exchanges while the API remains usable.
        if (_renewAt == null || !_now().isBefore(_renewAt!)) {
          _proof = null;
          _renewAt = _now().add(const Duration(seconds: 15));
        }
      }
    }
  }

  Future<Map<String, dynamic>?> _exchange(
    HttpClient client,
    Uri uri,
    Map<Object?, Object?> config,
    String secret,
  ) async {
    final request = await client.postUrl(uri);
    request.followRedirects = false;
    request.headers.contentType = ContentType.json;
    final package = config['androidPackage'];
    final certificate = config['androidCert'];
    final bundle = config['iosBundle'];
    if (package is String && certificate is String) {
      request.headers.set('X-Android-Package', package);
      request.headers.set('X-Android-Cert', certificate);
    } else if (bundle is String) {
      request.headers.set('X-Ios-Bundle-Identifier', bundle);
    }
    request.write(jsonEncode({'debugToken': secret}));
    final response = await request.close();
    if (response.statusCode != HttpStatus.ok) return null;
    final bytes = <int>[];
    await for (final chunk in response) {
      if (bytes.length + chunk.length > 16384) return null;
      bytes.addAll(chunk);
    }
    final value = jsonDecode(utf8.decode(bytes));
    return value is Map<String, dynamic> ? value : null;
  }
}
