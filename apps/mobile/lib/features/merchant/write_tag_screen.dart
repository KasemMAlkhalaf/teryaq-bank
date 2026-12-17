import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../core/nfc.dart';
import '../../core/pay_link.dart';
import '../../core/theme.dart';
import '../../widgets/common.dart';

/// Puts the shop's link on an NFC sticker for the counter. A customer who
/// touches it gets the same screen as after scanning the shop's printed QR.
class WriteTagScreen extends StatefulWidget {
  const WriteTagScreen({super.key, required this.shop, required this.link});

  final String shop;

  /// The shop QR's teryaqpay://m/{code}.
  final String link;

  @override
  State<WriteTagScreen> createState() => _WriteTagScreenState();
}

class _WriteTagScreenState extends State<WriteTagScreen> {
  final _nfc = Nfc.instance;
  bool _lock = false;
  bool _writing = false;
  String? _error;
  bool _written = false;

  @override
  void dispose() {
    if (_writing) _nfc.stopWriting();
    super.dispose();
  }

  Future<void> _write() async {
    setState(() {
      _writing = true;
      _error = null;
      _written = false;
    });
    try {
      await _nfc.writeTag(PayLink.web(widget.link), lock: _lock);
      if (mounted) setState(() => _written = true);
    } on PlatformException catch (e) {
      if (mounted && e.code != 'cancelled') setState(() => _error = nfcWriteError(e.code));
    } finally {
      if (mounted) setState(() => _writing = false);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('لصاقة المحل')),
    body: ListView(
      padding: const EdgeInsets.all(24),
      children: [
        const Icon(Icons.nfc_rounded, size: 72, color: BrandColors.primary),
        const SizedBox(height: 12),
        Text(widget.shop, textAlign: TextAlign.center, style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800)),
        const SizedBox(height: 8),
        const Text(
          'يقرّب الزبون موبايله من اللصاقة، فيظهر له اسم محلك ويكتب المبلغ.',
          textAlign: TextAlign.center,
          style: TextStyle(color: BrandColors.textMuted),
        ),
        const SizedBox(height: 20),
        SwitchListTile(
          key: const ValueKey('lock'),
          value: _lock,
          onChanged: _writing ? null : (v) => setState(() => _lock = v),
          title: const Text('قفل اللصاقة نهائياً', style: TextStyle(fontWeight: FontWeight.w700)),
          subtitle: const Text('حتى لا يغيّرها أحد. لا يمكن التراجع، فجرّبها أولاً ثم اكتبها مقفلة قبل وضعها في المحل.'),
        ),
        const SizedBox(height: 16),
        if (_error != null) ...[Banner2(text: _error!, danger: true), const SizedBox(height: 12)],
        if (_written) ...[
          const Banner2(text: 'اللصاقة جاهزة. قرّب موبايلاً آخر منها وتأكد أن اسم محلك يظهر.'),
          const SizedBox(height: 12),
        ],
        if (_writing) ...[
          const Center(child: CircularProgressIndicator()),
          const SizedBox(height: 12),
          const Text('ضع اللصاقة على ظهر الموبايل ولا تحرّكه…', textAlign: TextAlign.center, style: TextStyle(fontWeight: FontWeight.w700)),
          TextButton(onPressed: _nfc.stopWriting, child: const Text('إلغاء')),
        ] else
          FilledButton(key: const ValueKey('write'), onPressed: _write, child: Text(_written ? 'كتابة لصاقة أخرى' : 'كتابة لصاقة')),
      ],
    ),
  );
}
