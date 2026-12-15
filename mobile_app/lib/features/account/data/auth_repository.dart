import 'dart:async';

import '../../../core/offline/offline_http.dart' show offlineRequestIdentity;
import '../../../core/offline/offline_store.dart';
import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/local/stage5_device_store.dart';
import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/network/api_client.dart';
import '../domain/auth_user.dart';
import '../domain/registration_terms.dart';
import 'android_restore_bridge.dart';

final authRepositoryProvider = Provider<AuthRepository>((ref) {
  return AuthRepository(ref.watch(dioProvider), offlineStore: ref.watch(offlineStoreProvider));
});

final registrationTermsProvider = FutureProvider.autoDispose<RegistrationTerms?>((ref) {
  final cancel = CancelToken();
  ref.onDispose(cancel.cancel);
  return ref.watch(authRepositoryProvider).registrationTerms(cancelToken: cancel);
});

bool needsCurrentRegistrationTerms(Object error) => error is DioException &&
    error.response?.data is Map && const {'registration_terms_changed', 'registration_terms_required'}
      .contains((error.response!.data as Map)['code']);

class AuthRepository {
  AuthRepository(this._dio, {
    OfflineStore? offlineStore,
    AndroidRestoreBridge androidRestore = const AndroidRestoreBridge(),
  }) : _offlineStore = offlineStore,
       _androidRestore = androidRestore;

  final OfflineStore? _offlineStore;
  final AndroidRestoreBridge _androidRestore;

  final Dio _dio;
  CancelToken _sessionReads = CancelToken();
  Future<void>? _pendingRestoreRevocations;
  bool _restoredFromSnapshot = false;
  bool get restoredFromSnapshot => _restoredFromSnapshot;
  final _store = Stage6SecureSessionStore.instance;

  void _requireSession(int epoch) {
    if (_store.sessionEpoch != epoch) throw StateError('ACCOUNT_CHANGED');
  }

  Future<AuthUser?> restoreSession() async {
    if (AndroidRestoreBridge.enabledOnDevice) unawaited(flushAndroidRestoreRevocations());
    final epoch = _store.sessionEpoch;
    final token = await _store.readToken();
    _requireSession(epoch);
    if (token == null) return null;
    try {
      final response = await _dio.get<Map<String, dynamic>>(
        '/auth/me',
        options: _bearer(token),
        cancelToken: _sessionReads,
      );
      _requireSession(epoch);
      final user = _userFromData(response.data);
      _restoredFromSnapshot = response.extra['offline_snapshot'] == true;
      return user;
    } on DioException catch (error) {
      _requireSession(epoch);
      if (error.response?.statusCode == 401 ||
          error.response?.statusCode == 403) {
        await _store.deleteTokenIfMatches(token);
        _requireSession(epoch);
        _store.beginSessionChange();
        unawaited(_androidRestore.clear());
        try { await _offlineStore?.clear('http_snapshots'); } catch (_) {}
        return null;
      }
      rethrow;
    }
  }

  static const _restorePath = '/auth/android-restore';

  Options _restoreOptions([String? token]) => Options(
    headers: token == null ? null : {'Authorization': 'Bearer $token'},
    followRedirects: false,
    sendTimeout: const Duration(seconds: 8),
    receiveTimeout: const Duration(seconds: 8),
  );

  Future<void> flushAndroidRestoreRevocations() {
    return _pendingRestoreRevocations ??= _flushRestoreRevocations()
        .whenComplete(() => _pendingRestoreRevocations = null);
  }

  Future<void> _flushRestoreRevocations() async {
    try {
      if (Uri.tryParse(_dio.options.baseUrl)?.scheme != 'https') return;
      for (final proof in await _androidRestore.pendingRevocations()) {
        await _dio.post<void>('$_restorePath/revocation', options: _restoreOptions(),
          data: {'revocation': proof},
        );
        await _androidRestore.confirmRevocation(proof);
      }
    } catch (_) {
      // The revocation remains queued locally for the next connected launch.
    }
  }

