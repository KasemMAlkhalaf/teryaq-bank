import 'package:flutter/material.dart';

import '../../core/api/models.dart';
import '../../core/money.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../../widgets/common.dart';
import '../../widgets/pin_pad.dart';

Widget _merchantHeader(String name, String? sub) => Column(
  children: [
    const CircleAvatar(radius: 34, backgroundColor: Color(0xFFE6F4EF), child: Icon(Icons.storefront, color: BrandColors.primary, size: 34)),
    const SizedBox(height: 10),
    Text(name, textAlign: TextAlign.center, style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800)),
    if (sub != null && sub.isNotEmpty) Text(sub, textAlign: TextAlign.center, style: const TextStyle(color: BrandColors.textMuted)),
  ],
);

/// A payment request from a merchant (Teryaq Market order, a shop's till):
/// the amount is fixed by the merchant; the customer confirms with the PIN.
class PayRequestScreen extends StatefulWidget {
  const PayRequestScreen({super.key, required this.id});

  final String id;

  @override
  State<PayRequestScreen> createState() => _PayRequestScreenState();
}

class _PayRequestScreenState extends State<PayRequestScreen> {
  late Future<PayRequest> _load = AppScope.of(context).api.payRequest(widget.id);
  final String _key = newIdempotencyKey();

  Future<void> _pay(PayRequest r) async {
    final scope = AppScope.of(context);
    final receipt = await withPin<Receipt>(
      context,
      title: 'تأكيد الدفع',
      subtitle: '${Money.format(r.amount)} إلى ${r.merchant}',
      action: (pin) => scope.api.payRequestNow(r.id, pin: pin, key: _key),
    );
    if (receipt == null || !mounted) {
      if (mounted) setState(() { _load = scope.api.payRequest(widget.id); });
      return;
    }
    scope.session.walletChanged();
    await Navigator.of(context).pushReplacement(MaterialPageRoute<void>(builder: (_) => ReceiptScreen(receipt: receipt)));
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('طلب دفع')),
    body: FutureBuilder<PayRequest>(
      future: _load,
      builder: (context, snap) {
        if (!snap.hasData) {
          return Center(child: snap.hasError ? Padding(padding: const EdgeInsets.all(24), child: Banner2(text: errorText(snap.error!), danger: true)) : const CircularProgressIndicator());
        }
        final r = snap.data!;
        return ListView(
          padding: const EdgeInsets.all(24),
          children: [
            _merchantHeader(r.merchant, r.description),
            const SizedBox(height: 20),
            Text(Money.format(r.amount), key: const ValueKey('pay-amount'), textAlign: TextAlign.center, style: const TextStyle(fontSize: 34, fontWeight: FontWeight.w800, color: BrandColors.primaryDark)),
            const SizedBox(height: 8),
            Card(
              child: Padding(
                padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
                child: Column(children: [
                  if (r.reference != null) InfoRow('رقم الطلب', r.reference!),
                  const InfoRow('رسوم عليك', 'لا يوجد'),
                  InfoRow('الحالة', r.statusLabel),
                ]),
              ),
            ),
            const SizedBox(height: 24),
            if (r.payable)
              FilledButton(key: const ValueKey('pay'), onPressed: () => _pay(r), child: const Text('ادفع الآن'))
            else
              Banner2(text: 'لا يمكن دفع هذا الطلب: ${r.statusLabel}.'),
          ],
        );
      },
    ),
  );
}

/// A shop's printed QR code: the customer types the amount.
class PayShopScreen extends StatefulWidget {
  const PayShopScreen({super.key, required this.code});

  final String code;

  @override
  State<PayShopScreen> createState() => _PayShopScreenState();
}

class _PayShopScreenState extends State<PayShopScreen> {
  late final Future<Shop> _load = AppScope.of(context).api.shop(widget.code);
  final _amount = TextEditingController();
  final _note = TextEditingController();
  String? _error;
  String _key = newIdempotencyKey();
  int? _keyAmount;

  @override
  void dispose() {
    _amount.dispose();
    _note.dispose();
    super.dispose();
  }

  Future<void> _pay(Shop shop) async {
    final amount = Money.parse(_amount.text);
    if (amount == null) {
      setState(() => _error = 'أدخل المبلغ.');
      return;
    }
    setState(() => _error = null);
    // A new amount is a new payment; the same amount retried keeps its key.
    if (_keyAmount != amount) {
      _key = newIdempotencyKey();
      _keyAmount = amount;
    }
    final scope = AppScope.of(context);
    final receipt = await withPin<Receipt>(
      context,
      title: 'تأكيد الدفع',
      subtitle: '${Money.format(amount)} إلى ${shop.name}',
      action: (pin) => scope.api.payShop(shop.code, amount: amount, note: _note.text.trim().isEmpty ? null : _note.text.trim(), pin: pin, key: _key),
    );
    if (receipt == null || !mounted) return;
    scope.session.walletChanged();
    await Navigator.of(context).pushReplacement(MaterialPageRoute<void>(builder: (_) => ReceiptScreen(receipt: receipt)));
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('الدفع لمتجر')),
    body: FutureBuilder<Shop>(
      future: _load,
      builder: (context, snap) {
        if (!snap.hasData) {
          return Center(child: snap.hasError ? Padding(padding: const EdgeInsets.all(24), child: Banner2(text: errorText(snap.error!), danger: true)) : const CircularProgressIndicator());
        }
        final shop = snap.data!;
        return ListView(
          padding: const EdgeInsets.all(24),
          children: [
            _merchantHeader(shop.name, shop.category),
            const SizedBox(height: 24),
            AmountField(controller: _amount, errorText: _error),
            const SizedBox(height: 12),
            TextField(controller: _note, maxLength: 140, decoration: const InputDecoration(labelText: 'ملاحظة (اختياري)')),
            const SizedBox(height: 12),
            FilledButton(key: const ValueKey('pay'), onPressed: () => _pay(shop), child: const Text('ادفع')),
          ],
        );
      },
    ),
  );
}
