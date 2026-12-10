import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/api/models.dart';
import '../../core/money.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../../widgets/common.dart';
import '../../widgets/pin_pad.dart';

/// Send money to a phone number or wallet number: details -> confirm (who
/// it really goes to, fee, balance after) -> PIN -> receipt.
class SendScreen extends StatefulWidget {
  const SendScreen({super.key, this.to});

  /// Pre-filled from a scanned "receive" QR code.
  final String? to;

  @override
  State<SendScreen> createState() => _SendScreenState();
}

class _SendScreenState extends State<SendScreen> {
  late final _to = TextEditingController(text: widget.to ?? '');
  final _amount = TextEditingController();
  final _note = TextEditingController();
  TransferPreview? _preview;
  ApiException? _error;
  bool _busy = false;

  /// One key for this transfer, kept across retries of the same confirmation.
  String _key = newIdempotencyKey();

  @override
  void dispose() {
    _to.dispose();
    _amount.dispose();
    _note.dispose();
    super.dispose();
  }

  Future<void> _check() async {
    final amount = Money.parse(_amount.text);
    if (_to.text.trim().isEmpty || amount == null) {
      setState(() => _error = const ApiException(422, 'form', 'أدخل المستلم والمبلغ.'));
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final preview = await AppScope.of(context).api.previewTransfer(westernDigits(_to.text.trim()), amount);
      setState(() {
        _preview = preview;
        _key = newIdempotencyKey();
      });
    } on ApiException catch (e) {
      setState(() => _error = e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _send() async {
    final scope = AppScope.of(context);
    final p = _preview!;
    final receipt = await withPin<Receipt>(
      context,
      title: 'تأكيد التحويل',
      subtitle: '${Money.format(p.total)} إلى ${p.recipientName}',
      action: (pin) => scope.api.transfer(
        to: westernDigits(_to.text.trim()),
        amount: p.amount,
        note: _note.text.trim().isEmpty ? null : _note.text.trim(),
        pin: pin,
        key: _key,
      ),
    );
    if (receipt == null || !mounted) return;
    scope.session.walletChanged();
    await Navigator.of(context).pushReplacement(MaterialPageRoute<void>(builder: (_) => ReceiptScreen(receipt: receipt)));
  }

  @override
  Widget build(BuildContext context) {
    final p = _preview;
    return Scaffold(
      appBar: AppBar(title: const Text('إرسال')),
      body: ListView(
        padding: const EdgeInsets.all(20),
        children: [
          TextField(
            key: const ValueKey('to'),
            controller: _to,
            enabled: p == null,
            keyboardType: TextInputType.phone,
            textDirection: TextDirection.ltr,
            decoration: const InputDecoration(labelText: 'رقم الموبايل أو رقم المحفظة', prefixIcon: Icon(Icons.person_search_outlined)),
          ),
          const SizedBox(height: 12),
          if (p == null) AmountField(controller: _amount) else const SizedBox.shrink(),
          if (p == null) ...[
            const SizedBox(height: 12),
            TextField(controller: _note, maxLength: 140, decoration: const InputDecoration(labelText: 'ملاحظة (اختياري)')),
          ],
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: Banner2(text: _error!.message, danger: true)),
          if (p != null) ...[
            Card(
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Column(
                  children: [
                    const CircleAvatar(radius: 26, backgroundColor: Color(0xFFE6F4EF), child: Icon(Icons.person, color: BrandColors.primary)),
                    const SizedBox(height: 8),
                    Text(p.recipientName, key: const ValueKey('recipient'), style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
                    Text('محفظة ${p.recipientWallet}', textDirection: TextDirection.rtl, style: const TextStyle(color: BrandColors.textMuted)),
                    const Divider(height: 24),
                    InfoRow('المبلغ', Money.format(p.amount)),
                    InfoRow('الرسوم', p.fee == 0 ? 'مجاناً' : Money.format(p.fee)),
                    InfoRow('المجموع', Money.format(p.total), strong: true),
                    InfoRow('رصيدك بعدها', Money.format(p.balanceAfter)),
                    if (_note.text.trim().isNotEmpty) InfoRow('ملاحظة', _note.text.trim()),
                  ],
                ),
              ),
            ),
            const SizedBox(height: 8),
            const Text('تأكد من اسم المستلم: لا يمكن استرجاع التحويل بعد إرساله.', textAlign: TextAlign.center, style: TextStyle(color: BrandColors.textMuted, fontSize: 12)),
            const SizedBox(height: 16),
            FilledButton(key: const ValueKey('confirm'), onPressed: _send, child: const Text('تأكيد وإرسال')),
            TextButton(onPressed: () => setState(() => _preview = null), child: const Text('تعديل')),
          ] else ...[
            const SizedBox(height: 8),
            FilledButton(key: const ValueKey('next'), onPressed: _busy ? null : _check, child: const Text('متابعة')),
          ],
        ],
      ),
    );
  }
}