  Future<AuthUser?> restoreAndroidSession(bool Function() stillGuest) async {
    final epoch = _store.sessionEpoch;
    bool current() => _store.sessionEpoch == epoch && stillGuest();
    String? issuedToken;
    var accepted = false;
    try {
      if (Uri.tryParse(_dio.options.baseUrl)?.scheme != 'https' ||
          !await _androidRestore.canRestore() || !current() ||
          await _store.readToken() != null || !current()) {
        return null;
      }
      final start = await _dio.post<Map<String, dynamic>>(
        '$_restorePath/verification/options', options: _restoreOptions(),
      );
      final data = start.data?['data'];
      if (!current() || data is! Map<String, dynamic> ||
          data['options'] is! String || data['challenge_id'] is! String) {
        return null;
      }
      final response = await _androidRestore.retrieve(data['options'] as String);
      if (response == null || !current()) return null;
      final verified = await _dio.post<Map<String, dynamic>>(
        '$_restorePath/verification',
        options: _restoreOptions(),
        data: {'challenge_id': data['challenge_id'], 'credential': response},
      );
      final body = verified.data?['data'];
      if (body is Map<String, dynamic> && body['token'] is String) {
        issuedToken = body['token'] as String;
      }
      if (!current() || await _store.readToken() != null || !current()) {
        return null;
      }
      final result = await _acceptLoginResponse(verified.data, epoch);
      if (!current()) return null;
      accepted = true;
      return result.user;
    } on DioException catch (error) {
      if (current() && error.requestOptions.path == '$_restorePath/verification' &&
          error.response?.statusCode == 422) {
        unawaited(_androidRestore.clear());
      }
      return null;
    } on StateError {
      return null;
    } finally {
      if (!accepted && issuedToken != null) {
        unawaited(_discardRestoredSession(issuedToken));
      }
    }
  }

  Future<void> _discardRestoredSession(String token) async {
    try {
      await _store.deleteTokenIfMatches(token);
    } catch (_) {}
    try {
      await _dio.post<void>('/auth/logout', options: _restoreOptions(token));
    } catch (_) {
      // A losing restore must never replace the manually authenticated session.
    }
  }

  Future<void> enrollAndroidRestore(bool Function() stillSignedIn) async {
    final epoch = _store.sessionEpoch;
    bool current() => _store.sessionEpoch == epoch && stillSignedIn();
    if (Uri.tryParse(_dio.options.baseUrl)?.scheme != 'https' ||
        !await _androidRestore.canEnroll() || !current()) {
      return;
    }
    final token = await _store.readToken();
    if (token == null || !current()) return;
    final options = _restoreOptions(token);
    final start = await _dio.post<Map<String, dynamic>>(
      '$_restorePath/enrollment/options', options: options,
    );
    final data = start.data?['data'];
    if (!current() || data is! Map<String, dynamic> || data['eligible'] != true) {
      return;
    }
    Object? revocation = data['revocation'];
    if (data['registered'] != true) {
      if (data['options'] is! String || data['challenge_id'] is! String) return;
      final response = await _androidRestore.create(data['options'] as String);
      if (response == null || !current()) return;
      final accepted = await _dio.post<Map<String, dynamic>>('$_restorePath/enrollment', options: options,
        data: {'challenge_id': data['challenge_id'], 'credential': response},
      );
      final enrollment = accepted.data?['data'];
      if (enrollment is Map<String, dynamic>) revocation = enrollment['revocation'];
    }
    if (revocation is! String) return;
    if (!current() || !await _androidRestore.markSynced(revocation)) {
      await _androidRestore.queueRevocation(revocation);
    }
    unawaited(flushAndroidRestoreRevocations());
  }

  Future<RegistrationTerms?> registrationTerms({CancelToken? cancelToken}) async {
    try {
      final response = await _dio.get<Map<String, dynamic>>('/auth/registration-terms',
        queryParameters: {'locale': 'ar'}, cancelToken: cancelToken);
      final data = response.data!['data'];
      return data == null ? null : RegistrationTerms.fromJson(Map<String, dynamic>.from(data as Map));
    } on DioException catch (error) {
      if (error.response?.statusCode == 404) return null;
      rethrow;
    }
  }

