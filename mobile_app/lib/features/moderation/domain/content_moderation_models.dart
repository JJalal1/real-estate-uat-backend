Map<String, dynamic> moderationMap(Object? value) =>
    value is Map ? Map<String, dynamic>.from(value) : <String, dynamic>{};
List<Map<String, dynamic>> moderationRows(Object? value) => value is List
    ? value
        .whereType<Map>()
        .map((row) => Map<String, dynamic>.from(row))
        .toList(growable: false)
    : const [];
List<String> moderationStrings(Object? value) => value is List
    ? value.whereType<String>().toList(growable: false)
    : const [];
int moderationInt(Object? value) => value is int ? value : 0;

const moderationActionLabels = {
  'allow': 'السماح',
  'hide': 'إخفاء العبارات بالنجوم',
  'block': 'منع النص',
  'review': 'مراجعة بشرية',
};
const moderationLanguageLabels = {
  'ar': 'العربية',
  'ar-YE': 'اللهجة اليمنية',
  'en': 'الإنجليزية'
};
const moderationKindLabels = {
  'literal': 'كلمة أو عبارة',
  'regex': 'نمط Regex',
  'exception': 'استثناء مسموح'
};
const moderationPublicFields = {
  'listing': {'title', 'description', 'address', 'rental_conditions'},
  'comment': {'body'},
  'rating': {'comment'},
  'public_name': {'name', 'display_name', 'office_name'},
  'public_text': {'title', 'body', 'description', 'text', 'bio'},
};
bool moderationPublicFieldAllowed(String surface, String field) =>
    moderationPublicFields[surface]?.contains(field) == true ||
    (surface == 'listing' &&
        RegExp(r'^rental_conditions\.[0-7]\.text$').hasMatch(field));

String moderationFieldLabel(String field) {
  final rental =
      RegExp(r'^rental_conditions\.([0-7])\.text$').firstMatch(field);
  if (rental != null) {
    return 'نص شرط الإيجار ${int.parse(rental.group(1)!) + 1}';
  }
  return moderationFieldLabels[field] ?? field;
}

const moderationFieldLabels = {
  'title': 'العنوان',
  'description': 'الوصف',
  'address': 'العنوان الجغرافي',
  'rental_conditions': 'شروط الإيجار',
  'body': 'النص',
  'comment': 'التعليق',
  'name': 'الاسم',
  'display_name': 'اسم العرض',
  'office_name': 'اسم المكتب',
  'text': 'النص',
  'bio': 'النبذة'
};
const moderationStatusLabels = {
  'pending': 'بانتظار المراجعة',
  'approved': 'مسموح بإعادة الإرسال',
  'rejected': 'رُفض النص',
  'applied': 'أعيد الإرسال',
  'blocked': 'مُنع النص'
};
const moderationDecisionReasons = {
  'false_positive': 'تطابق غير مقصود',
  'context_allowed': 'السياق مسموح',
  'policy_violation': 'مخالفة السياسة',
  'insufficient_context': 'السياق غير كافٍ'
};
const moderationViolationSeverityLabels = {
  'minor': 'بسيطة',
  'moderate': 'متوسطة',
  'serious': 'خطيرة',
};

class ModerationSurface {
  const ModerationSurface(
      {required this.key, required this.label, required this.enabled});
  final String key, label;
  final bool enabled;
  factory ModerationSurface.fromJson(Map<String, dynamic> row) =>
      ModerationSurface(
          key: row['key'] as String,
          label: row['label'] as String,
          enabled: row['enabled'] == true);
}

class ModerationCategory {
  const ModerationCategory({required this.key, required this.label});
  final String key, label;
  factory ModerationCategory.fromJson(Map<String, dynamic> row) =>
      ModerationCategory(
          key: row['key'] as String, label: row['label'] as String);
}

class ModerationPolicy {
  const ModerationPolicy(
      {required this.category, required this.surface, required this.action});
  final String category, surface, action;
  factory ModerationPolicy.fromJson(Map<String, dynamic> row) =>
      ModerationPolicy(
          category: row['category'] as String,
          surface: row['surface'] as String,
          action: row['action'] as String);
  Map<String, Object> toJson() =>
      {'category': category, 'surface': surface, 'action': action};
}

