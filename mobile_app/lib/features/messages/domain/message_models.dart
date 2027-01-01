class MessageInboxPage<T> {
  const MessageInboxPage({required this.items, required this.currentPage,
    required this.lastPage, required this.total, this.unreadCount,
    this.activeAccountSuspension = false});

  final List<T> items;
  final int currentPage;
  final int lastPage;
  final int total;
  final int? unreadCount;
  final bool activeAccountSuspension;
  bool get hasMore => currentPage < lastPage;
}

typedef MessageThreadPage = MessageInboxPage<MessageThreadSummary>;
typedef NotificationPage = MessageInboxPage<AppNotificationItem>;

class MessageThreadSummary {
  const MessageThreadSummary({
    required this.id,
    required this.otherUserId,
    required this.otherUserName,
    required this.unreadCount,
    this.canCallAdvertiser = false,
    this.canSend = true,
    this.blockedByMe = false,
    this.canManageCustomer = false,
    this.leadStage = 'new',
    this.customerStageClassificationV2 = false,
    this.contextThreadId,
    this.reportThreadId,
    this.otherUserAvatarUrl,
    this.propertyId,
    this.propertyTitle,
    this.propertyStatus,
    this.listingPreview,
    this.lastMessagePreview,
    this.lastMessageIsMine = false,
    this.lastMessageAt,
  });

  final int id;
  final int otherUserId;
  final String otherUserName;
  final int unreadCount;
  final bool canCallAdvertiser;
  final bool canSend;
  final bool blockedByMe;
  final bool canManageCustomer;
  final String leadStage;
  final bool customerStageClassificationV2;
  final int? contextThreadId;
  final int? reportThreadId;
  int get reportedId => reportThreadId ?? operationalId;
  int get operationalId => contextThreadId ?? id;
  final String? otherUserAvatarUrl;
  final int? propertyId;
  final String? propertyTitle;
  final String? propertyStatus;
  final MessageListingPreview? listingPreview;
  final String? lastMessagePreview;
  final bool lastMessageIsMine;
  final DateTime? lastMessageAt;

  bool get isPropertyUnavailable =>
      propertyId != null && propertyStatus != null && propertyStatus != 'published';

  factory MessageThreadSummary.fromJson(Map<String, dynamic> json) {
    final other = json['other_user'];
    final otherMap =
        other is Map<String, dynamic> ? other : const <String, dynamic>{};
    return MessageThreadSummary(
      id: _asInt(json['id']) ?? 0,
      otherUserId: _asInt(otherMap['id']) ?? 0,
      otherUserName: otherMap['name']?.toString() ?? 'مستخدم',
      unreadCount: _asInt(json['unread_count']) ?? 0,
      canCallAdvertiser: json['can_call_advertiser'] == true || json['can_call_advertiser'] == 1,
      canSend: json['can_send'] != false,
      blockedByMe: json['blocked_by_me'] == true,
      canManageCustomer: json['can_manage_customer'] == true,
      leadStage: json['lead_stage']?.toString() ?? 'new',
      customerStageClassificationV2: json['customer_stage_classification_v2'] == true,
      contextThreadId: _asInt(json['context_thread_id']),
      reportThreadId: _asInt(json['report_thread_id']),
      otherUserAvatarUrl: _nullable(otherMap['avatar_url']),
      propertyId: _asInt(json['property_id']),
      propertyTitle: _nullable(json['property_title']),
      propertyStatus: _nullable(json['property_status']),
      listingPreview: MessageListingPreview.fromJson(json['listing_preview']),
      lastMessagePreview: _nullable(json['last_message_preview']),
      lastMessageIsMine: json['last_message_is_mine'] == true,
      lastMessageAt: _date(json['last_message_at']),
    );
  }
}

class MessageListingPreview {
  const MessageListingPreview({required this.id, required this.title, this.excerpt, this.thumbnailUrl});

  final int id;
  final String title;
  final String? excerpt;
  final String? thumbnailUrl;

  static MessageListingPreview? fromJson(dynamic value) {
    if (value is! Map) return null;
    final id = _asInt(value['id']);
    if (id == null || id <= 0) return null;
    return MessageListingPreview(id: id, title: _nullable(value['title']) ?? 'العقار',
        excerpt: _nullable(value['excerpt']), thumbnailUrl: _nullable(value['thumbnail_url']));
  }
}

