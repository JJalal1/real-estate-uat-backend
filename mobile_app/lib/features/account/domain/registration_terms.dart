class RegistrationTerms {
  const RegistrationTerms({
    required this.id,
    required this.title,
    required this.version,
    required this.locale,
    required this.url,
    required this.privacyUrl,
  });

  factory RegistrationTerms.fromJson(Map<String, dynamic> json) =>
      RegistrationTerms(
        id: json['id'] as String,
        title: json['title'] as String,
        version: json['version'] as String,
        locale: json['locale'] as String,
        url: json['url'] as String,
        privacyUrl: json['privacy_url'] as String,
      );

  final String id, title, version, locale, url, privacyUrl;

  Map<String, dynamic> acceptedPayload() => {
    'terms_id': id,
    'terms_locale': locale,
    'terms_accepted': true,
    'age_confirmed': true,
  };
}
