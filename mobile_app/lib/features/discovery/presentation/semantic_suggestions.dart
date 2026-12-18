import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../core/local/stage6_secure_session_store.dart';
import '../../../core/network/api_client.dart';
import '../../../core/network/api_error_message.dart';
import '../../account/data/auth_repository.dart';
import '../../account/data/auth_controller.dart';
import '../../properties/domain/property_details.dart';

class SemanticSuggestions extends ConsumerStatefulWidget {
  const SemanticSuggestions({
    super.key,
    required this.query,
    required this.filters,
    required this.exclude,
  });
  final String query;
  final Map<String, dynamic> filters;
  final List<int> exclude;

  @override
  ConsumerState<SemanticSuggestions> createState() =>
      _SemanticSuggestionsState();
}

class _SemanticSuggestionsState extends ConsumerState<SemanticSuggestions> {
  CancelToken? _transfer;
  bool _loading = false;
  String? _status;
  List<({PropertySummary property, String reason})> _rows = [];

  void _clear() {
    _transfer?.cancel();
    _transfer = null;
    _loading = false;
    _status = null;
    _rows = [];
  }

  @override
  void didUpdateWidget(covariant SemanticSuggestions oldWidget) {
    super.didUpdateWidget(oldWidget);
    final filtersChanged =
        widget.filters.length != oldWidget.filters.length ||
        widget.filters.entries.any((entry) {
          final previous = oldWidget.filters[entry.key];
          final value = entry.value;
          if (previous is List && value is List) {
            return !listEquals(previous, value);
          }
          return !oldWidget.filters.containsKey(entry.key) || previous != value;
        });
    if (widget.query != oldWidget.query ||
        filtersChanged ||
        !listEquals(widget.exclude, oldWidget.exclude)) {
      _clear();
    }
  }

  @override
  void dispose() {
    _transfer?.cancel('Suggestion panel closed');
    super.dispose();
  }

  Future<void> _load() async {
    if (_loading) return;
    final epoch = Stage6SecureSessionStore.instance.sessionEpoch;
    final transfer = _transfer = CancelToken();
    setState(() {
      _loading = true;
      _rows = [];
      _status = null;
    });
    bool current() =>
        mounted &&
        identical(_transfer, transfer) &&
        !transfer.isCancelled &&
        epoch == Stage6SecureSessionStore.instance.sessionEpoch;
    try {
      final authorization =
          ref.read(authControllerProvider).asData?.value != null
          ? await ref.read(authRepositoryProvider).optionalAuthOptions()
          : null;
      if (!current()) return;
      final response = await ref
          .read(dioProvider)
          .post<Map<String, dynamic>>(
            '/ai/property-matches',
            data: {
              'query': String.fromCharCodes(widget.query.runes.take(120)),
              'filters': widget.filters,
              'exclude': widget.exclude,
              'mode': 'semantic',
            },
            cancelToken: transfer,
            options: (authorization ?? Options()).copyWith(
              receiveTimeout: const Duration(seconds: 16),
            ),
          );
      if (!current()) return;
      final body = response.data!;
      final items = (body['data'] as List)
          .whereType<Map<String, dynamic>>()
          .where((row) => row['match'] == 'semantic');
      setState(() {
        _rows = items
            .map(
              (row) => (
                property: PropertySummary.fromJson(row),
                reason: row['match_reason']?.toString() ?? '',
              ),
            )
            .toList();
        _status = body['meta']?['vector_status'] == 'unavailable'
            ? 'تعذّرت الاقتراحات حسب المعنى. النتائج الحالية ما زالت متاحة.'
            : _rows.isEmpty
            ? 'لم تظهر عقارات إضافية ضمن الفلاتر الحالية.'
            : null;
      });
    } catch (error) {
      if (current()) setState(() => _status = friendlyApiError(error));
    } finally {
      if (current()) {
        setState(() {
          _loading = false;
          _transfer = null;
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(
      authControllerProvider.select((state) => state.asData?.value?.id),
      (_, _) => setState(_clear),
    );
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        TextButton.icon(
          icon: Icon(_loading ? Icons.close : Icons.search_outlined),
          label: Text(
            _loading ? 'إلغاء البحث حسب المعنى' : 'اقترح عقارات حسب المعنى',
          ),
          onPressed: _loading
              ? () {
                  _transfer?.cancel();
                  setState(() {
                    _loading = false;
                    _transfer = null;
                  });
                }
              : _load,
        ),
        if (_status != null) Text(_status!),
        for (final row in _rows)
          ListTile(
            title: Text(row.property.title),
            subtitle: Text(row.reason),
            leading: const Icon(Icons.location_city_outlined),
            onTap: () => context.push(
              '/properties/${row.property.id}',
              extra: row.property,
            ),
          ),
      ],
    );
  }
}
