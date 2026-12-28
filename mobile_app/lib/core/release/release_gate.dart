import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:url_launcher/url_launcher.dart';

import '../network/api_client.dart';

/// Only official, externally opened Android store destinations may be supplied
/// by release metadata. Reject opaque URI schemes, credentials, arbitrary
/// redirects and URLs with embedded user information.
Uri? verifiedAndroidStoreUri(Object? raw, {String? expectedPackage}) {
  if (raw is! String) return null;
  final uri = Uri.tryParse(raw.trim());
  if (uri == null || uri.userInfo.isNotEmpty || uri.hasFragment) return null;
  final ids = uri.queryParametersAll['id'];
  if (ids == null || ids.length != 1 || ids.single.trim().isEmpty ||
      (expectedPackage != null && ids.single != expectedPackage)) {
    return null;
  }
  if (uri.scheme == 'https' &&
      uri.port == 443 &&
      uri.host.toLowerCase() == 'play.google.com' &&
      uri.path == '/store/apps/details' &&
      uri.queryParameters['id']?.isNotEmpty == true) {
    return uri;
  }
  if (uri.scheme == 'market' &&
      uri.port == 0 &&
      uri.host == 'details' &&
      uri.queryParameters['id']?.isNotEmpty == true &&
      uri.path.isEmpty) {
    return uri;
  }
  return null;
}

/// Only an App Store product or TestFlight invite pinned in the build can
/// become an iOS update destination.
Uri? verifiedIosStoreUri(
  Object? raw, {
  required String expectedAppId,
  required String expectedTestFlightCode,
}) {
  if (raw is! String) return null;
  final uri = Uri.tryParse(raw.trim());
  if (uri == null ||
      uri.scheme != 'https' ||
      uri.port != 443 ||
      uri.authority.contains('@') ||
      uri.hasFragment ||
      uri.hasQuery) {
    return null;
  }

  final segments = uri.pathSegments;
  if (uri.host == 'testflight.apple.com' &&
      RegExp(r'^[A-Za-z0-9]{8}$').hasMatch(expectedTestFlightCode) &&
      segments.length == 2 &&
      segments[0] == 'join' &&
      segments[1] == expectedTestFlightCode) {
    return Uri.https('testflight.apple.com', '/join/$expectedTestFlightCode');
  }

  if (uri.host != 'apps.apple.com' ||
      !RegExp(r'^[1-9][0-9]*$').hasMatch(expectedAppId) ||
      segments.isEmpty) {
    return null;
  }

  final hasStorefront = RegExp(r'^[a-z]{2}$').hasMatch(segments.first);
  final app = hasStorefront ? segments.sublist(1) : segments;
  if ((app.length != 2 && app.length != 3) ||
      app.first != 'app' ||
      app.last != 'id$expectedAppId' ||
      (app.length == 3 && app[1].isEmpty)) {
    return null;
  }

  final storefront = hasStorefront ? '/${segments.first}' : '';
  return Uri.https('apps.apple.com', '$storefront/app/id$expectedAppId');
}

class ReleaseGate extends ConsumerStatefulWidget {
  const ReleaseGate({required this.child, super.key});

  final Widget child;

  @override
  ConsumerState<ReleaseGate> createState() => _ReleaseGateState();
}

class _ReleaseGateState extends ConsumerState<ReleaseGate> {
  static const _package = String.fromEnvironment('APP_PACKAGE_ID',
    defaultValue: 'com.aqer.yemen.uat');
  static const _appleAppId = String.fromEnvironment('APP_STORE_APP_ID');
  static const _testFlightCode = String.fromEnvironment('APP_TESTFLIGHT_INVITE_CODE');
  static const int _buildNumber = int.fromEnvironment(
    'APP_BUILD_NUMBER',
    defaultValue: 1,
  );

  bool _checking = true;
  bool _required = false;
  bool _optionalAvailable = false;
  bool _optionalDismissed = false;
  String? _message;
  Uri? _storeUri;

