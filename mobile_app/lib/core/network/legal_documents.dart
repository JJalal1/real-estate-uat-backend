import 'dart:convert';

import 'package:crypto/crypto.dart';
import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'api_client.dart';

final _documentPath = RegExp(
  r'^/legal/([a-z-]+)(?:/([A-Za-z0-9][A-Za-z0-9._-]{0,79}))?$',
);
final _sectionId = RegExp(r'^[a-zA-Z0-9][a-zA-Z0-9_-]{0,79}$');
final _obsoleteHosts = RegExp(r'(^|\.)(onrender\.com|supabase\.co)\.?$');

String _legalLocale(String? value) =>
    value == 'en' || value?.startsWith('en-') == true ? 'en' : 'ar';

Uri publicLegalOrigin() {
  if (ApiEnvironmentConfig.isProduction) {
    return ApiEnvironmentConfig.resolveProductionShareOrigin();
  }
  const configured = ApiEnvironmentConfig.configuredShareBaseUrl;
  final api = Uri.parse(ApiEnvironmentConfig.resolveBaseUrl());
  final share = configured.isEmpty ? api : Uri.tryParse(configured);
  if (share != null &&
      (isPublicLegalHttps(share) ||
          (ApiEnvironmentConfig.environment == 'local' &&
              const {
                'localhost',
                '127.0.0.1',
                '10.0.2.2',
                '::1',
              }.contains(share.host) &&
              const {'http', 'https'}.contains(share.scheme) &&
              share.origin == api.origin))) {
    return Uri.parse(share.origin);
  }
  return Uri.https('aqariye.com');
}

bool isPublicLegalHttps(Uri uri) =>
    uri.scheme == 'https' &&
    uri.host.isNotEmpty &&
    uri.userInfo.isEmpty &&
    !_obsoleteHosts.hasMatch(uri.host);

class LegalDocumentLocation {
  const LegalDocumentLocation({
    this.key,
    this.version,
    this.section,
    this.locale = 'ar',
  });

  final String? key;
  final String? version;
  final String? section;
  final String locale;

  bool get isIndex => key == null;

  static LegalDocumentLocation? fromUri(Uri uri) {
    if (uri.hasAuthority &&
        (!isPublicLegalHttps(uri) ||
            uri.origin != publicLegalOrigin().origin)) {
      return null;
    }
    if (!uri.hasAuthority && uri.hasScheme) return null;
    if (uri.hasQuery && !const {'locale=ar', 'locale=en'}.contains(uri.query)) {
      return null;
    }
    if (uri.hasFragment && !_sectionId.hasMatch(uri.fragment)) return null;
    final locale = _legalLocale(uri.queryParameters['locale']);
    final section = uri.hasFragment ? uri.fragment : null;
    if (uri.path == '/legal') {
      // The old index linked to its financial document using an anchor.
      return LegalDocumentLocation(
        key: section == 'financial' ? 'financial' : null,
        locale: locale,
      );
    }
    final match = _documentPath.firstMatch(uri.path);
    if (match == null) return null;
    return LegalDocumentLocation(
      key: match[1],
      version: match[2],
      section: section,
      locale: locale,
    );
  }

  String get path => key == null
      ? '/legal'
      : '/legal/$key${version == null ? '' : '/$version'}';

  Uri get uri => Uri(
    path: path,
    queryParameters: locale == 'en' ? {'locale': 'en'} : null,
    fragment: section,
  );
}

class LegalDocumentMetadata {
  LegalDocumentMetadata._(Map<String, dynamic> row)
    : key = row['key'] as String,
      version = row['version'] as String,
      title = row['title'] as String,
      effectiveDate = _documentDate(row['effective_at'])!,
      updatedDate = _documentDate(row['updated_at']),
      sha256Hash = row['sha256'] as String,
      locale = _legalLocale(row['locale'] as String?),
      url = Uri.parse(row['url'] as String);

  final String key, version, title, sha256Hash, locale;
  final String effectiveDate;
  final String? updatedDate;
  final Uri url;

  LegalDocumentLocation location({String? section}) => LegalDocumentLocation(
    key: key,
    version: version,
    section: section,
    locale: locale,
  );
}

String? _documentDate(Object? value) {
  if (value is! String ||
      value.length < 10 ||
      DateTime.tryParse(value) == null) {
    return null;
  }
  return value.substring(0, 10);
}

typedef LegalDocumentLink = ({String text, String? url});

class LegalDocumentSection {
  LegalDocumentSection._(Map<String, dynamic> row)
    : id = row['id'] as String?,
      title = row['title'] as String?,
      paragraphs = (row['paragraphs'] as List)
          .map(
            (paragraph) => (paragraph as List)
                .map(
                  (part) => (
                    text: part['text'] as String,
                    url: part['url'] as String?,
                  ),
                )
                .toList(growable: false),
          )
          .toList(growable: false);

  final String? id, title;
  final List<List<LegalDocumentLink>> paragraphs;
}

class LegalDocument {
  LegalDocument._(Map<String, dynamic> row)
    : metadata = LegalDocumentMetadata._(row),
      sections = (row['sections'] as List)
          .map(
            (section) => LegalDocumentSection._(
              Map<String, dynamic>.from(section as Map),
            ),
          )
          .toList(growable: false) {
    final text = row['text'] as String;
    if (sha256.convert(utf8.encode(text)).toString() != metadata.sha256Hash ||
        sections.isEmpty) {
      throw const FormatException('Invalid legal document');
    }
  }

  final LegalDocumentMetadata metadata;
  final List<LegalDocumentSection> sections;
}

typedef LegalDocumentCatalog = ({
  List<LegalDocumentMetadata> current,
  List<LegalDocumentMetadata> archive,
});

final legalDocumentsRepositoryProvider = Provider<LegalDocumentsRepository>(
  (ref) => LegalDocumentsRepository(ref.watch(dioProvider)),
);

class LegalDocumentsRepository {
  const LegalDocumentsRepository(this._dio);

  final Dio _dio;

  Future<LegalDocumentCatalog> catalog(
    String locale, {
    CancelToken? cancelToken,
  }) async {
    final response = await _dio.get<Map<String, dynamic>>(
      '/legal-documents',
      queryParameters: {'locale': locale},
      cancelToken: cancelToken,
    );
    List<LegalDocumentMetadata> rows(Object? list) => (list as List)
        .map(
          (row) =>
              LegalDocumentMetadata._(Map<String, dynamic>.from(row as Map)),
        )
        .toList(growable: false);
    return (
      current: rows(response.data!['data']),
      archive: rows(response.data!['archive'] ?? const []),
    );
  }

  Future<LegalDocument> document(
    LegalDocumentLocation location, {
    CancelToken? cancelToken,
  }) async {
    final version =
        location.version ??
        (await catalog(
          location.locale,
          cancelToken: cancelToken,
        )).current.singleWhere((row) => row.key == location.key).version;
    final response = await _dio.get<Map<String, dynamic>>(
      '/legal-documents/${location.key}/$version',
      queryParameters: {'locale': location.locale},
      cancelToken: cancelToken,
    );
    final document = LegalDocument._(
      Map<String, dynamic>.from(response.data!['data'] as Map),
    );
    if (document.metadata.key != location.key ||
        document.metadata.version != version) {
      throw const FormatException('Unexpected legal document');
    }
    return document;
  }
}
