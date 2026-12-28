import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:url_launcher/url_launcher.dart';

import '../network/api_client.dart';
import '../network/legal_documents.dart';
import '../platform/platform_share.dart';

class PublicPolicyLinks extends StatelessWidget {
  const PublicPolicyLinks({super.key});

  static Future<void> open(BuildContext context, String destination) async {
    final uri = Uri.tryParse(destination);
    if (uri == null) return;
    final location = LegalDocumentLocation.fromUri(uri);
    if (location != null) {
      await Navigator.of(context, rootNavigator: true).push<void>(
        MaterialPageRoute(
          builder: (_) => PublicLegalScreen(location: location),
        ),
      );
      return;
    }
    final isDeletion =
        !uri.hasAuthority &&
        !uri.hasScheme &&
        uri.path == '/account-deletion' &&
        !uri.hasQuery &&
        !uri.hasFragment;
    if (isDeletion && ApiEnvironmentConfig.isAndroidPublicEntry) {
      // Reuse the existing Laravel-account gate and native safety screen.
      // The private website remains behind Google/IAP.
      await context.push('/account-safety');
      return;
    }
    if (isDeletion || isPublicLegalHttps(uri)) {
      try {
        final url = isDeletion ? publicLegalOrigin().resolveUri(uri) : uri;
        if (await launchUrl(url, mode: LaunchMode.inAppBrowserView)) return;
      } catch (_) {
        // The platform may have no browser available.
      }
    }
    if (!context.mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      const SnackBar(content: AppText('تعذّر فتح الصفحة. حاول مرة أخرى.')),
    );
  }

  @override
  Widget build(BuildContext context) => Wrap(
    spacing: 8,
    children: [
      TextButton(
        onPressed: () => open(context, '/legal'),
        child: const AppText('السياسات والمعلومات القانونية'),
      ),
      TextButton(
        onPressed: () => open(context, '/legal/privacy'),
        child: const AppText('سياسة الخصوصية'),
      ),
      TextButton(
        onPressed: () => open(context, '/account-deletion'),
        child: const AppText('طلب حذف الحساب'),
      ),
    ],
  );
}

class FinancialDisclosureLink extends StatelessWidget {
  const FinancialDisclosureLink({super.key});

  @override
  Widget build(BuildContext context) => TextButton(
    onPressed: () =>
        PublicPolicyLinks.open(context, '/legal/financial#calculation'),
    child: const AppText('سياسة السعي والرسوم'),
  );
}

class PublicLegalScreen extends ConsumerStatefulWidget {
  const PublicLegalScreen({super.key, required this.location});

  final LegalDocumentLocation location;

  @override
  ConsumerState<PublicLegalScreen> createState() => _PublicLegalScreenState();
}

class _PublicLegalScreenState extends ConsumerState<PublicLegalScreen> {
  late Future<Object> _content;
  CancelToken? _request;
  final _sectionKeys = <String, GlobalKey>{};
  bool _openedInitialSection = false;