class ModerationWorkspace {
  const ModerationWorkspace(
      {required this.revision,
      required this.hardEnabled,
      required this.canRead,
      required this.canManage,
      required this.canReview,
      this.canSimulatePenalties = false,
      this.canManageEnforcement = false,
      required this.surfaces,
      required this.categories,
      required this.policies,
      required this.ruleCount,
      required this.exceptionCount,
      required this.pendingCount});
  final int revision, ruleCount, exceptionCount, pendingCount;
  final bool hardEnabled, canRead, canManage, canReview, canSimulatePenalties;
  final bool canManageEnforcement;
  final List<ModerationSurface> surfaces;
  final List<ModerationCategory> categories;
  final List<ModerationPolicy> policies;
  String categoryLabel(String key) =>
      categories.where((x) => x.key == key).firstOrNull?.label ?? key;
  String surfaceLabel(String key) =>
      surfaces.where((x) => x.key == key).firstOrNull?.label ?? key;
  factory ModerationWorkspace.fromJson(Map<String, dynamic> row) {
    final capabilities = moderationMap(row['capabilities']),
        counts = moderationMap(row['counts']);
    if (row['revision'] is! int ||
        row['surfaces'] is! List ||
        row['categories'] is! List ||
        moderationRows(row['categories']).isEmpty ||
        moderationRows(row['surfaces']).isEmpty ||
        row['policies'] is! List) {
      throw const FormatException('Invalid moderation workspace.');
    }
    return ModerationWorkspace(
        revision: row['revision'] as int,
        hardEnabled: row['hard_enabled'] == true,
        canRead: capabilities['can_read'] == true,
        canManage: capabilities['can_manage'] == true,
        canReview: capabilities['can_review'] == true,
        canSimulatePenalties: capabilities['can_simulate_penalties'] == true,
        canManageEnforcement: capabilities['can_manage_enforcement'] == true,
        surfaces: moderationRows(row['surfaces'])
            .map(ModerationSurface.fromJson)
            .toList(growable: false),
        categories: moderationRows(row['categories'])
            .map(ModerationCategory.fromJson)
            .toList(growable: false),
        policies: moderationRows(row['policies'])
            .map(ModerationPolicy.fromJson)
            .toList(growable: false),
        ruleCount: moderationInt(counts['rules']),
        exceptionCount: moderationInt(counts['exceptions']),
        pendingCount: moderationInt(counts['pending_review']));
  }
}

class ModerationRule {
  const ModerationRule(
      {required this.id,
      required this.key,
      required this.kind,
      required this.category,
      required this.pattern,
      required this.language,
      required this.surfaces,
      required this.enabled,
      required this.evasion,
      this.archivedAt});
  final int id;
  final String key, kind, category, pattern, language;
  final List<String> surfaces;
  final bool enabled, evasion;
  final DateTime? archivedAt;
  factory ModerationRule.fromJson(Map<String, dynamic> row) => ModerationRule(
      id: moderationInt(row['id']),
      key: row['key'] as String,
      kind: row['kind'] as String,
      category: row['category'] as String,
      pattern: row['pattern'] as String,
      language: row['language'] as String,
      surfaces: moderationStrings(row['surfaces']),
      enabled: row['enabled'] == true,
      evasion: row['evasion'] == true,
      archivedAt: DateTime.tryParse('${row['archived_at'] ?? ''}'));
}

class ModerationPage<T> {
  const ModerationPage(
      {required this.items,
      required this.currentPage,
      required this.lastPage,
      required this.total});
  final List<T> items;
  final int currentPage, lastPage, total;
  bool get hasMore => currentPage < lastPage;
  static ModerationPage<T> fromJson<T>(Map<String, dynamic> body, int page,
      T Function(Map<String, dynamic>) decode) {
    final meta = moderationMap(body['meta']);
    if (body['data'] is! List ||
        meta['current_page'] != page ||
        meta['last_page'] is! int ||
        (meta['last_page'] as int) < 1 ||
        meta['total'] is! int) {
      throw const FormatException('Invalid moderation collection.');
    }
    return ModerationPage(
        items: moderationRows(body['data']).map(decode).toList(growable: false),
        currentPage: page,
        lastPage: meta['last_page'] as int,
        total: meta['total'] as int);
  }
}

