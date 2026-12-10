import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/api/models.dart';
import '../../core/api/phase6_models.dart';
import '../../core/money.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../../widgets/common.dart';
import '../../widgets/pin_pad.dart';

const _icons = {
  'electricity': Icons.bolt,
  'water': Icons.water_drop_outlined,
  'telecom': Icons.router_outlined,
  'mobile_topup': Icons.phone_iphone,
};

/// Pay a bill: choose the biller, type the subscriber number, see what is
/// due, confirm with the PIN. If the biller refuses, the money comes back
/// at once.
class BillsScreen extends StatefulWidget {
  const BillsScreen({super.key});

  @override
  State<BillsScreen> createState() => _BillsScreenState();
}

class _BillsScreenState extends State<BillsScreen> {
  late final Future<List<Biller>> _billers = AppScope.of(context).api.billers();
  Biller? _biller;
  final _account = TextEditingController();
  final _amount = TextEditingController();
  BillDue? _due;
  String? _error;
  bool _busy = false;
  String _key = newIdempotencyKey();

  @override
  void dispose() {
    _account.dispose();
    _amount.dispose();
    super.dispose();
  }

  void _pick(Biller b) => setState(() {
    _biller = b;
    _due = null;
    _error = null;
    _account.clear();
    _amount.clear();
  });

  Future<void> _inquire() async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final due = await AppScope.of(context).api.inquireBill(_biller!.code, _account.text.trim());
      setState(() {
        _due = due;
        _key = newIdempotencyKey();
        if (_biller!.partial) _amount.text = '${due.amount ~/ 100}';
      });
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _pay() async {
    final due = _due!;
    final amount = _biller!.partial ? Money.parse(_amount.text) : due.amount;
    if (amount == null) return setState(() => _error = 'أدخل المبلغ.');
    final scope = AppScope.of(context);
    final result = await withPin<BillResult>(
      context,
      title: 'تأكيد دفع الفاتورة',
      subtitle: '${Money.format(amount)} · ${_biller!.name}',
      action: (pin) => scope.api.payBill(biller: due.biller, account: due.account, amount: amount, pin: pin, key: _key),
    );
    if (result == null || !mounted) return;
    scope.session.walletChanged();
    if (result.status == 'refunded') {
      setState(() {
        _due = null;
        _error = '${result.failureReason ?? 'لم تتم الدفعة'} أعيد المبلغ إلى محفظتك.';
      });
      return;
    }
    await Navigator.of(context).pushReplacement(MaterialPageRoute<void>(
      builder: (_) => ReceiptScreen(
        receipt: Receipt(
          title: result.status == 'paid' ? 'دفع فاتورة ${result.billerName}' : '${result.statusLabel}: ${result.billerName}',
          reference: result.billerReference ?? result.reference,
          amount: result.amount,
          balanceAfter: result.balanceAfter,
        ),
      ),
    ));
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('الفواتير')),
    body: FutureBuilder<List<Biller>>(
      future: _billers,
      builder: (context, snap) {
        if (!snap.hasData) return Center(child: snap.hasError ? Text(errorText(snap.error!)) : const CircularProgressIndicator());
        final billers = snap.data!;
        final b = _biller;
        return ListView(
          padding: const EdgeInsets.all(20),
          children: [
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                for (final x in billers)
                  ChoiceChip(
                    key: ValueKey('biller-${x.code}'),
                    avatar: Icon(_icons[x.category] ?? Icons.receipt_long, size: 18),
                    label: Text(x.name),
                    selected: b?.code == x.code,
                    onSelected: (_) => _pick(x),
                  ),
              ],
            ),
            const SizedBox(height: 20),
            if (b == null)
              const Text('اختر الجهة التي تريد الدفع لها.', textAlign: TextAlign.center, style: TextStyle(color: BrandColors.textMuted))
            else ...[
              TextField(
                key: const ValueKey('bill-account'),
                controller: _account,
                enabled: _due == null,
                keyboardType: TextInputType.number,
                textDirection: TextDirection.ltr,
                decoration: InputDecoration(labelText: b.accountLabel),
              ),
              const SizedBox(height: 12),
              if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: Banner2(text: _error!, danger: true)),
              if (_due == null)
                FilledButton(key: const ValueKey('inquire'), onPressed: _busy ? null : _inquire, child: const Text('استعلام'))
              else ...[
                Card(
                  child: Padding(
                    padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
                    child: Column(children: [
                      InfoRow('الجهة', b.name),
                      if (_due!.customerName != null) InfoRow('المشترك', _due!.customerName!),
                      if (_due!.period != null) InfoRow('الفترة', _due!.period!),
                      InfoRow(b.partial ? 'المبلغ المقترح' : 'المبلغ المستحق', Money.format(_due!.amount), strong: true),
                      if (_due!.dueDate != null) InfoRow('آخر موعد', _due!.dueDate!),
                    ]),
                  ),
                ),
                if (b.partial) ...[const SizedBox(height: 12), AmountField(controller: _amount)],
                const SizedBox(height: 16),
                FilledButton(key: const ValueKey('pay-bill'), onPressed: _pay, child: const Text('ادفع')),
                TextButton(onPressed: () => setState(() => _due = null), child: const Text('تعديل الرقم')),
              ],
            ],
          ],
        );
      },
    ),
  );
}
