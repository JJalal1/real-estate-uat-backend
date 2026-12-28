import 'property_details.dart';

/// Exact two-decimal input; formatting must never round an invalid proposal.
class ListingPriceAmount {
  const ListingPriceAmount._(this.cents);
  final int cents;
  String get text =>
      '${cents ~/ 100}.${(cents % 100).toString().padLeft(2, '0')}';
  double get value => cents / 100;

  static ListingPriceAmount? parse(String input) {
    var value = input.trim().replaceAll('٫', '.').replaceAll('٬', ',');
    const arabic = '٠١٢٣٤٥٦٧٨٩', persian = '۰۱۲۳۴۵۶۷۸۹';
    for (var i = 0; i < 10; i++) {
      value = value.replaceAll(arabic[i], '$i').replaceAll(persian[i], '$i');
    }
    if (!RegExp(
      r'^(?:\d{1,13}|\d{1,3}(?:,\d{3}){1,4})(?:\.\d{1,2})?$',
    ).hasMatch(value)) {
      return null;
    }
    final parts = value.replaceAll(',', '').split('.');
    if (parts.first.length > 13) return null;
    final whole = int.tryParse(parts.first);
    if (whole == null) return null;
    final cents =
        whole * 100 +
        (parts.length == 1 ? 0 : int.parse(parts[1].padRight(2, '0')));
    return cents > 0 && cents <= 999999999999999
        ? ListingPriceAmount._(cents)
        : null;
  }
}

class PropertyPriceCharges {
  const PropertyPriceCharges(this.sai, this.platformShare);
  final double sai, platformShare;
  factory PropertyPriceCharges.fromJson(Object? value) {
    if (value is! Map ||
        value['total_sai'] is! num ||
        value['platform_share'] is! num) {
      throw const FormatException('Invalid price charge response');
    }
    final sai = (value['total_sai'] as num).toDouble();
    final platform = (value['platform_share'] as num).toDouble();
    if (!sai.isFinite ||
        !platform.isFinite ||
        sai < 0 ||
        platform < 0 ||
        platform > sai) {
      throw const FormatException('Invalid price charge amount');
    }
    return PropertyPriceCharges(sai, platform);
  }
}

class PropertyPriceReduction {
  const PropertyPriceReduction({
    required this.propertyId,
    required this.previewId,
    required this.operationId,
    required this.currentPrice,
    required this.newPrice,
    required this.currency,
    required this.purpose,
    required this.before,
    required this.after,
    required this.saiTermId,
    required this.expiresAt,
  });

  final int propertyId;
  final String previewId, operationId, currency, purpose;
  final double currentPrice, newPrice;
  final PropertyPriceCharges before, after;
  final int saiTermId;
  final DateTime expiresAt;

  factory PropertyPriceReduction.fromJson(Map<String, dynamic> value) {
    final id = value['property_id'];
    final current = value['current_price'];
    final next = value['new_price'];
    final term = value['sai_term_id'];
    final expiry = value['expires_at'] is String
        ? DateTime.tryParse(value['expires_at'] as String)
        : null;
    if (id is! num ||
        id.toInt() != id ||
        id <= 0 ||
        current is! num ||
        next is! num ||
        !current.isFinite ||
        !next.isFinite ||
        next <= 0 ||
        next >= current ||
        value['preview_id'] is! String ||
        (value['preview_id'] as String).isEmpty ||
        value['operation_id'] is! String ||
        !RegExp(
          r'^[a-fA-F0-9]{8}(?:-[a-fA-F0-9]{4}){3}-[a-fA-F0-9]{12}$',
        ).hasMatch(value['operation_id'] as String) ||
        term is! num ||
        term <= 0 ||
        term.toInt() != term ||
        expiry == null ||
        value['currency'] is! String ||
        !RegExp(
          r'^(?:[A-Z]{3}|YER_NEW)$',
        ).hasMatch(value['currency'] as String) ||
        !const ['sale', 'rent'].contains(value['purpose'])) {
      throw const FormatException('Invalid price preview response');
    }
    return PropertyPriceReduction(
      propertyId: id.toInt(),
      previewId: value['preview_id'] as String,
      operationId: value['operation_id'] as String,
      currentPrice: current.toDouble(),
      newPrice: next.toDouble(),
      currency: value['currency'] as String,
      purpose: value['purpose'] as String,
      saiTermId: term.toInt(),
      expiresAt: expiry,
      before: PropertyPriceCharges.fromJson(value['before']),
      after: PropertyPriceCharges.fromJson(value['after']),
    );
  }

  Map<String, dynamic> toSaveRequest() => {'preview_id': previewId};
}

class PropertyPriceReductionReceipt {
  const PropertyPriceReductionReceipt({
    required this.operationId,
    required this.replayed,
    required this.appliedPrice,
    required this.property,
  });
  final String operationId;
  final bool replayed;
  final double appliedPrice;
  final PropertyDetails property;

  factory PropertyPriceReductionReceipt.fromJson(
    Map<String, dynamic> value,
    PropertyPriceReduction quote,
  ) {
    if (value['saved'] != true ||
        value['operation_id'] != quote.operationId ||
        value['replayed'] is! bool ||
        value['applied_price'] is! num ||
        (value['applied_price'] as num).toDouble() != quote.newPrice ||
        value['property'] is! Map<String, dynamic>) {
      throw const FormatException('Unconfirmed price reduction receipt');
    }
    final property = PropertyDetails.fromJson(
      value['property'] as Map<String, dynamic>,
    );
    if (property.id != quote.propertyId ||
        !property.isOwner ||
        property.currency != quote.currency ||
        property.purpose != quote.purpose) {
      throw const FormatException('Price receipt scope mismatch');
    }
    if (value['replayed'] == false &&
        property.saiCalculationBasis != quote.newPrice) {
      throw const FormatException(
        'Saved property price does not match the operation',
      );
    }
    return PropertyPriceReductionReceipt(
      operationId: quote.operationId,
      replayed: value['replayed'] as bool,
      appliedPrice: (value['applied_price'] as num).toDouble(),
      property: property,
    );
  }
}
