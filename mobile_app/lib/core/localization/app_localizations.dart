import 'package:flutter/foundation.dart';
import 'package:flutter/widgets.dart';

import 'english_ui.dart';

class AqariLocalizations {
  const AqariLocalizations(this.isEnglish);

  static const delegate = _AqariLocalizationsDelegate();
  final bool isEnglish;

  static AqariLocalizations of(BuildContext context) =>
      Localizations.of<AqariLocalizations>(context, AqariLocalizations) ??
      const AqariLocalizations(false);

  String text(String source) =>
      isEnglish ? englishUi[source] ?? source : source;

  TextDirection get direction =>
      isEnglish ? TextDirection.ltr : TextDirection.rtl;
}

class _AqariLocalizationsDelegate extends LocalizationsDelegate<AqariLocalizations> {
  const _AqariLocalizationsDelegate();

  @override
  bool isSupported(Locale locale) => const {'ar', 'en'}.contains(locale.languageCode);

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

class AppDirectionality extends StatelessWidget {
  const AppDirectionality({required this.child, super.key});

  final Widget child;

  @override
  Widget build(BuildContext context) =>
      Directionality(textDirection: context.uiDirection, child: child);
}

class AppText extends StatelessWidget {
  const AppText(this.source, {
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
      textDirection: textDirection == TextDirection.rtl ? strings.direction : textDirection,
      locale: locale,
      softWrap: softWrap,
      overflow: overflow,
      textScaler: textScaler ?? (textScaleFactor == null ? null : TextScaler.linear(textScaleFactor!)),
      maxLines: maxLines,
      semanticsLabel: semanticsLabel == null ? null : strings.text(semanticsLabel!),
      textWidthBasis: textWidthBasis,
      textHeightBehavior: textHeightBehavior,
      selectionColor: selectionColor,
    );
  }
}
