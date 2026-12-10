import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../core/api/models.dart';
import '../core/money.dart';
import '../core/theme.dart';
import 'brand.dart';

/// Amount in whole pounds; the parent reads it with [Money.parse].
class AmountField extends StatelessWidget {
  const AmountField({super.key, required this.controller, this.label = 'المبلغ', this.errorText, this.onChanged});

  final TextEditingController controller;
  final String label;
  final String? errorText;
  final ValueChanged<String>? onChanged;

  @override
  Widget build(BuildContext context) => TextField(
    key: const ValueKey('amount'),
    controller: controller,
    keyboardType: TextInputType.number,
    inputFormatters: [FilteringTextInputFormatter.allow(RegExp(r'[0-9٠-٩,]'))],
    style: const TextStyle(fontSize: 24, fontWeight: FontWeight.w800, fontFeatures: tabular),
    onChanged: onChanged,
    decoration: InputDecoration(
      labelText: label,
      suffixText: 'ل.س',
      suffixStyle: const TextStyle(color: BrandColors.textMuted, fontWeight: FontWeight.w700),
      errorText: errorText,
    ),
  );
}

/// A label/value row for summaries and receipts.
class InfoRow extends StatelessWidget {
  const InfoRow(this.label, this.value, {super.key, this.strong = false});

  final String label;
  final String value;
  final bool strong;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 8),
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(label, style: const TextStyle(color: BrandColors.textMuted)),
        const SizedBox(width: 12),
        Expanded(
          child: Text(
            value,
            textAlign: TextAlign.end,
            style: TextStyle(
              fontWeight: strong ? FontWeight.w800 : FontWeight.w600,
              fontSize: strong ? 16 : 14,
              fontFeatures: tabular,
            ),
          ),
        ),
      ],
    ),
  );
}

/// A notice above content (security hold, frozen wallet, missing PIN…).
class Banner2 extends StatelessWidget {
  const Banner2({super.key, required this.text, this.icon = Icons.info_outline, this.action, this.onTap, this.danger = false});

  final String text;
  final IconData icon;
  final String? action;
  final VoidCallback? onTap;
  final bool danger;

  @override
  Widget build(BuildContext context) {
    final color = danger ? BrandColors.danger : BrandColors.warning;
    final bg = danger ? BrandColors.dangerBg : BrandColors.warningBg;
    return Material(
      color: bg,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(16),
        side: BorderSide(color: color.withValues(alpha: .18)),
      ),
      child: InkWell(
        borderRadius: BorderRadius.circular(16),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Row(
            children: [
              IconTile(icon, size: 36, color: color, background: Colors.white.withValues(alpha: .7)),
              const SizedBox(width: 12),
              Expanded(child: Text(text, style: TextStyle(color: color, fontWeight: FontWeight.w600, fontSize: 13.5, height: 1.5))),
              if (action != null) ...[
                const SizedBox(width: 8),
                Container(
                  padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
                  decoration: BoxDecoration(color: color, borderRadius: BorderRadius.circular(20)),
                  child: Text(action!, style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w800, fontSize: 12.5)),
                ),
              ],
            ],
          ),
        ),
      ),
    );
  }
}

/// One statement line.
class MovementTile extends StatelessWidget {
  const MovementTile(this.m, {super.key});

  final Movement m;

  IconData get _icon => switch (m.type) {
    'transfer' => m.incoming ? Icons.south_west_rounded : Icons.north_east_rounded,
    'payment' => Icons.storefront_rounded,
    'withdrawal' => Icons.payments_rounded,
    'deposit' => Icons.savings_rounded,
    'refund' => Icons.undo_rounded,
    'reversal' => Icons.history_rounded,
    'bill' => Icons.receipt_rounded,
    'card' => Icons.credit_card_rounded,
    _ => Icons.swap_horiz_rounded,
  };

