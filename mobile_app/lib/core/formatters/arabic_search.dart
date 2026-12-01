String normalizeDiscoveryText(String value) => value
    .trim()
    .toLowerCase()
    .replaceAll(RegExp(r'[أإآ]'), 'ا')
    .replaceAll('ى', 'ي')
    .replaceAll(RegExp(r'[\u064B-\u065F\u0670ـ]'), '')
    .replaceAll(RegExp(r'\s+'), ' ');
