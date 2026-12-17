import 'dart:async';

import 'package:flutter/material.dart';
import 'package:qr_flutter/qr_flutter.dart';

import '../../core/api/api_client.dart';
import '../../core/api/models.dart';
import '../../core/money.dart';
import '../../core/nfc.dart';
import '../../core/pay_link.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../../widgets/common.dart';

/// The owner types an amount; the customer touches this phone (NFC) or scans
/// the code, and confirms on their own phone with their PIN.
class ReceivePaymentScreen extends StatefulWidget {
  const ReceivePaymentScreen({super.key});

  @override
  State<ReceivePaymentScreen> createState() => _ReceivePaymentScreenState();
}

class _ReceivePaymentScreenState extends State<ReceivePaymentScreen> with WidgetsBindingObserver {
  final _amount = TextEditingController();
  final _note = TextEditingController();
  late final ApiClient _api = AppScope.of(context).api;
  final _nfc = Nfc.instance;

  String? _error;
  bool _busy = false;
  String _key = newIdempotencyKey();
  ShopPayment? _payment;
  NfcState _state = NfcState.none;
  Timer? _poll;
  bool _checking = false;

  bool get _waiting => _payment?.waiting ?? false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _stop();
    // Left without being paid: nobody should be able to pay it later.
    if (_waiting) unawaited(_api.cancelShopPayment(_payment!.id).then((_) {}, onError: (_) {}));
    _amount.dispose();
    _note.dispose();
    super.dispose();
  }

  /// Back from the phone's settings (NFC switched on), or from the background.
  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed && _waiting) {
      _share();
      _check();
    }
  }

  void _stop() {
    _poll?.cancel();
    _poll = null;
    if (_state == NfcState.full) unawaited(_nfc.stopShare());
  }

  Future<void> _ask() async {
    final amount = Money.parse(_amount.text);
    if (amount == null) return setState(() => _error = 'أدخل المبلغ.');
    setState(() {
      _error = null;
      _busy = true;
    });
    try {
      final note = _note.text.trim();
      final p = await _api.requestShopPayment(amount: amount, note: note.isEmpty ? null : note, key: _key);
      if (!mounted) {
        unawaited(_api.cancelShopPayment(p.id).then((_) {}, onError: (_) {}));
        return;
      }
      setState(() => _payment = p);
      _poll = Timer.periodic(const Duration(seconds: 2), (_) => _check());
      await _share();
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _share() async {
    final state = await _nfc.state();
    if (!mounted || !_waiting) return;
    if (state == NfcState.full) await _nfc.share(PayLink.web(_payment!.link));
    if (mounted) setState(() => _state = state);
  }

  Future<void> _check() async {
    if (_checking || !_waiting) return;
    _checking = true;
    try {
      final p = await _api.shopPayment(_payment!.id);
      if (!mounted) return;
      if (!p.waiting) _stop();
      setState(() => _payment = p);
    } on ApiException {
      // No connection for a moment: the next check answers.
    } finally {
      _checking = false;
    }
  }

  void _again() {
    _stop();
    setState(() {
      _payment = null;
      _key = newIdempotencyKey();
      _amount.clear();
      _note.clear();
    });
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('استلام مبلغ')),
    body: ListView(
      padding: const EdgeInsets.all(24),
      children: switch (_payment) {
        null => _form(),
        final p when p.waiting => _wait(p),
        final p => _done(p),
      },
    ),
  );

  List<Widget> _form() => [
    const Text('اكتب المبلغ، ثم يقرّب الزبون موبايله أو يمسح الرمز ويؤكد برقمه السري.', style: TextStyle(color: BrandColors.textMuted)),
    const SizedBox(height: 16),
    AmountField(controller: _amount, errorText: _error, onChanged: (_) => _key = newIdempotencyKey()),
    const SizedBox(height: 12),
    TextField(
      controller: _note,
      maxLength: 140,
      onChanged: (_) => _key = newIdempotencyKey(),
      decoration: const InputDecoration(labelText: 'ملاحظة (اختياري)'),
    ),
    const SizedBox(height: 12),
    FilledButton(key: const ValueKey('ask'), onPressed: _busy ? null : _ask, child: const Text('متابعة')),
  ];

  List<Widget> _wait(ShopPayment p) => [
    Text(
      Money.format(p.amount),
      textAlign: TextAlign.center,
      style: const TextStyle(fontSize: 34, fontWeight: FontWeight.w800, color: BrandColors.primaryDark),
    ),
    const SizedBox(height: 16),
    if (_state == NfcState.full)
      const Card(
        key: ValueKey('touch'),
        color: Color(0xFFE6F4EF),
        child: Padding(
          padding: EdgeInsets.all(16),
          child: Row(
            children: [
              Icon(Icons.contactless_rounded, size: 44, color: BrandColors.primary),
              SizedBox(width: 12),
              Expanded(child: Text('قرّب موبايل الزبون من ظهر هذا الموبايل', style: TextStyle(fontSize: 17, fontWeight: FontWeight.w800))),
            ],
          ),
        ),
      )
    else if (_state == NfcState.off)
      OutlinedButton.icon(onPressed: _nfc.openSettings, icon: const Icon(Icons.contactless_outlined), label: const Text('شغّل NFC للدفع باللمس')),
    const SizedBox(height: 16),
    Center(
      child: Container(
        padding: const EdgeInsets.all(14),
        decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(20), border: Border.all(color: BrandColors.border)),
        child: QrImageView(data: PayLink.web(p.link), size: 210, semanticsLabel: 'رمز QR لطلب الدفع'),
      ),
    ),
    const SizedBox(height: 16),
    const Row(
      mainAxisAlignment: MainAxisAlignment.center,
      children: [
        SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2.4)),
        SizedBox(width: 10),
        Text('بانتظار الزبون…', style: TextStyle(fontWeight: FontWeight.w700)),
      ],
    ),
    const SizedBox(height: 4),
    const Text(
      'ينتهي الطلب بعد 5 دقائق أو عند الخروج من هذه الشاشة.',
      textAlign: TextAlign.center,
      style: TextStyle(color: BrandColors.textMuted, fontSize: 12),
    ),
    const SizedBox(height: 16),
    TextButton(key: const ValueKey('cancel'), onPressed: () => Navigator.of(context).pop(), child: const Text('إلغاء الطلب')),
  ];

  List<Widget> _done(ShopPayment p) => [
    const SizedBox(height: 24),
    Icon(p.paid ? Icons.check_circle_rounded : Icons.cancel_rounded, size: 96, color: p.paid ? BrandColors.primary : BrandColors.warning),
    const SizedBox(height: 12),
    Text(p.paid ? 'وصل المبلغ' : 'لم يُدفع الطلب', textAlign: TextAlign.center, style: const TextStyle(fontSize: 24, fontWeight: FontWeight.w800)),
    Text(
      Money.format(p.amount),
      textAlign: TextAlign.center,
      style: const TextStyle(fontSize: 30, fontWeight: FontWeight.w800, color: BrandColors.primaryDark),
    ),
    const SizedBox(height: 12),
    if (p.paid)
      Card(
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
          child: Column(
            children: [
              InfoRow('الصافي بعد العمولة', Money.format(p.net ?? p.amount), strong: true),
              if (p.reference != null) InfoRow('رقم العملية', p.reference!),
            ],
          ),
        ),
      )
    else
      const Banner2(text: 'انتهى وقت الطلب أو أُلغي. لم يتحرك أي مبلغ.'),
    const SizedBox(height: 20),
    FilledButton(key: const ValueKey('again'), onPressed: _again, child: const Text('استلام مبلغ آخر')),
    TextButton(onPressed: () => Navigator.of(context).pop(), child: const Text('رجوع')),
  ];
}