class PrivateMessageItem {
  const PrivateMessageItem({
    required this.id,
    required this.senderUserId,
    required this.senderName,
    required this.body,
    required this.isMine,
    this.listingPreview,
    this.messageType = 'text',
    this.clientMessageId,
    this.createdAt,
  });

  final int id;
  final int senderUserId;
  final String senderName;
  final String body;
  final bool isMine;
  final String messageType;
  final MessageListingPreview? listingPreview;
  final String? clientMessageId;

  bool get isCallStarted => messageType == 'call_started';
  final DateTime? createdAt;

  factory PrivateMessageItem.fromJson(Map<String, dynamic> json) {
    return PrivateMessageItem(
      id: _asInt(json['id']) ?? 0,
      senderUserId: _asInt(json['sender_user_id']) ?? 0,
      senderName: json['sender_name']?.toString() ?? 'مستخدم',
      body: json['body']?.toString() ?? '',
      isMine: json['is_mine'] == true || json['is_mine'] == 1,
      messageType: json['message_type']?.toString() ?? 'text',
      listingPreview: MessageListingPreview.fromJson(json['listing_preview']),
      clientMessageId: _nullable(json['client_message_id']),
      createdAt: _date(json['created_at']),
    );
  }
}


class ExternalCallStart {
  const ExternalCallStart({required this.phone, required this.message});

  final String phone;
  final PrivateMessageItem message;

  factory ExternalCallStart.fromJson(Map<String, dynamic> json) {
    final message = json['message'];
    if (message is! Map<String, dynamic>) {
      throw StateError('Invalid external call response.');
    }
    return ExternalCallStart(
      phone: json['phone']?.toString() ?? '',
      message: PrivateMessageItem.fromJson(message),
    );
  }
}

class MessageThreadDetails {
  const MessageThreadDetails({
    required this.thread,
    required this.messages,
    this.hasMore = false,
    this.nextBeforeId,
  });

  final MessageThreadSummary thread;
  final List<PrivateMessageItem> messages;
  final bool hasMore;
  final int? nextBeforeId;

  factory MessageThreadDetails.fromJson(Map<String, dynamic> json) {
    final threadJson = json['thread'];
    final rows = json['messages'] as List<dynamic>? ?? const <dynamic>[];
    final pagination = json['pagination'];
    final paginationMap = pagination is Map<String, dynamic>
        ? pagination
        : const <String, dynamic>{};
    if (threadJson is! Map<String, dynamic>) {
      throw StateError('Invalid message thread response.');
    }
    return MessageThreadDetails(
      thread: MessageThreadSummary.fromJson(threadJson),
      messages: rows
          .whereType<Map<String, dynamic>>()
          .map(PrivateMessageItem.fromJson)
          .toList(growable: false),
      hasMore: paginationMap['has_more'] == true,
      nextBeforeId: _asInt(paginationMap['next_before_id']),
    );
  }
}

class AppNotificationItem {
  const AppNotificationItem({
    required this.id,
    required this.type,
    required this.title,
    required this.isRead,
    this.body,
    this.entityType,
    this.entityId,
    this.data = const <String, dynamic>{},
    this.createdAt,
  });

  final int id;
  final String type;
  final String title;
  final String? body;
  final String? entityType;
  final int? entityId;
  final Map<String, dynamic> data;
  final bool isRead;
  final DateTime? createdAt;

  bool get isPlatformNotification => type != 'message_received';

  bool isRecentPlatformNotification(DateTime now) => isPlatformNotification &&
      (createdAt == null || !createdAt!.isBefore(now.subtract(const Duration(days: 7))));

  AppNotificationItem withReadReceipt() => isRead ? this : AppNotificationItem(
    id: id, type: type, title: title, isRead: true, body: body,
    entityType: entityType, entityId: entityId, data: data, createdAt: createdAt,
  );

  int? get bookingId => _asInt(data['booking_id']);
  int? get messageThreadId => _asInt(data['message_thread_id']);
  int? get agreementId => _asInt(data['agreement_id']);
  int? get rentalContractId => _asInt(data['rental_contract_id']);
  int? get supportTaskId => _asInt(data['task_id']);
  bool get isReceivableReminder =>
      type == 'platform_receivable_reminder' && entityType == 'property_platform_receivable';
  int? get reminderSupportCaseId =>
      isReceivableReminder ? _asInt(data['support_case_id']) : null;
  bool get isListingReviewDecision => const {
    'listing_duplicate_rejected', 'listing_returned_for_correction', 'listing_rejected',
  }.contains(type) && entityType == 'property' && entityId != null;
  int? get previousPropertyId {
    if (type != 'listing_duplicate_rejected' && type != 'listing_returned_for_correction') return null;
    final id = _asInt(data['previous_property_id']);
    return id != null && id > 0 && id != entityId ? id : null;
  }

