import 'package:dio/dio.dart';

/// A server validation message keeps its original path (including array
/// indices) while pointing at the existing editor field and step.
class ListingValidationError {
  const ListingValidationError(this.path, this.messages);

  final String path;
  final List<String> messages;

  String get field => fieldFor(path);
  int? get step => switch (field) {
        'title' || 'type' || 'purpose' || 'tenure_type' => 0,
        'location' ||
        'address' ||
        'governorate' ||
        'city' ||
        'district' ||
        'neighborhood' ||
        'street' ||
        'land_boundary_geojson' =>
          1,
        'description' ||
        'images' ||
        'area_value' ||
        'area_unit' ||
        'bedrooms' ||
        'bathrooms' ||
        'floor_number' ||
        'unit_number' ||
        'building_reference' ||
        'floors_count' ||
        'units_per_floor' ||
        'shop_openings' ||
        'has_elevator' ||
        'has_parking' ||
        'building_facade' ||
        'rental_conditions' ||
        'parking_spaces' ||
        'street_width_m' ||
        'office_rooms' ||
        'has_separate_majlis' ||
        'has_majlis_bathroom' ||
        'has_yard' ||
        'land_use' ||
        'farm_water_source' ||
        'farm_crop_type' ||
        'section_elevator' =>
          2,
        'price' ||
        'monthly_rent' ||
        'currency' ||
        'contact_phone' ||
        'contact_whatsapp' ||
        'sai' =>
          3,
        _ => null,
      };

  int? get index {
    final parts = path.split('.');
    return parts.length > 1 ? int.tryParse(parts[1]) : null;
  }

  String get label {
    if (field == 'images' && index != null) return 'الصورة ${index! + 1}';
    if (field == 'units_per_floor' && index != null) {
      return 'شقق الدور ${index! + 1}';
    }
    if (field == 'rental_conditions' && index != null) {
      return 'شرط الإيجار ${index! + 1}';
    }
    return labels[field] ?? 'مراجعة الإعلان';
  }

  static const labels = <String, String>{
    'title': 'عنوان الإعلان',
    'type': 'نوع العقار',
    'purpose': 'الغرض',
    'tenure_type': 'نوع الملكية',
    'location': 'موقع العقار',
    'address': 'عنوان العقار',
    'governorate': 'المحافظة',
    'city': 'المدينة',
    'district': 'المديرية',
    'neighborhood': 'الحي',
    'street': 'الشارع',
    'land_boundary_geojson': 'حدود الأرض',
    'description': 'وصف العقار',
    'images': 'صور الإعلان',
    'area_value': 'المساحة',
    'area_unit': 'وحدة المساحة',
    'bedrooms': 'غرف النوم',
    'bathrooms': 'الحمامات',
    'floor_number': 'الدور',
    'unit_number': 'موضع الوحدة',
    'building_reference': 'وصف المبنى',
    'floors_count': 'عدد الأدوار',
    'units_per_floor': 'عدد الشقق في كل دور',
    'shop_openings': 'عدد الفتحات',
    'has_elevator': 'المصعد',
    'has_parking': 'موقف السيارة',
    'building_facade': 'الواجهة',
    'rental_conditions': 'شروط الإيجار',
    'price': 'السعر',
    'monthly_rent': 'الإيجار الشهري',
    'currency': 'العملة',
    'contact_phone': 'رقم الاتصال',
    'contact_whatsapp': 'رقم الاتصال الآخر',
    'sai': 'السعي',
    'parking_spaces': 'عدد مواقف السيارات',
    'street_width_m': 'عرض الشارع',
    'office_rooms': 'غرف المكتب',
    'has_separate_majlis': 'مجلس مستقل',
    'has_majlis_bathroom': 'حمام المجلس',
    'has_yard': 'الحوش',
    'land_use': 'نوع الأرض',
    'farm_water_source': 'مصدر المياه',
    'farm_crop_type': 'نوع الزراعة',
    'section_elevator': 'المصعد',
  };

  static String normalizePath(String path) {
    var normalized = path
        .trim()
        .replaceAllMapped(RegExp(r'\[([^\]]+)\]'), (match) => '.${match[1]}');
    for (final prefix in ['payload.', 'fields.']) {
      if (normalized.startsWith(prefix)) {
        normalized = normalized.substring(prefix.length);
      }
    }
    return normalized;
  }

  static String fieldFor(String path) =>
      switch (normalizePath(path).split('.').first) {
        'area' || 'area_m2' => 'area_value',
        'phone' => 'contact_phone',
        'whatsapp' => 'contact_whatsapp',
        'latitude' || 'longitude' || 'location_accuracy_m' => 'location',
        'land_boundary' => 'land_boundary_geojson',
        'parking' => 'has_parking',
        'elevator' => 'has_elevator',
        'facade' => 'building_facade',
        'photos' || 'image' || 'image_order' => 'images',
        'rental_term_months' || 'advance_months' => 'rental_conditions',
        'sai_amount_type' ||
        'fixed_sai_amount' ||
        'broker_sai_rate_percent' ||
        'sai_terms_accepted' ||
        'sai_choice_basis' ||
        'sai_policy_version' ||
        'payer' ||
        'amount_type' ||
        'fixed_amount' ||
        'broker_rate_percent' =>
          'sai',
        final field => field,
      };

  static List<ListingValidationError> fromError(Object error) {
    if (error is! DioException || error.response?.statusCode != 422) {
      return const [];
    }
    final data = error.response?.data;
    final errors = data is Map ? data['errors'] : null;
    if (errors is! Map) return const [];
    final result = <ListingValidationError>[];
    for (final entry in errors.entries) {
      if (entry.key is! String) continue;
      final path = normalizePath(entry.key as String);
      if (path.isEmpty) continue;
      final raw = entry.value is List ? entry.value as List : [entry.value];
      final messages = <String>[];
      for (final value in raw) {
        if (value is! String || value.trim().isEmpty) continue;
        final text = value.trim();
        final message = RegExp(r'[\u0600-\u06FF]').hasMatch(text)
            ? text
            : 'راجع ${labels[fieldFor(path)] ?? 'بيانات الإعلان'} ثم حاول مرة أخرى.';
        if (!messages.contains(message)) messages.add(message);
      }
      if (messages.isNotEmpty) {
        result.add(ListingValidationError(path, List.unmodifiable(messages)));
      }
    }
    return result;
  }
}
