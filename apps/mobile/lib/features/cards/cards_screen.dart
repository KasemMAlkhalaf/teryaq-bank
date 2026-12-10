import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/api/phase6_models.dart';
import '../../core/money.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../../widgets/common.dart';
import '../../widgets/pin_pad.dart';

/// Virtual cards on the wallet (through a licensed issuer partner). The app
/// shows only the last four digits; freezing a card stops it at once.
class CardsScreen extends StatefulWidget {
  const CardsScreen({super.key});

  @override
  State<CardsScreen> createState() => _CardsScreenState();
}

class _CardsScreenState extends State<CardsScreen> {
  late Future<(List<BankCard>, bool)> _load = AppScope.of(context).api.cards();

  void _reload() => setState(() { _load = AppScope.of(context).api.cards(); });

  Future<void> _issue() async {
    final api = AppScope.of(context).api;
    final card = await withPin<BankCard>(context, title: 'إصدار بطاقة افتراضية', subtitle: 'تُخصم مشترياتها من رصيد محفظتك', action: api.issueCard);
    if (card == null || !mounted) return;
    showMessage(context, 'صدرت بطاقتك المنتهية بـ ${card.masked.substring(card.masked.length - 4)}');
    _reload();
  }

  Future<void> _toggle(BankCard card) async {
    try {
      await AppScope.of(context).api.setCardStatus(card.id, card.active ? 'freeze' : 'unfreeze');
      if (mounted) showMessage(context, card.active ? 'جُمّدت البطاقة: لن تُقبل أي عملية بها' : 'فُعّلت البطاقة');
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, error: true);
    }
    _reload();
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('بطاقاتي')),
    body: FutureBuilder<(List<BankCard>, bool)>(
      future: _load,
      builder: (context, snap) {
        if (!snap.hasData) return Center(child: snap.hasError ? Text(errorText(snap.error!)) : const CircularProgressIndicator());
        final (cards, enabled) = snap.data!;
        final user = AppScope.of(context).session.user!;
        return ListView(
          padding: const EdgeInsets.all(20),
          children: [
            for (final c in cards) ...[
              _CardFace(card: c),
              const SizedBox(height: 8),
              Row(children: [
                Expanded(
                  child: OutlinedButton.icon(
                    key: ValueKey('toggle-${c.id}'),
                    onPressed: () => _toggle(c),
                    icon: Icon(c.active ? Icons.ac_unit : Icons.lock_open),
                    label: Text(c.active ? 'تجميد' : 'إلغاء التجميد'),
                  ),
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: OutlinedButton.icon(
                    onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => _CardHistory(card: c))),
                    icon: const Icon(Icons.receipt_long),
                    label: const Text('العمليات'),
                  ),
                ),
              ]),
              const SizedBox(height: 20),
            ],
            if (!enabled)
              const Banner2(text: 'البطاقات غير متاحة حالياً.')
            else if (user.kycLevel < 2)
              const Banner2(text: 'وثّق هويتك (المستوى 2) لتحصل على بطاقة افتراضية.', icon: Icons.verified_user_outlined)
            else if (cards.length < 2)
              FilledButton.icon(key: const ValueKey('issue-card'), onPressed: _issue, icon: const Icon(Icons.add_card), label: const Text('إصدار بطاقة افتراضية')),
            const SizedBox(height: 12),
            const Text(
              'تصدر البطاقات عبر شريك مرخّص. ترياق بنك لا يحفظ رقم البطاقة الكامل ولا الرمز الخلفي.',
              textAlign: TextAlign.center,
              style: TextStyle(color: BrandColors.textMuted, fontSize: 12),
            ),
          ],
        );
      },
    ),
  );
}

class _CardFace extends StatelessWidget {
  const _CardFace({required this.card});

  final BankCard card;

  @override
  Widget build(BuildContext context) => AspectRatio(
    aspectRatio: 1.586,
    child: Container(
      padding: const EdgeInsets.all(20),
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(20),
        gradient: LinearGradient(
          colors: card.active ? const [BrandColors.primaryDark, BrandColors.primary] : const [Color(0xFF6B7280), Color(0xFF9CA3AF)],
          begin: Alignment.topRight,
          end: Alignment.bottomLeft,
        ),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(children: [
            const Text('ترياق بنك', style: TextStyle(color: Colors.white, fontWeight: FontWeight.w800, fontSize: 18)),
            const Spacer(),
            Text(card.active ? card.brand : card.statusLabel, style: const TextStyle(color: Colors.white70, fontWeight: FontWeight.w700)),
          ]),
          const Spacer(),
          Text(card.masked, textDirection: TextDirection.ltr, style: const TextStyle(color: Colors.white, fontSize: 20, letterSpacing: 2, fontWeight: FontWeight.w600)),
          const SizedBox(height: 8),
          Row(children: [
            Expanded(child: Text(card.holderName, overflow: TextOverflow.ellipsis, style: const TextStyle(color: Colors.white70))),
            Text(card.expiry, textDirection: TextDirection.ltr, style: const TextStyle(color: Colors.white70)),
          ]),
          Text('حد يومي ${Money.format(card.dailyLimit)}', style: const TextStyle(color: Colors.white60, fontSize: 12)),
        ],
      ),
    ),
  );
}

class _CardHistory extends StatelessWidget {
  const _CardHistory({required this.card});

  final BankCard card;

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: Text('عمليات ${card.masked.substring(card.masked.length - 9)}')),
    body: FutureBuilder<List<CardTx>>(
      future: AppScope.of(context).api.cardTransactions(card.id),
      builder: (context, snap) {
        if (!snap.hasData) return Center(child: snap.hasError ? Text(errorText(snap.error!)) : const CircularProgressIndicator());
        if (snap.data!.isEmpty) return const Center(child: Text('لا عمليات بعد.', style: TextStyle(color: BrandColors.textMuted)));
        return ListView(
          padding: const EdgeInsets.all(16),
          children: [
            for (final t in snap.data!)
              Card(
                child: ListTile(
                  title: Text(t.merchant, style: const TextStyle(fontWeight: FontWeight.w600)),
                  subtitle: Text(t.declineReason == null ? t.statusLabel : '${t.statusLabel}: ${t.declineReason}'),
                  trailing: Text(Money.format(t.amount), style: TextStyle(fontWeight: FontWeight.w700, color: t.status == 'approved' ? BrandColors.text : BrandColors.textMuted)),
                ),
              ),
          ],
        );
      },
    ),
  );
}