  factory AppNotificationItem.fromJson(Map<String, dynamic> json) {
    final rawData = json['data'];
    final data = rawData is Map<String, dynamic>
        ? rawData
        : rawData is Map
            ? Map<String, dynamic>.from(rawData)
            : const <String, dynamic>{};
    return AppNotificationItem(
      id: _asInt(json['id']) ?? 0,
      type: json['type']?.toString() ?? '',
      title: json['title']?.toString() ?? '',
      body: _nullable(json['body']),
      entityType: _nullable(json['entity_type']),
      entityId: _asInt(json['entity_id']),
      data: data,
      isRead: json['read_at'] != null,
      createdAt: _date(json['created_at']),
    );
  }
}

class ConversationReportSummary {
  const ConversationReportSummary({
    required this.id,
    required this.threadId,
    required this.reporterName,
    required this.reasonCode,
    required this.status,
    this.supportCaseId,
    this.reference,
    this.propertyTitle,
    this.createdAt,
  });

  final int id;
  final int threadId;
  final int? supportCaseId;
  final String? reference;
  final String reporterName;
  final String reasonCode;
  final String status;
  final String? propertyTitle;
  final DateTime? createdAt;

  factory ConversationReportSummary.fromJson(Map<String, dynamic> json) {
    return ConversationReportSummary(
      id: _asInt(json['id']) ?? 0,
      threadId: _asInt(json['thread_id']) ?? 0,
      supportCaseId: _asInt(json['support_case_id']),
      reference: _nullable(json['reference']),
      reporterName: json['reporter_name']?.toString() ?? 'مستخدم',
      reasonCode: json['reason_code']?.toString() ?? 'other',
      status: json['status']?.toString() ?? 'open',
      propertyTitle: _nullable(json['property_title']),
      createdAt: _date(json['created_at']),
    );
  }
}

class ReportedConversationContent {
  const ReportedConversationContent({
    required this.report,
    required this.messages,
    this.evidenceStatus,
    this.evidenceMode,
    this.evidencePropertyTitle,
    this.reportedAt,
  });
  final ConversationReportSummary report;
  final List<PrivateMessageItem> messages;
  final String? evidenceStatus;
  final String? evidenceMode;
  final String? evidencePropertyTitle;
  final DateTime? reportedAt;

  factory ReportedConversationContent.fromJson(Map<String, dynamic> json) {
    final reportJson = json['report'];
    final rows = json['messages'] as List<dynamic>? ?? const <dynamic>[];
    final evidence = json['evidence'];
    final listing = evidence is Map ? evidence['listing'] : null;
    if (reportJson is! Map<String, dynamic>) {
      throw StateError('Invalid reported conversation response.');
    }
    return ReportedConversationContent(
      report: ConversationReportSummary.fromJson(reportJson),
      evidenceStatus: evidence is Map ? _nullable(evidence['status']) : null,
      evidenceMode: evidence is Map ? _nullable(evidence['mode']) : null,
      evidencePropertyTitle: listing is Map ? _nullable(listing['title']) : null,
      reportedAt: evidence is Map ? _date(evidence['reported_at']) : null,
      messages: rows.whereType<Map<String, dynamic>>().map((row) {
        return PrivateMessageItem(
          id: _asInt(row['id']) ?? 0,
          senderUserId: _asInt(row['sender_user_id']) ?? 0,
          senderName: row['sender_name']?.toString() ?? 'مستخدم',
          body: row['body']?.toString() ?? '',
          isMine: false,
          createdAt: _date(row['created_at']),
        );
      }).toList(growable: false),
    );
  }
}

int? _asInt(dynamic value) {
  if (value is int) {
    return value;
  }
  if (value is num) {
    return value.toInt();
  }
  return int.tryParse(value?.toString() ?? '');
}

String? _nullable(dynamic value) {
  final text = value?.toString().trim();
  return text == null || text.isEmpty ? null : text;
}

DateTime? _date(dynamic value) {
  final text = value?.toString();
  return text == null ? null : DateTime.tryParse(text);
}
