class ReportReceipt {
  const ReportReceipt({this.reference, this.alreadyReceived = false});

  factory ReportReceipt.fromJson(Map<String, dynamic>? json,
      {bool alreadyReceived = false}) {
    final reference = json?['reference'];
    return ReportReceipt(
      reference: reference is String && reference.isNotEmpty ? reference : null,
      alreadyReceived: alreadyReceived,
    );
  }

  final String? reference;
  final bool alreadyReceived;
}