  @override
  void initState() {
    super.initState();
    Future.microtask(_check);
  }

  Future<void> _check() async {
    final isIos = !kIsWeb && defaultTargetPlatform == TargetPlatform.iOS;
    try {
      final response = await ref.read(dioProvider).get<Map<String, dynamic>>(
        '/release',
        queryParameters: isIos ? const {'platform': 'ios'} : null,
      );
      final data = response.data?['data'];
      if (data is! Map) return;
      if (isIos && data['platform'] != 'ios') return;
      final minimum = _asInt(data['minimum_supported_build']) ?? 1;
      final latest = _asInt(data['latest_build']) ?? minimum;
      final store = isIos
          ? verifiedIosStoreUri(
              data['store_url'],
              expectedAppId: _appleAppId,
              expectedTestFlightCode: _testFlightCode,
            )
          : verifiedAndroidStoreUri(data['store_url'], expectedPackage: _package);
      // An iOS build can't require an update without a usable, pinned destination.
      if (isIos && store == null) return;
      if (!mounted) return;
      setState(() {
        _required = _buildNumber < minimum;
        _optionalAvailable = !_required && _buildNumber < latest;
        _message = data['message']?.toString();
        _storeUri = store;
      });
    } on DioException {
      // A release metadata outage must never lock users out of the app.
    } finally {
      if (mounted) setState(() => _checking = false);
    }
  }

  int? _asInt(dynamic value) =>
      value is num ? value.toInt() : int.tryParse(value?.toString() ?? '');

  @override
  Widget build(BuildContext context) {
    if (_checking) return widget.child;

    if (_required) {
      return AppDirectionality(

        child: Material(
          color: Theme.of(context).scaffoldBackgroundColor,
          child: SafeArea(
            child: Center(
              child: SingleChildScrollView(child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 440),
                child: Padding(
                  padding: const EdgeInsets.all(24),
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      const Icon(Icons.system_update_alt_rounded, size: 54),
                      const SizedBox(height: 18),
                      AppText(
                        'يلزم تحديث عقار',
                        style: Theme.of(context).textTheme.headlineSmall,
                      ),
                      const SizedBox(height: 10),
                      AppText(
                        _message?.trim().isNotEmpty == true
                            ? _message!
                            : 'هذا الإصدار قديم ولا يمكن استخدامه بأمان.',
                        textAlign: TextAlign.center,
                      ),
                      const SizedBox(height: 22),
                      FilledButton.icon(
                        onPressed: _storeUri == null
                            ? _check
                            : () => launchUrl(
                                  _storeUri!,
                                  mode: LaunchMode.externalApplication,
                                ),
                        icon: Icon(
                          _storeUri == null
                              ? Icons.refresh_rounded
                              : Icons.open_in_new_rounded,
                        ),
                        label: AppText(
                          _storeUri == null ? 'إعادة التحقق' : 'تحديث التطبيق',
                        ),
                      ),
                    ],
                  ),
                ),
              )),
            ),
          ),
        ),
      );
    }

    if (!_optionalAvailable || _optionalDismissed || _storeUri == null) {
      return widget.child;
    }

    return Stack(
      fit: StackFit.expand,
      children: [
        widget.child,
        PositionedDirectional(
          top: 0,
          start: 0,
          end: 0,
          child: SafeArea(
            bottom: false,
            child: MaterialBanner(
              leading: const Icon(Icons.system_update_outlined),
              content: AppText(
                _message?.trim().isNotEmpty == true
                    ? _message!
                    : 'يتوفر إصدار أحدث من عقار.',
              ),
              actions: [
                TextButton(
                  onPressed: () => setState(() => _optionalDismissed = true),
                  child: const AppText('لاحقًا'),
                ),
                FilledButton(
                  onPressed: () => launchUrl(
                    _storeUri!,
                    mode: LaunchMode.externalApplication,
                  ),
                  child: const AppText('تحديث'),
                ),
              ],
            ),
          ),
        ),
      ],
    );
  }
}
