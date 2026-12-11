import 'package:flutter/material.dart';
import 'package:url_launcher/url_launcher.dart';

import '../network/api_client.dart';

class PublicPolicyLinks extends StatelessWidget {
  const PublicPolicyLinks({super.key});

  static Future<void> open(BuildContext context, String path) async {
    try {
      final origin = Uri.parse(ApiEnvironmentConfig.resolveBaseUrl()).origin;
      if (await launchUrl(Uri.parse('$origin$path'),
          mode: LaunchMode.externalApplication)) {
        return;
      }
    } catch (_) {
      // The public destination carries no session token.
    }
    if (!context.mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      const SnackBar(content: Text('تعذّر فتح الصفحة. حاول مرة أخرى.')),
    );
  }

  @override
  Widget build(BuildContext context) => Wrap(
        spacing: 8,
        children: [
          TextButton(
            onPressed: () => open(context, '/legal'),
            child: const Text('السياسات والخصوصية'),
          ),
          TextButton(
            onPressed: () => open(context, '/account-deletion'),
            child: const Text('صفحة حذف الحساب'),
          ),
        ],
      );
}

class FinancialDisclosureLink extends StatelessWidget {
  const FinancialDisclosureLink({super.key});

  @override
  Widget build(BuildContext context) => TextButton(
        onPressed: () => PublicPolicyLinks.open(context, '/legal#financial'),
        child: const Text('الإفصاحات المالية'),
      );
}
