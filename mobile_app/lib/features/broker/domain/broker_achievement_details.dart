import 'broker_models.dart';

class BrokerRatingEntry {
  const BrokerRatingEntry({
    required this.id,
    required this.rating,
    required this.customerName,
    this.comment,
    this.createdAt,
  });
  final int id, rating;
  final String customerName;
  final String? comment;
  final DateTime? createdAt;

  factory BrokerRatingEntry.fromJson(Map<String, dynamic> json) =>
      BrokerRatingEntry(
        id: brokerInt(json['id']),
        rating: brokerInt(json['rating']),
        customerName: json['rater_name']?.toString() ?? 'عميل',
        comment: json['comment']?.toString(),
        createdAt: DateTime.tryParse('${json['created_at'] ?? ''}'),
      );
}

class BrokerRatingSnapshot {
  const BrokerRatingSnapshot({
    required this.average,
    required this.count,
    required this.latest,
  });
  final double average;
  final int count;
  final List<BrokerRatingEntry> latest;

  factory BrokerRatingSnapshot.fromJson(Map<String, dynamic> json) =>
      BrokerRatingSnapshot(
        average: brokerNumber(json['average']),
        count: brokerInt(json['count']),
        latest: brokerRows(
          json['latest'],
        ).map(BrokerRatingEntry.fromJson).toList(growable: false),
      );
}

class BrokerInquiry {
  const BrokerInquiry({
    required this.threadId,
    required this.propertyId,
    required this.propertyTitle,
    required this.customerName,
    required this.body,
    required this.messageId,
    this.createdAt,
  });
  final int threadId, propertyId, messageId;
  final String propertyTitle, customerName, body;
  final DateTime? createdAt;

  factory BrokerInquiry.fromJson(Map<String, dynamic> json) => BrokerInquiry(
    threadId: brokerInt(json['thread_id']),
    propertyId: brokerInt(json['property_id']),
    messageId: brokerInt(json['message_id']),
    propertyTitle: json['property_title']?.toString() ?? 'العقار',
    customerName: json['customer_name']?.toString() ?? 'عميل',
    body: json['body']?.toString() ?? '',
    createdAt: DateTime.tryParse('${json['created_at'] ?? ''}'),
  );
}

class BrokerInquiriesPage {
  const BrokerInquiriesPage({
    required this.items,
    required this.month,
    required this.currentPage,
    required this.lastPage,
  });
  final List<BrokerInquiry> items;
  final String month;
  final int currentPage, lastPage;
  bool get hasMore => currentPage < lastPage;
}
