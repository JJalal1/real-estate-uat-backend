import 'package:real_estate_mobile/core/localization/app_localizations.dart';
import 'package:flutter/material.dart';
import '../../../core/widgets/ebroker_widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/network/api_error_message.dart';
import '../../properties/domain/property_field_options.dart';
import '../data/listing_review_repository.dart';
import '../domain/listing_review_models.dart';

final brokerVerificationQueueProvider =
    FutureProvider.autoDispose<List<BrokerVerificationQueueItem>>((ref) {
  return ref.watch(listingReviewRepositoryProvider).brokerVerifications();
});

class BrokerListingVerificationsScreen extends ConsumerWidget {
  const BrokerListingVerificationsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final state = ref.watch(brokerVerificationQueueProvider);
    return AppDirectionality(

      child: Scaffold(
        appBar: AppBar(title: const AppText('طلبات تحقق العقارات')),
        body: state.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => Center(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text(friendlyApiError(error), textAlign: TextAlign.center),
                  const SizedBox(height: 12),
                  EbrokerFilledButton.icon(
                    onPressed: () =>
                        ref.invalidate(brokerVerificationQueueProvider),
                    icon: const EbrokerIcon(Icons.refresh),
                    label: const AppText('إعادة المحاولة'),
                  ),
                ],
              ),
            ),
          ),
          data: (items) {
            if (items.isEmpty) {
              return const Center(
                child: Padding(
                  padding: EdgeInsets.all(24),
                  child: AppText(
                    'لا توجد طلبات تحقق معلقة في مربعك حالياً.',
                    textAlign: TextAlign.center,
                  ),
                ),
              );
            }
            return RefreshIndicator(
              onRefresh: () async {
                ref.invalidate(brokerVerificationQueueProvider);
                try { await ref.read(brokerVerificationQueueProvider.future); } catch (_) { /* The page renders failure and retry. */ }
              },
              child: ListView.separated(
                padding: const EdgeInsets.all(14),
                itemCount: items.length,
                separatorBuilder: (_, __) => const SizedBox(height: 10),
                itemBuilder: (context, index) =>
                    _VerificationCard(item: items[index]),
              ),
            );
          },
        ),
      ),
    );
  }
}

class _VerificationCard extends ConsumerWidget {
  const _VerificationCard({required this.item});
  final BrokerVerificationQueueItem item;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final area = item.areaValue ?? item.areaM2?.toDouble();
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              item.listingTitle,
              style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w600),
            ),
            const SizedBox(height: 6),
            AppText('المربع: ${item.geoCellName ?? 'غير محدد'}'),
            AppText('العنوان: ${item.address}', english: 'Address: ${item.address}'),
            AppText('الغرض: ${item.purpose == 'sale' ? 'بيع' : 'إيجار'}'),
            if (area != null)
              AppText(
                'المساحة: ${formatPropertyAreaValue(area)} ${propertyAreaUnitLabel(item.areaUnit ?? 'sqm')}',
              ),
            if (item.verification.requestNote != null) ...[
              const SizedBox(height: 8),
              AppText('ملاحظة الدعم: ${item.verification.requestNote}'),
            ],
            const SizedBox(height: 10),
            const AppText(
              'مهم: دورك هنا التحقق من حالة العقار فقط. لا تظهر لك مستندات إثبات الملكية ولا تملك اعتماد الإعلان أو نشره.',
              style: TextStyle(fontWeight: FontWeight.w700),
            ),
            const SizedBox(height: 12),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                EbrokerFilledButton.icon(
                  onPressed: () => _respond(context, ref, 'available'),
                  icon: const EbrokerIcon(Icons.check_circle_outline),
                  label: const AppText('العقار متاح'),
                ),
                EbrokerOutlinedButton.icon(
                  onPressed: () => _respond(context, ref, 'unavailable'),
                  icon: const EbrokerIcon(Icons.block_outlined),
                  label: const AppText('العقار خارج العرض'),
                ),
                EbrokerOutlinedButton.icon(
                  onPressed: () => _respond(context, ref, 'unable_to_verify'),
                  icon: const EbrokerIcon(Icons.help_outline),
                  label: const AppText('لا أستطيع التأكد'),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }

  Future<void> _respond(
      BuildContext context, WidgetRef ref, String status) async {
    String? note;
    if (status != 'available') {
      note = await _noteDialog(
        context,
        status == 'unavailable'
            ? 'وضح سبب خروج العقار من العرض'
            : 'اكتب ما يمنعك من التأكد',
      );
      if (note == null || !context.mounted) return;
    }
    try {
      await ref.read(listingReviewRepositoryProvider).respondBrokerVerification(
            item.verification.id,
            status,
            note: note,
          );
      ref.invalidate(brokerVerificationQueueProvider);
      if (context.mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: AppText('تم إرسال نتيجة التحقق إلى الدعم.')),
        );
      }
    } catch (error) {
      if (context.mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(friendlyApiError(error))),
        );
      }
    }
  }
}

Future<String?> _noteDialog(BuildContext context, String title) async {
  final controller = TextEditingController();
  final result = await showDialog<String>(
    context: context,
    builder: (dialogContext) => AlertDialog(
      title: Text(title),
      content: TextField(
        controller: controller,
        maxLines: 4,
        decoration: const InputDecoration(
          hintText: 'اكتب ملاحظة واضحة للدعم',

        ),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(dialogContext),
          child: const AppText('إلغاء'),
        ),
        EbrokerFilledButton(
          onPressed: () => Navigator.pop(dialogContext, controller.text.trim()),
          child: const AppText('إرسال'),
        ),
      ],
    ),
  );
  controller.dispose();
  if (result == null || result.trim().isEmpty) return null;
  return result.trim();
}