  Future<WhatsAppAuthPending> startWhatsApp({required String phone, String? name, RegistrationTerms? registrationTerms}) async {
    final epoch = _store.beginSessionChange();
    final response = await _dio.post<Map<String, dynamic>>(
      '/auth/whatsapp/start',
      data: {
        'intent': name?.trim().isNotEmpty == true ? 'continue' : 'login',
        'phone': phone.trim(),
        if (name?.trim().isNotEmpty == true) 'name': name!.trim(),
        ...?registrationTerms?.acceptedPayload(),
      },
    );
    _requireSession(epoch);
    final data = response.data?['data'];
    if (data is! Map<String, dynamic>) {
      throw StateError('Invalid WhatsApp authentication response.');
    }
    return WhatsAppAuthPending(
      phone: data['phone']?.toString() ?? phone.trim(),
      name: name,
      isNewAccount: data['is_new_account'] == true || data['is_new_account'] == 1,
      debugCode: _nullableText(data['debug_code']),
      registrationTerms: registrationTerms,
    );
  }

  Future<AuthResult> verifyWhatsApp(
      WhatsAppAuthPending pending, String code) async {
    final epoch = _store.beginSessionChange();
    if (pending.isEmail) {
      final response = await _dio.post<Map<String, dynamic>>('/auth/email/login', data: {
        'email': pending.email, 'code': code.trim(), if (pending.name != null) 'name': pending.name!.trim(),
        ...?pending.registrationTerms?.acceptedPayload(),
      });
      return _acceptLoginResponse(response.data, epoch);
    }
    final legacyKey = await Stage5DeviceStore.instance.ownerKey();
    _requireSession(epoch);
    final response = await _dio.post<Map<String, dynamic>>(
      '/auth/whatsapp/verify',
      data: {
        'phone': pending.phone,
        if (pending.name != null) 'name': pending.name!.trim(),
        'code': code.trim(),
        'legacy_owner_key': legacyKey,
        ...?pending.registrationTerms?.acceptedPayload(),
      },
    );
    return _acceptLoginResponse(response.data, epoch);
  }

  Future<WhatsAppAuthPending> startEmail({required String email, String? name, RegistrationTerms? registrationTerms}) async {
    final epoch = _store.beginSessionChange();
    final response = await _dio.post<Map<String, dynamic>>('/auth/email/start', data: {
      'intent': name?.trim().isNotEmpty == true ? 'continue' : 'login',
      'email': email.trim(), if (name?.trim().isNotEmpty == true) 'name': name!.trim(),
      ...?registrationTerms?.acceptedPayload(),
    });
    _requireSession(epoch);
    final data = response.data?['data'];
    if (data is! Map<String, dynamic>) throw StateError('Invalid email authentication response.');
    return WhatsAppAuthPending(phone: '', email: data['email']?.toString() ?? email.trim(), name: name,
      isNewAccount: false, debugCode: _nullableText(data['debug_code']), registrationTerms: registrationTerms);
  }

  Future<void> requestEmailVerification() async {
    final epoch = _store.sessionEpoch;
    await _dio.post<void>('/auth/email/request', options: await requiredAuthOptions());
    _requireSession(epoch);
  }

  Future<AuthUser> verifyEmail(String code) async {
    final epoch = _store.sessionEpoch;
    final response = await _dio.post<Map<String, dynamic>>('/auth/email/verify',
      data: {'code': code.trim()}, options: await requiredAuthOptions());
    _requireSession(epoch);
    return _checkpointCurrentUser(response.data, epoch);
  }

  Future<AuthResult> register({
    required String name,
    required String email,
    required String phone,
    required String password,
  }) async {
    final epoch = _store.beginSessionChange();
    final legacyKey = await Stage5DeviceStore.instance.ownerKey();
    _requireSession(epoch);
    final response = await _dio.post<Map<String, dynamic>>(
      '/auth/register',
      data: {
        'name': name.trim(),
        'email': email.trim(),
        'phone': phone.trim(),
        'password': password,
        'password_confirmation': password,
        'legacy_owner_key': legacyKey,
      },
    );
    return _acceptLoginResponse(response.data, epoch);
  }

  Future<AuthResult> login({
    required String login,
    required String password,
  }) async {
    final epoch = _store.beginSessionChange();
    final legacyKey = await Stage5DeviceStore.instance.ownerKey();
    _requireSession(epoch);
    final response = await _dio.post<Map<String, dynamic>>(
      '/auth/login',
      data: {
        'login': login.trim(),
        'password': password,
        'legacy_owner_key': legacyKey,
      },
    );
    return _acceptLoginResponse(response.data, epoch);
  }

