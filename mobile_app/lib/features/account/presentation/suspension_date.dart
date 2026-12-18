import 'package:flutter/material.dart';

String? formatSuspensionDate(BuildContext context, Object? isoDate) {
  if (isoDate is! String) return null;
  final date = DateTime.tryParse(isoDate);
  if (date == null) return null;
  final yemen = date.toUtc().add(const Duration(hours: 3));
  final localizations = MaterialLocalizations.of(context);
  final day = localizations.formatFullDate(yemen);
  final time = localizations.formatTimeOfDay(TimeOfDay.fromDateTime(yemen));
  return '$day، $time';
}