  bool get _english => widget.location.locale == 'en';

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void didUpdateWidget(covariant PublicLegalScreen oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.location.uri != widget.location.uri) _load();
  }

  @override
  void dispose() {
    _request?.cancel();
    super.dispose();
  }

  void _load() {
    _request?.cancel();
    _sectionKeys.clear();
    _openedInitialSection = false;
    final request = _request = CancelToken();
    final repository = ref.read(legalDocumentsRepositoryProvider);
    final location = widget.location;
    _content = location.isIndex
        ? repository.catalog(location.locale, cancelToken: request)
        : repository.document(location, cancelToken: request);
  }

  void _visit(String destination) {
    if (destination.startsWith('#')) {
      _scrollTo(destination.substring(1));
      return;
    }
    final relative = Uri.tryParse(destination);
    if (_english &&
        relative != null &&
        !relative.hasAuthority &&
        LegalDocumentLocation.fromUri(relative) != null &&
        !relative.hasQuery) {
      destination = relative
          .replace(queryParameters: {'locale': 'en'})
          .toString();
    }
    PublicPolicyLinks.open(context, destination);
  }

  void _scrollTo(String section) {
    final target = _sectionKeys[section]?.currentContext;
    if (target == null) return;
    Scrollable.ensureVisible(
      target,
      duration: const Duration(milliseconds: 230),
    );
  }

  Future<void> _share(LegalDocumentMetadata? item) async {
    final uri = item == null
        ? publicLegalOrigin().resolveUri(widget.location.uri)
        : item.url.replace(fragment: widget.location.section);
    if (!uri.hasAuthority ||
        !const {'https', 'http'}.contains(uri.scheme) ||
        uri.origin != publicLegalOrigin().origin) {
      return;
    }
    final text = uri.toString();
    try {
      await PlatformShare.text(text: text, subject: item?.title);
      return;
    } on PlatformException {
      await Clipboard.setData(ClipboardData(text: text));
    } on MissingPluginException {
      await Clipboard.setData(ClipboardData(text: text));
    }
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text(_english ? 'Link copied' : 'نُسخ الرابط')),
    );
  }

  @override
  Widget build(BuildContext context) => Directionality(
    textDirection: _english ? TextDirection.ltr : TextDirection.rtl,
    child: FutureBuilder<Object>(
      future: _content,
      builder: (context, snapshot) {
        final content = snapshot.data;
        final document = content is LegalDocument ? content : null;
        return Scaffold(
          appBar: AppBar(
            title: Text(_english ? 'Aqari policies' : 'سياسات عقاري'),
            actions: [
              if (content != null)
                IconButton(
                  tooltip: _english ? 'Share link' : 'مشاركة الرابط',
                  onPressed: () => _share(document?.metadata),
                  icon: const Icon(Icons.share_outlined),
                ),
            ],
          ),
          body: SafeArea(child: _body(snapshot)),
        );
      },
    ),
  );

  Widget _body(AsyncSnapshot<Object> snapshot) {
    if (snapshot.connectionState != ConnectionState.done) {
      return const Center(child: CircularProgressIndicator());
    }
    if (snapshot.hasError) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(20),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(
                _english
                    ? 'This document could not be opened.'
                    : 'تعذّر فتح هذه الوثيقة.',
              ),
              TextButton(
                onPressed: () => setState(_load),
                child: Text(_english ? 'Retry' : 'أعد المحاولة'),
              ),
              if (!widget.location.isIndex)
                TextButton(
                  onPressed: () => _visit('/legal'),
                  child: Text(_english ? 'All policies' : 'جميع السياسات'),
                ),
            ],
          ),
        ),
      );
    }
    final content = snapshot.data;
    final children = content is LegalDocument
        ? _article(content)
        : _catalog(content as LegalDocumentCatalog);
    final bodyDirection = content is LegalDocument
        ? (content.metadata.locale == 'en'
              ? TextDirection.ltr
              : TextDirection.rtl)
        : (_english ? TextDirection.ltr : TextDirection.rtl);
    return SingleChildScrollView(
      child: Align(
        alignment: Alignment.topCenter,
        child: ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 680),
          child: Padding(
            padding: const EdgeInsetsDirectional.fromSTEB(20, 12, 20, 28),
            child: Directionality(
              textDirection: bodyDirection,
              child: SelectionArea(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: children,
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }

  List<Widget> _catalog(LegalDocumentCatalog docs) {
    final current = {for (final row in docs.current) (row.key, row.version)};
    final previous = docs.archive.where(
      (row) => !current.contains((row.key, row.version)),
    );
    return [
      if (docs.current.isEmpty)
        Text(
          _english
              ? 'There are no published policies yet.'
              : 'لا توجد سياسات منشورة حاليًا.',
        ),
      for (final row in docs.current) _entry(row),
      TextButton(
        onPressed: () => _visit('/account-deletion'),
        child: Text(_english ? 'Request account deletion' : 'طلب حذف الحساب'),
      ),
      if (previous.isNotEmpty)
        ExpansionTile(
          title: Text(_english ? 'Previous versions' : 'الإصدارات السابقة'),
          children: [for (final row in previous) _entry(row)],
        ),
      TextButton(
        onPressed: () => PublicPolicyLinks.open(
          context,
          _english ? '/legal' : '/legal?locale=en',
        ),
        child: Text(_english ? 'العربية' : 'English'),
      ),
    ];
  }

  Widget _entry(LegalDocumentMetadata item) => ListTile(
    contentPadding: EdgeInsets.zero,
    onTap: () => _visit(item.location().uri.toString()),
    title: Text(item.title),
    subtitle: Text('${_english ? 'Version' : 'الإصدار'} ${item.version}'),
  );

  List<Widget> _article(LegalDocument document) {
    final metadata = document.metadata;
    final headings = document.sections.where(
      (part) => part.id != null && part.title != null,
    );
    final section = widget.location.section;
    if (!_openedInitialSection && section != null) {
      _openedInitialSection = true;
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) _scrollTo(section);
      });
    }
    return [
      Semantics(
        header: true,
        child: Text(
          metadata.title,
          style: Theme.of(context).textTheme.headlineSmall,
        ),
      ),
      const SizedBox(height: 8),
      Text('${_english ? 'Version' : 'الإصدار'} ${metadata.version}'),
      Text(
        '${_english ? 'Effective' : 'تاريخ السريان'} ${metadata.effectiveDate}',
      ),
      if (metadata.updatedDate case final updated?)
        Text('${_english ? 'Last updated' : 'آخر تحديث'} $updated'),
      if (headings.isNotEmpty)
        ExpansionTile(
          title: Text(_english ? 'Contents' : 'الفهرس'),
          tilePadding: EdgeInsets.zero,
          children: [
            for (final heading in headings)
              ListTile(
                onTap: () => _scrollTo(heading.id!),
                title: Text(heading.title!),
              ),
          ],
        ),
      for (final part in document.sections) ...[
        if (part.title case final heading?) ...[
          const SizedBox(height: 18),
          Semantics(
            key: part.id == null
                ? null
                : _sectionKeys.putIfAbsent(part.id!, GlobalKey.new),
            header: true,
            child: Text(heading, style: Theme.of(context).textTheme.titleLarge),
          ),
        ],
        for (final paragraph in part.paragraphs)
          Padding(
            padding: const EdgeInsets.only(top: 10),
            child: _paragraph(paragraph),
          ),
      ],
      const SizedBox(height: 16),
      TextButton(
        onPressed: () => _visit('/legal'),
        child: Text(
          _english
              ? 'All policies and previous versions'
              : 'جميع السياسات والإصدارات السابقة',
        ),
      ),
    ];
  }

  Widget _paragraph(List<LegalDocumentLink> parts) => Text.rich(
    TextSpan(
      children: [
        for (final part in parts)
          if (part.url case final url?)
            WidgetSpan(
              alignment: PlaceholderAlignment.baseline,
              baseline: TextBaseline.alphabetic,
              child: Semantics(
                link: true,
                child: InkWell(
                  onTap: () => _visit(url),
                  child: Text(
                    part.text,
                    style: TextStyle(
                      color: Theme.of(context).colorScheme.primary,
                      decoration: TextDecoration.underline,
                    ),
                  ),
                ),
              ),
            )
          else
            TextSpan(text: part.text),
      ],
    ),
  );
}
