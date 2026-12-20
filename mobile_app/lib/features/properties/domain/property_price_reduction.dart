class PropertyPriceReduction {
  const PropertyPriceReduction({
    required this.currentPrice,
    required this.newPrice,
    required this.currency,
    this.saiTermId,
    this.before,
    this.after,
  });

  factory PropertyPriceReduction.fromJson(Map<String, dynamic> json) =>
      PropertyPriceReduction(
        currentPrice: (json['current_price'] as num).toDouble(),
        newPrice: (json['new_price'] as num).toDouble(),
        currency: json['currency'] as String,
        saiTermId: (json['sai_term_id'] as num?)?.toInt(),
        before: PropertyPriceCharges.fromJson(json['before']),
        after: PropertyPriceCharges.fromJson(json['after']),
      );

  final double currentPrice;
  final double newPrice;
  final String currency;
  final int? saiTermId;
  final PropertyPriceCharges? before;
  final PropertyPriceCharges? after;

  Map<String, dynamic> toSaveRequest() => {
        'new_price': newPrice,
        'expected_price': currentPrice,
        'expected_sai_term_id': saiTermId,
      };
}

class PropertyPriceCharges {
  const PropertyPriceCharges(this.sai, this.platformShare);

  static PropertyPriceCharges? fromJson(Object? value) => value is Map
      ? PropertyPriceCharges(
          (value['total_sai'] as num).toDouble(),
          (value['platform_share'] as num).toDouble(),
        )
      : null;

  final double sai;
  final double platformShare;
}
