/// Reconciles stored location labels and codes from older application versions.
class SanaaRegion {
  static final _formerName = RegExp(
    r"[أإاآ]مان[ةه]\s+العاصم[ةه]|Amanat[ _-]+(?:Al[ _-]+)?Asimah|Sana[’'ʿ]?a City",
    caseSensitive: false,
  );

  static String? text(String? value) => value?.replaceAll(_formerName, 'صنعاء');

  static String? code(String? value) {
    final normalized = value?.trim().toUpperCase();
    return normalized == 'AMANAT_AL_ASIMAH' ? 'SANAA' : normalized;
  }
}
