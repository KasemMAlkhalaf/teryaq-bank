import 'package:flutter/material.dart';

import '../../core/api/models.dart';
import '../../core/money.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../../widgets/common.dart';
import '../../widgets/pin_pad.dart';

/// The agent's point of sale: float balance, cash-in (customer gives cash,
/// gets wallet money) and cash-out (customer's phone + code + amount, the
/// agent hands over cash).
class AgentScreen extends StatefulWidget {
  const AgentScreen({super.key});

  @override
  State<AgentScreen> createState() => _AgentScreenState();
}

class _AgentScreenState extends State<AgentScreen> {
  late Future<AgentFloat> _float = AppScope.of(context).api.agentFloat();
  bool _cashIn = true;
  final _who = TextEditingController();
  final _code = TextEditingController();
  final _amount = TextEditingController();
  String _key = newIdempotencyKey();
  String? _keyFor;
  String? _error;

  @override
  void dispose() {
    _who.dispose();
    _code.dispose();
    _amount.dispose();
    super.dispose();
  }

  Future<void> _go() async {
    final amount = Money.parse(_amount.text);
    final who = westernDigits(_who.text.trim());
    if (amount == null || who.isEmpty || (!_cashIn && _code.text.trim().length != 6)) {
      return setState(() => _error = 'أكمل الحقول.');
    }
    setState(() => _error = null);
    final fingerprint = '$_cashIn|$who|$amount|${_code.text}';
    if (_keyFor != fingerprint) {
      _key = newIdempotencyKey();
      _keyFor = fingerprint;
    }
    final api = AppScope.of(context).api;
    final receipt = await withPin<Receipt>(
      context,
      title: _cashIn ? 'تأكيد الإيداع' : 'تأكيد تسليم المبلغ',
      subtitle: Money.format(amount),
      action: (pin) => _cashIn
          ? api.agentCashIn(to: who, amount: amount, pin: pin, key: _key)
          : api.agentCashOut(phone: who, code: westernDigits(_code.text.trim()), amount: amount, pin: pin, key: _key),
    );
    if (receipt == null || !mounted) return;
    _who.clear();
    _code.clear();
    _amount.clear();
    _keyFor = null;
    setState(() { _float = api.agentFloat(); });
    await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => ReceiptScreen(receipt: receipt)));
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('نقطة الوكيل')),
    body: ListView(
      padding: const EdgeInsets.all(20),
      children: [
        FutureBuilder<AgentFloat>(
          future: _float,
          builder: (context, snap) => Card(
            child: ListTile(
              leading: const Icon(Icons.store_mall_directory_outlined, color: BrandColors.primary),
              title: Text(snap.data?.businessName ?? '…', style: const TextStyle(fontWeight: FontWeight.w700)),
              subtitle: Text(snap.hasData ? 'رصيد الوكيل: ${Money.format(snap.data!.balance)}' : (snap.hasError ? errorText(snap.error!) : '')),
            ),
          ),
        ),
        const SizedBox(height: 16),
        SegmentedButton<bool>(
          segments: const [
            ButtonSegment(value: true, label: Text('إيداع لعميل'), icon: Icon(Icons.south_west)),
            ButtonSegment(value: false, label: Text('سحب لعميل'), icon: Icon(Icons.north_east)),
          ],
          selected: {_cashIn},
          onSelectionChanged: (v) => setState(() => _cashIn = v.first),
        ),
        const SizedBox(height: 16),
        TextField(
          controller: _who,
          keyboardType: TextInputType.phone,
          textDirection: TextDirection.ltr,
          decoration: InputDecoration(labelText: _cashIn ? 'موبايل العميل أو رقم محفظته' : 'موبايل العميل'),
        ),
        if (!_cashIn) ...[
          const SizedBox(height: 12),
          TextField(controller: _code, keyboardType: TextInputType.number, maxLength: 6, decoration: const InputDecoration(labelText: 'رمز السحب من تطبيق العميل', counterText: '')),
        ],
        const SizedBox(height: 12),
        AmountField(controller: _amount, errorText: _error),
        const SizedBox(height: 8),
        Text(
          _cashIn ? 'استلم المبلغ نقداً من العميل قبل التأكيد.' : 'سلّم النقد للعميل بعد ظهور «تمت العملية» فقط.',
          style: const TextStyle(color: BrandColors.textMuted),
        ),
        const SizedBox(height: 16),
        FilledButton(onPressed: _go, child: Text(_cashIn ? 'إيداع' : 'تأكيد السحب')),
      ],
    ),
  );
}
