import 'package:flutter/material.dart';
import 'package:qr_flutter/qr_flutter.dart';

import '../../core/api/models.dart';
import '../../core/money.dart';
import '../../core/nfc.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../../widgets/common.dart';
import '../../widgets/pin_pad.dart';
import 'receive_payment_screen.dart';
import 'write_tag_screen.dart';

/// The owner's business: balance, the shop QR to print, today's money and
/// moving the takings to the personal wallet.
class MerchantScreen extends StatefulWidget {
  const MerchantScreen({super.key});

  @override
  State<MerchantScreen> createState() => _MerchantScreenState();
}

class _MerchantScreenState extends State<MerchantScreen> {
  late Future<(MerchantAccount, Settlement)> _load = _fetch();
  final Future<NfcState> _nfc = Nfc.instance.state();

  Future<void> _receive() async {
    await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const ReceivePaymentScreen()));
    if (mounted) setState(() { _load = _fetch(); });
  }

  Future<(MerchantAccount, Settlement)> _fetch() async {
    final api = AppScope.of(context).api;
    final results = await Future.wait([api.myMerchant(), api.settlement()]);
    return (results[0]! as MerchantAccount, results[1]! as Settlement);
  }

  Future<void> _payout(MerchantAccount m) async {
    final amount = await showDialog<int>(context: context, builder: (_) => _AmountDialog(max: m.balance));
    if (amount == null || !mounted) return;
    final scope = AppScope.of(context);
    final key = newIdempotencyKey();
    final receipt = await withPin<Receipt>(
      context,
      title: 'تحويل إلى محفظتك',
      subtitle: Money.format(amount),
      action: (pin) => scope.api.payout(amount: amount, pin: pin, key: key),
    );
    if (receipt == null || !mounted) return;
    scope.session.walletChanged();
    setState(() { _load = _fetch(); });
    showMessage(context, 'حُوّل ${Money.format(amount)} إلى محفظتك الشخصية.');
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('حساب التاجر')),
    body: FutureBuilder<(MerchantAccount, Settlement)>(
      future: _load,
      builder: (context, snap) {
        if (!snap.hasData) return Center(child: snap.hasError ? Text(errorText(snap.error!)) : const CircularProgressIndicator());
        final (m, s) = snap.data!;
        return RefreshIndicator(
          onRefresh: () async => setState(() { _load = _fetch(); }),
          child: ListView(
            padding: const EdgeInsets.all(20),
            children: [
              Text(m.name, textAlign: TextAlign.center, style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800)),
              Text('رصيد التاجر: ${Money.format(m.balance)}', textAlign: TextAlign.center, style: const TextStyle(color: BrandColors.textMuted)),
              const SizedBox(height: 16),
              if (m.active) ...[
                FilledButton.icon(key: const ValueKey('receive'), onPressed: _receive, icon: const Icon(Icons.contactless_rounded), label: const Text('استلام مبلغ من زبون')),
                const SizedBox(height: 16),
              ],
              if (m.qrPayload != null)
                Center(
                  child: Container(
                    padding: const EdgeInsets.all(14),
                    decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(20), border: Border.all(color: BrandColors.border)),
                    child: Column(children: [
                      QrImageView(data: m.qrPayload!, size: 200, semanticsLabel: 'رمز QR للمتجر'),
                      Text('رمز المتجر ${m.code}', style: const TextStyle(fontWeight: FontWeight.w700)),
                      const Text('اطبعه وضعه عند الصندوق', style: TextStyle(color: BrandColors.textMuted, fontSize: 12)),
                    ]),
                  ),
                ),
              if (m.qrPayload != null)
                FutureBuilder<NfcState>(
                  future: _nfc,
                  builder: (context, nfc) => (nfc.data ?? NfcState.none) == NfcState.none
                      ? const SizedBox.shrink()
                      : TextButton.icon(
                          key: const ValueKey('tag'),
                          onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => WriteTagScreen(shop: m.name, link: m.qrPayload!))),
                          icon: const Icon(Icons.nfc_rounded),
                          label: const Text('كتابة لصاقة NFC للمحل'),
                        ),
                ),
              const SizedBox(height: 16),
              Card(
                child: Padding(
                  padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
                  child: Column(children: [
                    const Align(alignment: AlignmentDirectional.centerStart, child: Text('اليوم', style: TextStyle(fontWeight: FontWeight.w800))),
                    InfoRow('عدد المدفوعات', '${s.count}'),
                    InfoRow('الإجمالي', Money.format(s.gross)),
                    InfoRow('العمولة (${m.feeBp / 100}%)', Money.format(s.fees)),
                    InfoRow('المستردات', Money.format(s.refunds)),
                    InfoRow('الصافي', Money.format(s.net), strong: true),
                    InfoRow('حُوّل لمحفظتك', Money.format(s.payouts)),
                  ]),
                ),
              ),
              const SizedBox(height: 16),
              FilledButton.icon(
                onPressed: m.balance > 0 ? () => _payout(m) : null,
                icon: const Icon(Icons.account_balance_wallet_outlined),
                label: const Text('تحويل إلى محفظتي الشخصية'),
              ),
            ],
          ),
        );
      },
    ),
  );
}

class _AmountDialog extends StatefulWidget {
  const _AmountDialog({required this.max});

  final int max;

  @override
  State<_AmountDialog> createState() => _AmountDialogState();
}

class _AmountDialogState extends State<_AmountDialog> {
  late final _c = TextEditingController(text: '${widget.max ~/ 100}');
  String? _error;

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
    title: const Text('المبلغ'),
    content: AmountField(controller: _c, errorText: _error),
    actions: [
      TextButton(onPressed: () => Navigator.pop(context), child: const Text('رجوع')),
      FilledButton(
        onPressed: () {
          final v = Money.parse(_c.text);
          if (v == null || v > widget.max) return setState(() => _error = 'أكبر مبلغ ${Money.format(widget.max)}');
          Navigator.pop(context, v);
        },
        child: const Text('متابعة'),
      ),
    ],
  );
}
