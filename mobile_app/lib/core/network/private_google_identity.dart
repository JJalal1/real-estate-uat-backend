import 'package:flutter/widgets.dart';
import 'package:google_sign_in/google_sign_in.dart';

abstract interface class PrivateGoogleIdentity {
  Future<String?> signIn();
  Future<String?> renew();
  Future<void> signOut();
}

class GoogleSignInIdentity implements PrivateGoogleIdentity {
  GoogleSignInIdentity(this.audience);

  final String audience;
  final _sdk = GoogleSignIn.instance;
  static String? _audience;
  static Future<void>? _initialization;

  Future<void> _initialize() {
    if (_audience != null && _audience != audience) {
      return Future.error(StateError('Invalid Google Sign-In audience'));
    }
    _audience = audience;
    return _initialization ??= _sdk.initialize(serverClientId: audience);
  }

  @override
  Future<String?> signIn() async {
    await _initialize();
    if (!_sdk.supportsAuthenticate()) return null;
    return (await _sdk.authenticate()).authentication.idToken;
  }

  @override
  Future<String?> renew() async {
    if (WidgetsBinding.instance.lifecycleState != AppLifecycleState.resumed) {
      return null;
    }
    await _initialize();
    final account = await _sdk.attemptLightweightAuthentication();
    return account?.authentication.idToken;
  }

  @override
  Future<void> signOut() async {
    if (_initialization == null) return;
    await _initialize();
    await _sdk.signOut();
  }
}
