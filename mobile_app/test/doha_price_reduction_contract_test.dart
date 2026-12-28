import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:real_estate_mobile/features/account/data/auth_repository.dart';
import 'package:real_estate_mobile/features/properties/data/property_repository.dart';
import 'package:real_estate_mobile/features/properties/domain/property_details.dart';
import 'package:real_estate_mobile/features/properties/domain/property_price_reduction.dart';

Map<String, dynamic> previewJson({int id = 42, double next = 90000}) => {
  'preview_id': 'opaque-local-preview-$next',
  'operation_id': 'a2900000-0000-4000-8000-000000090000',
  'sai_term_id': 17,
  'expires_at': '2099-12-28T00:10:00Z',
  'property_id': id,
  'currency': 'YER',
  'purpose': 'sale',
  'current_price': 100000,
  'new_price': next,
  'before': {'total_sai': 5000, 'platform_share': 500},
  'after': {'total_sai': 4500, 'platform_share': 450},
};

Map<String, dynamic> reducedListing({double current = 90000}) => {
  'id': 42,
  'title': 'حسابي',
  'purpose': 'sale',
  'currency': 'YER',
  'price': current,
  'display_price': current,
  'previous_price': 100000,
  'previous_display_price': 100000,
  'is_owner': true,
  'can_reduce_price': true,
  'status': 'published',
  'availability_status': 'available',
};

Map<String, dynamic> receiptJson(
  PropertyPriceReduction q, {
  bool replayed = false,
  double current = 90000,
}) => {
  'saved': true,
  'operation_id': q.operationId,
  'replayed': replayed,
  'applied_price': q.newPrice,
  'property': reducedListing(current: current),
};

class _Credentials implements AuthRepository {
  @override
  Future<Options> requiredAuthOptions() async =>
      Options(headers: {'Authorization': 'Bearer local-test-only'});
  @override
  dynamic noSuchMethod(Invocation invocation) => throw UnimplementedError();
}

class _Transport implements HttpClientAdapter {
  final calls = <RequestOptions>[];
  final replies = <Map<String, dynamic>>[];
  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? requestStream,
    Future<void>? cancelFuture,
  ) async {
    calls.add(options);
    return ResponseBody.fromString(
      jsonEncode({'data': replies.removeAt(0)}),
      200,
      headers: {
        Headers.contentTypeHeader: [Headers.jsonContentType],
      },
    );
  }

  @override
  void close({bool force = false}) {}
}

void main() {
  test(
    'price inputs preserve cents and reject rounding, exponent and invalid grouping',
    () {
      for (final input in ['90,000.25', '٩٠٬٠٠٠٫٢٥', '۹۰٬۰۰۰٫۲۵']) {
        expect(ListingPriceAmount.parse(input)?.text, '90000.25');
      }
      expect(
        ListingPriceAmount.parse('9999999999999.99')?.text,
        '9999999999999.99',
      );
      for (final input in [
        '0',
        '-1',
        '1e4',
        '1.001',
        '9,00',
        '10000000000000',
        'NaN',
        '1..2',
      ]) {
        expect(ListingPriceAmount.parse(input), isNull, reason: input);
      }
    },
  );

  test(
    'only a scoped saved receipt closes the operation; old retry preserves newer price',
    () {
      final q = PropertyPriceReduction.fromJson(previewJson());
      expect(q.toSaveRequest(), {'preview_id': q.previewId});
      final saved = PropertyPriceReductionReceipt.fromJson(receiptJson(q), q);
      expect(saved.property.previousDisplayPrice, 100000);
      expect(saved.property.toSummary().previousPrice, 100000);
      final retry = PropertyPriceReductionReceipt.fromJson(
        receiptJson(q, replayed: true, current: 80000),
        q,
      );
      expect(retry.appliedPrice, 90000);
      expect(retry.property.price, 80000);
      for (final change in [
        {'saved': false},
        {'operation_id': 'another-operation'},
        {'replayed': null},
        {'applied_price': 80000},
        {
          'property': {...reducedListing(), 'is_owner': false},
        },
        {
          'property': {...reducedListing(), 'id': 7},
        },
        {
          'property': {...reducedListing(), 'currency': 'USD'},
        },
        {'property': reducedListing(current: 95000)},
      ]) {
        expect(
          () => PropertyPriceReductionReceipt.fromJson({
            ...receiptJson(q),
            ...change,
          }, q),
          throwsFormatException,
        );
      }
      expect(PropertyDetails.fromJson({'id': 42}).canReducePrice, isFalse);
    },
  );

  test('malformed quote and charge amounts cannot authorize confirmation', () {
    for (final change in [
      {'new_price': 100000},
      {'new_price': 0},
      {'current_price': double.nan},
      {'preview_id': ''},
      {'operation_id': ''},
      {'purpose': 'unknown'},
      {'sai_term_id': null},
      {'expires_at': 'not-a-date'},
      {
        'before': {'total_sai': 100, 'platform_share': 101},
      },
    ]) {
      expect(
        () => PropertyPriceReduction.fromJson({...previewJson(), ...change}),
        throwsFormatException,
      );
    }
  });

  test(
    'repository uses Doha routes, auth and exactly the same preview for retries',
    () async {
      final transport = _Transport();
      final dio = Dio(BaseOptions(baseUrl: 'https://aqariye.com/api'))
        ..httpClientAdapter = transport;
      final repository = PropertyRepository(dio, _Credentials());
      final q = PropertyPriceReduction.fromJson(previewJson());
      transport.replies.addAll([
        previewJson(),
        receiptJson(q),
        receiptJson(q, replayed: true),
      ]);
      final received = await repository.quotePriceReduction(42, '90000.00');
      await repository.reducePrice(42, received);
      final replay = await repository.reducePrice(42, received);
      expect(replay.replayed, isTrue);
      expect(transport.calls.map((r) => r.uri.host).toSet(), {'aqariye.com'});
      expect(transport.calls.map((r) => r.method), ['POST', 'PATCH', 'PATCH']);
      expect(
        transport.calls.first.path,
        '/properties/42/price-reduction/quote',
      );
      expect(transport.calls.first.data, {'new_price': '90000.00'});
      expect(transport.calls[1].data, {'preview_id': q.previewId});
      expect(transport.calls[2].data, transport.calls[1].data);
      expect(
        transport.calls.every(
          (r) => r.headers['Authorization'] == 'Bearer local-test-only',
        ),
        isTrue,
      );
      await expectLater(
        repository.reducePrice(7, received),
        throwsFormatException,
      );
      expect(transport.calls.length, 3);
      dio.close(force: true);
    },
  );
}
