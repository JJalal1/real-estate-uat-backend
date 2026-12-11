import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/offline/offline_connection.dart';

/// Server pages are canonical. Cached pages from older releases can still
/// contain one row per listing. Keep the most recent row for each person.
List<T> orderInboxThreads<T>(
  Iterable<T> rows, {
  required int Function(T) threadId,
  required int Function(T) otherUserId,
  required DateTime? Function(T) lastMessageAt,
}) {
  final people = <int, T>{};
  for (final row in rows) {
    final other = otherUserId(row);
    final key = other > 0 ? other : -threadId(row);
    final previous = people[key];
    final previousDate = previous == null ? null : lastMessageAt(previous);
    final date = lastMessageAt(row);
    if (previousDate == null ||
        (date != null && !date.isBefore(previousDate))) {
      people[key] = row;
    }
  }
  final ranked = people.values.indexed.toList();
  ranked.sort((a, b) {
    final left = lastMessageAt(a.$2), right = lastMessageAt(b.$2);
    if (left == null && right != null) return 1;
    if (left != null && right == null) return -1;
    final recency = left != null && right != null ? right.compareTo(left) : 0;
    return recency == 0 ? a.$1.compareTo(b.$1) : recency;
  });
  return [for (final row in ranked) row.$2];
}

bool isMarketplaceInboxVisible(BuildContext context) {
  final lifecycle = WidgetsBinding.instance.lifecycleState;
  return (lifecycle == null || lifecycle == AppLifecycleState.resumed) &&
      TickerMode.of(context) &&
      ModalRoute.of(context)?.isCurrent != false &&
      (DefaultTabController.maybeOf(context)?.index ?? 0) == 0;
}

/// Only poll the visible marketplace inbox. Staff and support own their own
/// refresh lifecycles and never share this list.
class InboxActivityListener extends ConsumerStatefulWidget {
  const InboxActivityListener(
      {required this.onRefresh, required this.child, this.enabled = true, super.key});
  final VoidCallback onRefresh;
  final Widget child;
  final bool enabled;

  @override
  ConsumerState<InboxActivityListener> createState() => _InboxActivityListenerState();
}

class _InboxActivityListenerState extends ConsumerState<InboxActivityListener>
    with WidgetsBindingObserver {
  Timer? _poll;
  TabController? _tabs;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    ref.listenManual(offlineConnectionProvider, (_, __) => _syncPolling());
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final tabs = DefaultTabController.maybeOf(context);
    if (!identical(_tabs, tabs)) {
      _tabs?.removeListener(_syncPolling);
      _tabs = tabs;
      _tabs?.addListener(_syncPolling);
    }
    _syncPolling();
  }

  @override
  void didUpdateWidget(InboxActivityListener oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.enabled != widget.enabled) _syncPolling();
  }

  void _syncPolling() {
    final connection = ref.read(offlineConnectionProvider);
    final visible = isMarketplaceInboxVisible(context);
    if (widget.enabled && visible &&
        connection != OfflineConnection.offline &&
        connection != OfflineConnection.unavailable) {
      _poll ??= Timer.periodic(const Duration(seconds: 6), (_) => _refreshIfVisible());
    } else {
      _poll?.cancel();
      _poll = null;
    }
  }

  void _refreshIfVisible() {
    if (_poll == null || !mounted || !isMarketplaceInboxVisible(context)) return;
    widget.onRefresh();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    _syncPolling();
    if (state == AppLifecycleState.resumed) _refreshIfVisible();
  }

  @override
  void dispose() {
    _poll?.cancel();
    _tabs?.removeListener(_syncPolling);
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => widget.child;
}
