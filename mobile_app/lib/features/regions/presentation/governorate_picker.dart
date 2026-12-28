import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'dart:math' as math;

import 'package:flutter/material.dart';

import '../../../core/formatters/arabic_search.dart';
import '../../../core/widgets/app_components.dart';

/// A null value inside the result clears a filter. A null result dismisses it.
Future<(T?,)?> showGovernoratePicker<T extends Object>(
  BuildContext context, {
  required Map<T?, String> options,
  required T? value,
}) =>
    AppBottomSheet.show<(T?,)>(
      context,
      builder: (sheet) => GovernoratePickerSheet<T>(
        options: options,
        value: value,
        onApply: (selection) => Navigator.of(sheet).pop((selection,)),
      ),
    );

/// Options explicitly include a null entry only for selectors with no scope.
class GovernorateField<T extends Object> extends StatelessWidget {
  const GovernorateField({
    required this.value,
    required this.options,
    required this.onChanged,
    this.decoration = const InputDecoration(labelText: 'المحافظة'),
    super.key,
  });

  final T? value;
  final Map<T?, String> options;
  final ValueChanged<T?>? onChanged;
  final InputDecoration decoration;

  @override
  Widget build(BuildContext context) {
    final enabled = onChanged != null && options.isNotEmpty;
    return Semantics(
      button: true,
      enabled: enabled,
      child: InkWell(
        borderRadius: BorderRadius.circular(14),
        onTap: enabled
            ? () async {
                final selection = await showGovernoratePicker<T>(
                  context,
                  options: options,
                  value: value,
                );
                if (context.mounted && selection != null) {
                  onChanged?.call(selection.$1);
                }
              }
            : null,
        child: InputDecorator(
          decoration: decoration.copyWith(enabled: enabled).localized(context),
          isEmpty: false,
          child: Row(children: [
            Expanded(
              child: AppText(options[value] ?? 'اختر المحافظة',
                  maxLines: 2, overflow: TextOverflow.ellipsis),
            ),
            const Icon(Icons.keyboard_arrow_down_rounded),
          ]),
        ),
      ),
    );
  }
}

class GovernoratePickerSheet<T extends Object> extends StatefulWidget {
  const GovernoratePickerSheet({
    required this.options,
    required this.value,
    required this.onApply,
    this.title = 'اختر المحافظة',
    this.optionKeyPrefix = 'governorate-option',
    this.otherAction,
    this.unavailable,
    super.key,
  });

  final Map<T?, String> options;
  final T? value;
  final ValueChanged<T?> onApply;
  final String title;
  final String optionKeyPrefix;
  final Widget? otherAction;
  final Widget? unavailable;

  @override
  State<GovernoratePickerSheet<T>> createState() =>
      _GovernoratePickerSheetState<T>();
}

class _GovernoratePickerSheetState<T extends Object>
    extends State<GovernoratePickerSheet<T>> {
  T? _selected;
  String _query = '';

  @override
  void initState() {
    super.initState();
    _selected = widget.value;
  }

  @override
  void didUpdateWidget(covariant GovernoratePickerSheet<T> oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (!oldWidget.options.containsKey(_selected) &&
        widget.options.containsKey(widget.value)) {
      _selected = widget.value;
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final options = widget.options.entries
        .where((entry) =>
            _query.isEmpty ||
            normalizeDiscoveryText(entry.value).contains(_query))
        .toList();
    return AppDirectionality(

      child: SafeArea(
        top: false,
        child: Padding(
          padding:
              EdgeInsets.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
          child: LayoutBuilder(builder: (context, constraints) {
            return SizedBox(
              height: math.min(constraints.maxHeight,
                  MediaQuery.sizeOf(context).height * .72),
              child: Padding(
                padding: const EdgeInsets.fromLTRB(16, 10, 16, 12),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Expanded(
                      child: CustomScrollView(
                        keyboardDismissBehavior:
                            ScrollViewKeyboardDismissBehavior.onDrag,
                        slivers: [
                          SliverToBoxAdapter(
                            child: Column(children: [
                              Center(
                                child: Container(
                                  width: 32,
                                  height: 4,
                                  decoration: BoxDecoration(
                                    color: colors.outlineVariant,
                                    borderRadius: BorderRadius.circular(4),
                                  ),
                                ),
                              ),
                              Row(children: [
                                Expanded(
                                    child: Text(widget.title,
                                        style: theme.textTheme.titleLarge)),
                                IconButton(
                                  icon: const Icon(Icons.close_rounded),
                                  tooltip: 'إغلاق',
                                  onPressed: () => Navigator.of(context).pop(),
                                ),
                              ]),
                              if (widget.otherAction != null)
                                widget.otherAction!,
                              const SizedBox(height: 6),
                              TextField(
                                key: const ValueKey('governorate-search'),
                                textInputAction: TextInputAction.search,
                                onChanged: (text) => setState(() =>
                                    _query = normalizeDiscoveryText(text)),
                                decoration: (const InputDecoration(
                                  hintText: 'ابحث عن محافظة',
                                  prefixIcon: Icon(Icons.search_rounded),
                                )).localized(context),
                              ),
                              const SizedBox(height: 8),
                            ]),
                          ),
                          if (widget.unavailable != null || options.isEmpty)
                            SliverFillRemaining(
                              child: widget.unavailable ??
                                  const Center(
                                      child: AppText('لا توجد محافظات مطابقة.')),
                            )
                          else
                            SliverList.builder(
                              itemCount: options.length,
                              itemBuilder: (context, index) {
                                final option = options[index];
                                final selected = option.key == _selected;
                                return ListTile(
                                  key: ValueKey(
                                      '${widget.optionKeyPrefix}-${option.key ?? 'all'}'),
                                  selected: selected,
                                  selectedTileColor: colors.primaryContainer,
                                  selectedColor: colors.onPrimaryContainer,
                                  shape: RoundedRectangleBorder(
                                      borderRadius: BorderRadius.circular(12)),
                                  title: Text(option.value),
                                  trailing: Icon(selected
                                      ? Icons.check_circle_rounded
                                      : Icons.radio_button_unchecked_rounded),
                                  onTap: () {
                                    FocusScope.of(context).unfocus();
                                    setState(() => _selected = option.key);
                                  },
                                );
                              },
                            ),
                        ],
                      ),
                    ),
                    const SizedBox(height: 8),
                    FilledButton(
                      key: const ValueKey('governorate-apply'),
                      onPressed: widget.options.containsKey(_selected)
                          ? () => widget.onApply(_selected)
                          : null,
                      child: const AppText('تطبيق الاختيار'),
                    ),
                  ],
                ),
              ),
            );
          }),
        ),
      ),
    );
  }
}
