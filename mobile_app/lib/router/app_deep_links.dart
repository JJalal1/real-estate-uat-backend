import '../core/network/api_client.dart';
import '../core/network/legal_documents.dart';

const String appDeepLinkScheme = 'realestate';
const String appDeepLinkHost = 'app';
const _trustedLegacyShareOrigins =
    String.fromEnvironment('APP_LEGACY_SHARE_ORIGINS');

Uri _shareBase() {
  if (ApiEnvironmentConfig.isProduction) {
    return ApiEnvironmentConfig.resolveProductionShareOrigin();
  }
  const shareBase = ApiEnvironmentConfig.configuredShareBaseUrl;
  if (shareBase.isEmpty) {
    return Uri.parse(ApiEnvironmentConfig.resolveBaseUrl());
  }
  final configured = Uri.parse(shareBase);
  final loopback = ApiEnvironmentConfig.environment == 'local' &&
      {'127.0.0.1', 'localhost', '10.0.2.2', '::1'}.contains(configured.host);
  if (configured.host.isEmpty ||
      configured.userInfo.isNotEmpty ||
      configured.hasQuery ||
      configured.hasFragment ||
      (configured.scheme != 'https' &&
          !(loopback && configured.scheme == 'http'))) {
    throw StateError('APP_SHARE_BASE_URL must be an approved HTTPS origin.');
  }
  return configured;
}

Uri propertyPublicShareLink(int propertyId) {
  _requirePositive(propertyId, 'propertyId');
  final base = _shareBase();
  return base.replace(
      path: '/l/properties/$propertyId', query: null, fragment: null);
}

Uri propertyAppDeepLink(int propertyId) {
  _requirePositive(propertyId, 'propertyId');
  return Uri(
    scheme: appDeepLinkScheme,
    host: appDeepLinkHost,
    path: '/properties/$propertyId',
  );
}

Uri messageThreadAppDeepLink(int threadId) {
  _requirePositive(threadId, 'threadId');
  return Uri(
    scheme: appDeepLinkScheme,
    host: appDeepLinkHost,
    path: '/messages/$threadId',
  );
}

Uri viewingBookingAppDeepLink(int bookingId) {
  _requirePositive(bookingId, 'bookingId');
  return Uri(
    scheme: appDeepLinkScheme,
    host: appDeepLinkHost,
    path: '/bookings/$bookingId',
  );
}

Uri agreementAppDeepLink(int agreementId) {
  _requirePositive(agreementId, 'agreementId');
  return Uri(
    scheme: appDeepLinkScheme,
    host: appDeepLinkHost,
    path: '/agreements/$agreementId',
  );
}

Uri rentalContractAppDeepLink(int contractId) {
  _requirePositive(contractId, 'contractId');
  return Uri(
    scheme: appDeepLinkScheme,
    host: appDeepLinkHost,
    path: '/rental-contracts/$contractId',
  );
}

/// Converts only links owned by this app into an internal GoRouter location.
/// Unknown hosts/schemes are intentionally ignored instead of being rewritten.
String? internalLocationForAppLink(Uri uri) {
  if (uri.scheme == 'https') {
    final legal = LegalDocumentLocation.fromUri(uri);
    if (legal != null) return legal.uri.toString();
  }
  // Only canonical, unambiguous origins and paths may become app routes.
  // Reject credentials, fragments, query-borne tokens and alternate ports.
  if (uri.userInfo.isNotEmpty || uri.hasFragment || uri.hasQuery) return null;
  final isCustomLink = uri.scheme == appDeepLinkScheme &&
      uri.host == appDeepLinkHost &&
      uri.port == 0;
  final isPublicShareLink = uri.scheme == 'https' &&
      uri.pathSegments.length == 3 &&
      uri.pathSegments[0] == 'l' &&
      uri.pathSegments[1] == 'properties' &&
      (uri.origin == _shareBase().origin ||
          _trustedLegacyShareOrigins
              .split(',')
              .map((item) => item.trim())
              .contains(uri.origin));

  if (isPublicShareLink) {
    final id = int.tryParse(uri.pathSegments[2]) ?? 0;
    return id > 0 ? '/properties/$id' : null;
  }
  if (!isCustomLink) return null;

  final segments = uri.pathSegments;
  if (segments.length == 1 && segments.single == 'agreements') {
    return '/messages';
  }
  if (segments.length == 3 &&
      segments[0] == 'broker' &&
      segments[1] == 'deals') {
    final id = int.tryParse(segments[2]) ?? 0;
    return id > 0 ? '/broker/deals/$id' : null;
  }
  if (segments.length == 2) {
    final id = int.tryParse(segments.last) ?? 0;
    if (id <= 0) return null;

    if (segments.first == 'properties') {
      return '/properties/$id';
    }
    if (segments.first == 'advertisers') return '/advertisers/$id';
    if (segments.first == 'messages') {
      return '/messages/$id';
    }
    if (segments.first == 'bookings') {
      return '/messages';
    }
    if (segments.first == 'agreements') {
      return '/agreements/$id';
    }
    if (segments.first == 'rental-contracts') {
      return '/rental-contracts/$id';
    }
  }

  return null;
}

void _requirePositive(int value, String name) {
  if (value <= 0) {
    throw ArgumentError.value(value, name, 'must be positive');
  }
}