  Future<void> logout() async {
    final epoch = _store.beginSessionChange();
    final clearingRestore = _androidRestore.clear();
    final token = await _store.readToken();
    try {
      if (token != null && epoch == _store.sessionEpoch) {
        await _dio.post<void>('/auth/logout', options: _bearer(token));
      }
    } finally {
      if (token != null) await _store.deleteTokenIfMatches(token);
      await clearingRestore;
      unawaited(flushAndroidRestoreRevocations());
      await _clearSessionSnapshots(epoch);
    }
  }

  Future<void> clearPrivateAcceptanceSession() async {
    // Native deletion also clears the local push account binding. Delete by
    // key, including a prior session the secure store can no longer decrypt.
    final deletingToken = _store.deleteToken();
    final epoch = _store.sessionEpoch;
    try {
      await deletingToken;
    } finally {
      await _androidRestore.clear();
      await _clearSessionSnapshots(epoch);
    }
    _requireSession(epoch);
  }

  Future<void> _clearSessionSnapshots(int epoch) async {
    // Retained outboxes stay sealed to their own actor.
    if (epoch == _store.sessionEpoch) {
      try { await _offlineStore?.clear('http_snapshots'); } catch (_) {}
    }
  }

  Future<String?> requestPhoneVerification() async {
    final epoch = _store.sessionEpoch;
    final response = await _dio.post<Map<String, dynamic>>(
      '/auth/phone/request',
      data: const <String, dynamic>{},
      options: await requiredAuthOptions(),
    );
    _requireSession(epoch);
    final data = response.data?['data'];
    if (data is Map<String, dynamic>) {
      final code = data['debug_code']?.toString().trim();
      if (code != null && code.isNotEmpty) return code;
    }
    return null;
  }

  Future<AuthUser> verifyPhone(String code) async {
    final epoch = _store.sessionEpoch;
    final response = await _dio.post<Map<String, dynamic>>(
      '/auth/phone/verify',
      data: {'code': code.trim()},
      options: await requiredAuthOptions(),
    );
    _requireSession(epoch);
    return _checkpointCurrentUser(response.data, epoch);
  }

  Future<AuthUser> completeProfile(String name) async {
    final epoch = _store.sessionEpoch;
    final response = await _dio.patch<Map<String, dynamic>>(
      '/auth/profile',
      data: {'name': name.trim()},
      options: await requiredAuthOptions(),
    );
    _requireSession(epoch);
    return _checkpointCurrentUser(response.data, epoch);
  }

  Future<AuthUser> updateProfile({
    String? name,
    String? phone,
    String? email,
  }) async {
    final epoch = _store.sessionEpoch;
    final options = await requiredAuthOptions();
    _requireSession(epoch);
    final response = await _dio.patch<Map<String, dynamic>>(
      '/auth/profile',
      data: {
        if (name != null) 'name': name.trim(),
        if (phone != null) 'phone': phone.trim(),
        if (email != null) 'email': email.trim(),
      },
      options: options,
    );
    _requireSession(epoch);
    return _checkpointCurrentUser(response.data, epoch);
  }

  Future<String?> requestPasswordReset(String login) async {
    final response = await _dio.post<Map<String, dynamic>>(
      '/auth/password/forgot',
      data: {'login': login.trim()},
    );
    final data = response.data?['data'];
    if (data is Map<String, dynamic>) {
      final code = data['debug_code']?.toString().trim();
      if (code != null && code.isNotEmpty) return code;
    }
    return null;
  }

  Future<void> resetPassword({
    required String login,
    required String code,
    required String password,
  }) async {
    final epoch = _store.beginSessionChange();
    final previous = await _store.readToken();
    _requireSession(epoch);
    await _dio.post<void>(
      '/auth/password/reset',
      data: {
        'login': login.trim(),
        'code': code.trim(),
        'password': password,
        'password_confirmation': password,
      },
    );
    _requireSession(epoch);
    if (previous != null) await _store.deleteTokenIfMatches(previous);
    if (_store.sessionEpoch == epoch) unawaited(_androidRestore.clear());
    _requireSession(epoch);
  }

