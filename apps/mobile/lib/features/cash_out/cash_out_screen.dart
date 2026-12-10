import 'dart:async';

import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/api/models.dart';
import '../../core/money.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../../widgets/common.dart';
import '../../widgets/pin_pad.dart';

/// Cash withdrawal at an agent: the amount (+ fee) is held at once and a
/// 6-digit code is shown for 30 minutes. The agent pays out against the
/// customer's phone number, the code and the amount.
class CashOutScreen extends StatefulWidget {
  const CashOutScreen({super.key});

  @override
  State<CashOutScreen> createState() => _CashOutScreenState();
}

class _CashOutScreenState extends State<CashOutScreen> {
  final _amount = TextEditingController();
  int? _fee;
  String? _error;
  late Future<List<Withdrawal>> _list = AppScope.of(context).api.withdrawals();
  String _key = newIdempotencyKey();
  int? _keyAmount;

  @override
  void dispose() {
    _amount.dispose();
    super.dispose();
  }

  Future<void> _quote(String _) async {
    final amount = Money.parse(_amount.text);
    if (amount == null) return setState(() => _fee = null);
    try {
      final fee = await AppScope.of(context).api.cashOutFee(amount);
      if (mounted && Money.parse(_amount.text) == amount) setState(() => _fee = fee);
    } on ApiException {
      // The quote is only a hint; the real check happens on confirm.
    }
  }

  Future<void> _request() async {
    final amount = Money.parse(_amount.text);
    if (amount == null) return setState(() => _error = 'أدخل المبلغ.');
    setState(() => _error = null);
    if (_keyAmount != amount) {
      _key = newIdempotencyKey();
      _keyAmount = amount;
    }
    final scope = AppScope.of(context);
    final w = await withPin<Withdrawal>(
      context,
      title: 'تأكيد السحب النقدي',
      subtitle: '${Money.format(amount)}${_fee == null ? '' : ' + رسوم ${Money.format(_fee!)}'}',
      action: (pin) => scope.api.requestCashOut(amount: amount, pin: pin, key: _key),
    );
    if (w == null || !mounted) return;
    scope.session.walletChanged();
    _amount.clear();
    setState(() {
      _fee = null;
      _keyAmount = null;
      _list = scope.api.withdrawals();
    });
    await showDialog<void>(context: context, builder: (_) => _CodeDialog(w: w));
  }

  Future<void> _cancel(Withdrawal w) async {
    final scope = AppScope.of(context);
    try {
      await scope.api.cancelCashOut(w.id);
      scope.session.walletChanged();
      if (mounted) showMessage(context, 'أُلغي السحب وأعيد المبلغ إلى محفظتك.');
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, error: true);
    }
    setState(() { _list = scope.api.withdrawals(); });
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('سحب نقدي')),
    body: ListView(
      padding: const EdgeInsets.all(20),
      children: [
        AmountField(controller: _amount, errorText: _error, onChanged: _quote),
        const SizedBox(height: 8),
        Text(
          _fee == null ? 'رسوم السحب 1% (500 ل.س على الأقل).' : 'الرسوم ${Money.format(_fee!)} · يُخصم ${Money.format((Money.parse(_amount.text) ?? 0) + _fee!)}',
          style: const TextStyle(color: BrandColors.textMuted),
        ),
        const SizedBox(height: 16),
        FilledButton(key: const ValueKey('cash-out'), onPressed: _request, child: const Text('احصل على رمز السحب')),
        const SizedBox(height: 28),
        const Text('طلبات السحب', style: TextStyle(fontSize: 16, fontWeight: FontWeight.w800)),
        const SizedBox(height: 8),
        FutureBuilder<List<Withdrawal>>(
          future: _list,
          builder: (context, snap) {
            if (!snap.hasData) return const Padding(padding: EdgeInsets.all(16), child: Center(child: CircularProgressIndicator()));
            if (snap.data!.isEmpty) return const Text('لا طلبات سحب.', style: TextStyle(color: BrandColors.textMuted));
            return Card(
              child: Column(children: [
                for (final w in snap.data!)
                  ListTile(
                    title: Text(Money.format(w.amount), style: const TextStyle(fontWeight: FontWeight.w700)),
                    subtitle: Text(w.statusLabel),
                    trailing: w.open
                        ? Row(mainAxisSize: MainAxisSize.min, children: [
                            TextButton(onPressed: () => showDialog<void>(context: context, builder: (_) => _CodeDialog(w: w)), child: const Text('الرمز')),
                            IconButton(tooltip: 'إلغاء', onPressed: () => _cancel(w), icon: const Icon(Icons.close, color: BrandColors.danger)),
                          ])
                        : null,
                  ),
              ]),
            );
          },
        ),
      ],
    ),
  );
}

class _CodeDialog extends StatefulWidget {
  const _CodeDialog({required this.w});

  final Withdrawal w;

  @override
  State<_CodeDialog> createState() => _CodeDialogState();
}

class _CodeDialogState extends State<_CodeDialog> {
  late final Timer _timer = Timer.periodic(const Duration(seconds: 1), (_) => setState(() {}));

  @override
  void initState() {
    super.initState();
    _timer;
  }

  @override
  void dispose() {
    _timer.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final left = widget.w.expiresAt.difference(DateTime.now());
    final mm = left.inMinutes.clamp(0, 99).toString().padLeft(2, '0');
    final ss = (left.inSeconds % 60).clamp(0, 59).toString().padLeft(2, '0');
    return AlertDialog(
      title: const Text('رمز السحب', textAlign: TextAlign.center),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(
            widget.w.code ?? '------',
            key: const ValueKey('withdrawal-code'),
            textDirection: TextDirection.ltr,
            style: const TextStyle(fontSize: 40, fontWeight: FontWeight.w800, letterSpacing: 8, color: BrandColors.primaryDark),
          ),
          const SizedBox(height: 8),
          Text('المبلغ: ${Money.format(widget.w.amount)}', style: const TextStyle(fontWeight: FontWeight.w700)),
          const SizedBox(height: 4),
          Text(left.isNegative ? 'انتهت صلاحية الرمز' : 'صالح لمدة $mm:$ss', style: const TextStyle(color: BrandColors.textMuted)),
          const SizedBox(height: 12),
          const Text('أعطِ الوكيل رقم موبايلك وهذا الرمز فقط. لا تعطِ رقمك السري لأحد.', textAlign: TextAlign.center, style: TextStyle(fontSize: 12)),
        ],
      ),
      actions: [TextButton(onPressed: () => Navigator.of(context).pop(), child: const Text('إغلاق'))],
    );
  }
}