class ModerationRuleSnapshot {
  const ModerationRuleSnapshot(this.rule, this.revision);
  final ModerationRule rule;
  final int revision;
}

class ModerationEvent {
  const ModerationEvent(
      {required this.id,
      required this.revision,
      required this.surface,
      required this.action,
      required this.status,
      required this.categories,
      required this.fields,
      required this.canReview,
      this.createdAt});
  final int id, revision;
  final String surface, action, status;
  final List<String> categories, fields;
  final bool canReview;
  final DateTime? createdAt;
  factory ModerationEvent.fromJson(Map<String, dynamic> row) {
    final surface = row['surface']?.toString() ?? '';
    // Private automatic results belong only to aggregate statistics. Even an
    // unexpected server response must never turn this page into a chat viewer.
    if (!moderationPublicFields.containsKey(surface)) {
      throw const FormatException('Private or unsupported moderation event.');
    }
    return ModerationEvent(
        id: moderationInt(row['id']),
        revision: moderationInt(row['revision']),
        surface: surface,
        action: row['action'] as String,
        status: row['status'] as String,
        categories: moderationStrings(row['categories']),
        fields: moderationStrings(row['fields'])
            .where((field) => moderationPublicFieldAllowed(surface, field))
            .toList(growable: false),
        canReview: row['can_review'] == true,
        createdAt: DateTime.tryParse('${row['created_at'] ?? ''}'));
  }
}

class ModerationDecisionRecord {
  const ModerationDecisionRecord(
      {required this.id,
      required this.decision,
      required this.reason,
      required this.reviewerId,
      this.createdAt});
  final int id, reviewerId;
  final String decision, reason;
  final DateTime? createdAt;
  factory ModerationDecisionRecord.fromJson(Map<String, dynamic> row) =>
      ModerationDecisionRecord(
          id: moderationInt(row['id']),
          reviewerId: moderationInt(row['reviewer_id']),
          decision: row['decision'] as String,
          reason: row['reason'] as String,
          createdAt: DateTime.tryParse('${row['created_at'] ?? ''}'));
}

class ModerationEventDetail {
  const ModerationEventDetail(this.event, this.pendingFields, this.decisions,
      {required this.previewRedacted});
  final ModerationEvent event;
  final Map<String, String> pendingFields;
  final List<ModerationDecisionRecord> decisions;
  final bool previewRedacted;
  factory ModerationEventDetail.fromJson(Map<String, dynamic> row) {
    final event = ModerationEvent.fromJson(row);
    final fields = moderationMap(row['pending_fields']);
    final redacted = row['preview_redacted'] == true ||
        event.categories.contains('personal_data');
    return ModerationEventDetail(
        event,
        {
          for (final field in fields.entries)
            if (!redacted &&
                moderationPublicFieldAllowed(event.surface, field.key) &&
                field.value is String)
              field.key: field.value as String,
        },
        moderationRows(row['decisions'])
            .map(ModerationDecisionRecord.fromJson)
            .toList(growable: false),
        previewRedacted: redacted);
  }
}

class ModerationStatistics {
  const ModerationStatistics(
      {required this.since,
      required this.until,
      required this.total,
      required this.byAction,
      required this.bySurface,
      required this.byCategory,
      required this.review,
      required this.privateTotal,
      required this.privateByAction});
  final String since, until;
  final int total, privateTotal;
  final Map<String, int> byAction,
      bySurface,
      byCategory,
      review,
      privateByAction;
  factory ModerationStatistics.fromJson(Map<String, dynamic> row) {
    final period = moderationMap(row['period']),
        private = moderationMap(row['private']);
    Map<String, int> counts(Object? rows, String key) => {
          for (final item in moderationRows(rows))
            if (item[key] is String)
              item[key] as String: moderationInt(item['count']),
        };
    return ModerationStatistics(
        since: '${period['since'] ?? ''}',
        until: '${period['until'] ?? ''}',
        total: moderationInt(row['total']),
        byAction: counts(row['by_action'], 'action'),
        bySurface: counts(row['by_surface'], 'surface'),
        byCategory: counts(row['by_category'], 'category'),
        review: {
          for (final item in moderationMap(row['review']).entries)
            item.key: moderationInt(item.value)
        },
        privateTotal: moderationInt(private['total']),
        privateByAction: counts(private['by_action'], 'action'));
  }
}
