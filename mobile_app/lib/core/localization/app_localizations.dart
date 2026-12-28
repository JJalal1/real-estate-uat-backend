import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';

import 'english_ui.dart';

class AqariLocalizations {
  const AqariLocalizations(this.isEnglish);

  static const delegate = _AqariLocalizationsDelegate();
  final bool isEnglish;

  static AqariLocalizations of(BuildContext context) =>
      Localizations.of<AqariLocalizations>(context, AqariLocalizations) ??
      const AqariLocalizations(false);

  String text(String source) {
    if (!isEnglish) return source;
    final exact = englishUiCorrections[source] ?? englishUi[source];
    if (exact != null) return exact;
    final normalized = _westernDigits(source);
    final fact = RegExp(
      r'^(\d+) (غرف|غرفة|حمام|حمامات)$',
    ).firstMatch(normalized);
    if (fact != null) {
      final noun = fact[2]!.startsWith('غرف') ? 'room' : 'bathroom';
      return '${fact[1]} $noun${fact[1] == '1' ? '' : 's'}';
    }
    final area = RegExp(
      r'^([0-9.,٬٫]+) (?:متر مربع|م²)$',
    ).firstMatch(normalized);
    if (area != null) {
      return '${area[1]!.replaceAll('٬', ',').replaceAll('٫', '.')} m²';
    }
    final age = RegExp(
      r'^قبل (\d+) (دقيقة|دقائق|ساعة|ساعات|يوم|أيام|أسبوع|أسابيع|شهر|أشهر)(?:ً|ا|ًا)?$',
    ).firstMatch(normalized);
    if (age != null) {
      final unit = const {
        'دقيقة': 'minute',
        'دقائق': 'minute',
        'ساعة': 'hour',
        'ساعات': 'hour',
        'يوم': 'day',
        'أيام': 'day',
        'أسبوع': 'week',
        'أسابيع': 'week',
        'شهر': 'month',
        'أشهر': 'month',
      }[age[2]]!;
      return '${age[1]} $unit${age[1] == '1' ? '' : 's'} ago';
    }
    final floor = RegExp(r'^الدور (.+)$').firstMatch(source);
    if (floor != null) {
      return 'Floor ${_westernDigits(englishUiCorrections[floor[1]] ?? englishUi[floor[1]] ?? floor[1]!)}';
    }
    return source;
  }

  static String _westernDigits(String value) {
    const arabic = '٠١٢٣٤٥٦٧٨٩', persian = '۰۱۲۳۴۵۶۷۸۹';
    for (var i = 0; i < 10; i++) {
      value = value.replaceAll(arabic[i], '$i').replaceAll(persian[i], '$i');
    }
    return value;
  }

  TextDirection get direction =>
      isEnglish ? TextDirection.ltr : TextDirection.rtl;
}

class _AqariLocalizationsDelegate
    extends LocalizationsDelegate<AqariLocalizations> {
  const _AqariLocalizationsDelegate();

  @override
  bool isSupported(Locale locale) =>
      const {'ar', 'en'}.contains(locale.languageCode);

  @override
  Future<AqariLocalizations> load(Locale locale) =>
      SynchronousFuture(AqariLocalizations(locale.languageCode == 'en'));

  @override
  bool shouldReload(_AqariLocalizationsDelegate old) => false;
}

extension AqariUiText on BuildContext {
  String uiText(String source) => AqariLocalizations.of(this).text(source);
  TextDirection get uiDirection => AqariLocalizations.of(this).direction;
}

/// Translate form chrome only. Controllers, values, validators and callbacks are
/// untouched; user-entered content is never passed through the UI catalog.
extension AqariInputDecoration on InputDecoration {
  InputDecoration localized(BuildContext context) => copyWith(
    labelText: labelText == null ? null : context.uiText(labelText!),
    hintText: hintText == null ? null : context.uiText(hintText!),
    helperText: helperText == null ? null : context.uiText(helperText!),
    errorText: errorText == null ? null : context.uiText(errorText!),
    prefixText: prefixText == null ? null : context.uiText(prefixText!),
    suffixText: suffixText == null ? null : context.uiText(suffixText!),
    counterText: counterText == null ? null : context.uiText(counterText!),
  );
}

class AppDirectionality extends StatelessWidget {
  const AppDirectionality({required this.child, super.key});

  final Widget child;

  @override
  Widget build(BuildContext context) =>
      Directionality(textDirection: context.uiDirection, child: child);
}

class AppText extends StatelessWidget {
  const AppText(
    this.source, {
    super.key,
    this.english,
    this.style,
    this.strutStyle,
    this.textAlign,
    this.textDirection,
    this.locale,
    this.softWrap,
    this.overflow,
    this.textScaleFactor,
    this.textScaler,
    this.maxLines,
    this.semanticsLabel,
    this.textWidthBasis,
    this.textHeightBehavior,
    this.selectionColor,
  });

  final String source;
  final String? english;
  final TextStyle? style;
  final StrutStyle? strutStyle;
  final TextAlign? textAlign;
  final TextDirection? textDirection;
  final Locale? locale;
  final bool? softWrap;
  final TextOverflow? overflow;
  final double? textScaleFactor;
  final TextScaler? textScaler;
  final int? maxLines;
  final String? semanticsLabel;
  final TextWidthBasis? textWidthBasis;
  final TextHeightBehavior? textHeightBehavior;
  final Color? selectionColor;

  @override
  Widget build(BuildContext context) {
    final strings = AqariLocalizations.of(context);
    return Text(
      strings.isEnglish && english != null ? english! : strings.text(source),
      style: style,
      strutStyle: strutStyle,
      textAlign: textAlign,
      textDirection: textDirection == TextDirection.rtl
          ? strings.direction
          : textDirection,
      locale: locale,
      softWrap: softWrap,
      overflow: overflow,
      textScaler:
          textScaler ??
          (textScaleFactor == null
              ? null
              : TextScaler.linear(textScaleFactor!)),
      maxLines: maxLines,
      semanticsLabel: semanticsLabel == null
          ? null
          : strings.text(semanticsLabel!),
      textWidthBasis: textWidthBasis,
      textHeightBehavior: textHeightBehavior,
      selectionColor: selectionColor,
    );
  }
}
