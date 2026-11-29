import 'package:flutter/material.dart';
import 'broker_workspaces.dart';

class BrokerConnectionsScreen extends StatelessWidget {
  const BrokerConnectionsScreen({this.embedded = false, super.key});
  final bool embedded;

  @override
  Widget build(BuildContext context) =>
      BrokerCustomersScreen(includeOtherThreads: true, embedded: embedded);
}