  @override
  Widget build(BuildContext context) => InkWell(
    onTap: () => _details(context),
    child: Padding(
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
      child: Row(
        children: [
          IconTile(
            _icon,
            size: 44,
            color: m.incoming ? BrandColors.incoming : BrandColors.forest,
            background: m.incoming ? BrandColors.incomingBg : const Color(0xFFF0F4F2),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(m.title, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 14.5)),
                const SizedBox(height: 2),
                Text(
                  [_when(m.postedAt), if (m.note != null) m.note!].join(' · '),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(color: BrandColors.textMuted, fontSize: 12),
                ),
              ],
            ),
          ),
          const SizedBox(width: 8),
          Text(
            Money.signed(m.amount, incoming: m.incoming),
            style: TextStyle(
              color: m.incoming ? BrandColors.incoming : BrandColors.text,
              fontWeight: FontWeight.w800,
              fontSize: 14,
              fontFeatures: tabular,
            ),
          ),
        ],
      ),
    ),
  );

  void _details(BuildContext context) => showModalBottomSheet<void>(
    context: context,
    builder: (_) => Padding(
      padding: const EdgeInsets.fromLTRB(20, 0, 20, 28),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          IconTile(
            _icon,
            size: 56,
            color: m.incoming ? BrandColors.incoming : BrandColors.forest,
            background: m.incoming ? BrandColors.incomingBg : BrandColors.mint,
          ),
          const SizedBox(height: 12),
          Text(m.title, style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w800), textAlign: TextAlign.center),
          const SizedBox(height: 4),
          Text(
            Money.signed(m.amount, incoming: m.incoming),
            style: TextStyle(
              fontSize: 26,
              fontWeight: FontWeight.w800,
              fontFeatures: tabular,
              color: m.incoming ? BrandColors.incoming : BrandColors.text,
            ),
          ),
          const SizedBox(height: 16),
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 6),
            decoration: BoxDecoration(color: BrandColors.background, borderRadius: BorderRadius.circular(16)),
            child: Column(
              children: [
                if (m.fee > 0) InfoRow('منها رسوم', Money.format(m.fee)),
                InfoRow('الرصيد بعدها', Money.format(m.balanceAfter)),
                InfoRow('التاريخ', _when(m.postedAt, full: true)),
                if (m.note != null) InfoRow('ملاحظة', m.note!),
                InfoRow('المرجع', m.reference),
              ],
            ),
          ),
        ],
      ),
    ),
  );
}

String _when(DateTime t, {bool full = false}) {
  String two(int n) => n.toString().padLeft(2, '0');
  final time = '${two(t.hour)}:${two(t.minute)}';
  final now = DateTime.now();
  if (!full && t.year == now.year && t.month == now.month && t.day == now.day) return 'اليوم $time';
  return '${t.year}/${two(t.month)}/${two(t.day)} $time';
}

/// Shown after any successful movement.
class ReceiptScreen extends StatelessWidget {
  const ReceiptScreen({super.key, required this.receipt});

  final Receipt receipt;

  @override
  Widget build(BuildContext context) => Scaffold(
    body: SafeArea(
      child: Padding(
        padding: const EdgeInsets.all(24),
        child: Column(
          children: [
            const Spacer(),
            Container(
              width: 96,
              height: 96,
              alignment: Alignment.center,
              decoration: const BoxDecoration(color: BrandColors.incomingBg, shape: BoxShape.circle),
              child: Container(
                width: 64,
                height: 64,
                decoration: const BoxDecoration(color: BrandColors.incoming, shape: BoxShape.circle),
                child: const Icon(Icons.check_rounded, color: Colors.white, size: 40),
              ),
            ),
            const SizedBox(height: 20),
            const Text('تمت العملية', style: TextStyle(fontSize: 22, fontWeight: FontWeight.w800)),
            const SizedBox(height: 4),
            Text(receipt.title, textAlign: TextAlign.center, style: const TextStyle(color: BrandColors.textMuted)),
            const SizedBox(height: 12),
            Text(
              Money.format(receipt.amount),
              style: const TextStyle(fontSize: 34, fontWeight: FontWeight.w800, color: BrandColors.forest, fontFeatures: tabular),
            ),
            const SizedBox(height: 24),
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
              decoration: BoxDecoration(
                color: BrandColors.surface,
                borderRadius: BorderRadius.circular(20),
                border: Border.all(color: BrandColors.border),
                boxShadow: brandShadow,
              ),
              child: Column(
                children: [
                  if (receipt.fee > 0) InfoRow('الرسوم', Money.format(receipt.fee)),
                  if (receipt.balanceAfter != null) InfoRow('رصيدك الآن', Money.format(receipt.balanceAfter!)),
                  if (receipt.note != null) InfoRow('ملاحظة', receipt.note!),
                  InfoRow('المرجع', receipt.reference),
                ],
              ),
            ),
            const Spacer(),
            FilledButton(
              onPressed: () => Navigator.of(context).popUntil((r) => r.isFirst),
              child: const Text('تم'),
            ),
          ],
        ),
      ),
    ),
  );
}