  Future<Options> requiredAuthOptions() async {
    final epoch = _store.sessionEpoch;
    final token = await _store.readToken();
    _requireSession(epoch);
    if (token == null) throw StateError('AUTH_REQUIRED');
    return _bearer(token);
  }

  Future<Options?> optionalAuthOptions() async {
    final epoch = _store.sessionEpoch;
    final token = await _store.readToken();
    _requireSession(epoch);
    return token == null ? null : _bearer(token);
  }

  Future<AuthResult> _acceptLoginResponse(Map<String, dynamic>? body, int epoch) async {
    _requireSession(epoch);
    final data = body?['data'];
    if (data is! Map<String, dynamic>) {
      throw StateError('Invalid authentication response.');
    }
    final token = data['token']?.toString().trim();
    final userData = data['user'];
    if (token == null || token.isEmpty || userData is! Map<String, dynamic>) {
      throw StateError('Invalid authentication response.');
    }
    final user = AuthUser.fromJson(userData);
    if (user.id <= 0) throw StateError('Invalid authentication response.');
    final written = await _store.writeTokenIfCurrent(token, epoch);
    if (!written || epoch != _store.sessionEpoch) {
      await _store.deleteTokenIfMatches(token);
      throw StateError('ACCOUNT_CHANGED');
    }
    await _checkpointUser(userData, token, epoch);
    _requireSession(epoch);
    final raw = data['legacy_listings_claimed'];
    final claimed =
        raw is num ? raw.toInt() : int.tryParse(raw?.toString() ?? '') ?? 0;
    return AuthResult(
      user: user,
      legacyListingsClaimed: claimed,
    );
  }

  Future<AuthUser> acceptSubmissionUser(Map<String, dynamic> raw,
      {required int expectedUserId, required int epoch}) async {
    _requireSession(epoch);
    final user = AuthUser.fromJson(raw);
    if (user.id != expectedUserId || user.id <= 0) throw StateError('ACCOUNT_CHANGED');
    final token = await _store.readToken();
    _requireSession(epoch);
    if (token == null) throw StateError('ACCOUNT_CHANGED');
    await _checkpointUser(raw, token, epoch);
    _requireSession(epoch);
    return user;
  }

  Future<AuthUser> _checkpointCurrentUser(Map<String, dynamic>? body, int epoch) async {
    final user = _userFromData(body);
    final data = body?['data'] as Map<String, dynamic>;
    final raw = data['user'] is Map<String, dynamic> ? data['user'] as Map<String, dynamic> : data;
    final token = await _store.readToken();
    _requireSession(epoch);
    if (token != null && user.id > 0) { await _checkpointUser(raw, token, epoch); }
    _requireSession(epoch);
    return user;
  }

  Future<void> _checkpointUser(Map<String, dynamic> user, String token, int epoch) async {
    // A GET started before this authoritative write must not restore older roles.
    _restoredFromSnapshot = false;
    _sessionReads.cancel('Session profile updated');
    _sessionReads = CancelToken();
    final cache = _offlineStore;
    if (cache == null) { return; }
    final request = RequestOptions(path: '/auth/me', baseUrl: _dio.options.baseUrl,
      headers: {'Authorization': 'Bearer $token'}, method: 'GET');
    try {
      await cache.write('http_snapshots', offlineRequestIdentity(request), {
        'body': {'data': Map<String, dynamic>.from(user)}, 'headers': <String, List<String>>{},
        'at': DateTime.now().toIso8601String(), 'semantics': <String, dynamic>{},
      }, private: true, current: () => epoch == _store.sessionEpoch);
    } catch (_) { /* A full device must not invalidate successful online login. */ }
  }

  AuthUser _userFromData(Map<String, dynamic>? body) {
    final data = body?['data'];
    if (data is Map<String, dynamic>) {
      final nested = data['user'];
      if (nested is Map<String, dynamic>) return AuthUser.fromJson(nested);
      return AuthUser.fromJson(data);
    }
    throw StateError('Invalid user response.');
  }

  String? _nullableText(dynamic value) {
    final text = value?.toString().trim();
    return text == null || text.isEmpty ? null : text;
  }

  Options _bearer(String token) => Options(
        headers: {
          'Authorization': 'Bearer $token',
          'Accept': 'application/json',
        },
      );
}

