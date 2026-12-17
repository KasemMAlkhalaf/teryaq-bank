import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:mobile_scanner/mobile_scanner.dart';

import '../../core/nfc.dart';
import '../../core/pay_link.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../send/send_screen.dart';
import 'mandate_screens.dart';
import 'pay_screens.dart';

/// The screen a scanned code or a teryaqpay:// link asks for.
Widget payLinkScreen(PayLink link) => switch (link) {
  PayRequestLink(:final id) => PayRequestScreen(id: id),
  MandateLink(:final id) => MandateScreen(id: id),
  ShopLink(:final code) => PayShopScreen(code: code),
  PersonLink(:final to) => SendScreen(to: to),
};

/// Opens whatever a scanned code or a teryaqpay:// link asks for.
Future<void> openPayLink(BuildContext context, PayLink link, {bool replace = false}) {
  final route = MaterialPageRoute<void>(builder: (_) => payLinkScreen(link));
  final nav = Navigator.of(context);
  return replace ? nav.pushReplacement(route) : nav.push(route);
}

/// Scan a QR code with the camera, or paste a link / code by hand (the
/// only way on a computer, and a fallback when the camera is refused).
class ScanScreen extends StatefulWidget {
  const ScanScreen({super.key, this.useCamera = true});

  /// Tests and the web build turn the camera off.
  final bool useCamera;

  /// False where there is no camera plugin (tests).
  static bool cameraAvailable = !kIsWeb;

  @override
  State<ScanScreen> createState() => _ScanScreenState();
}

class _ScanScreenState extends State<ScanScreen> {
  final _manual = TextEditingController();
  final Future<NfcState> _nfc = Nfc.instance.state();
  bool _handled = false;

  @override
  void dispose() {
    _manual.dispose();
    super.dispose();
  }

  void _use(String raw) {
    if (_handled) return;
    final link = PayLink.parse(raw);
    if (link == null) {
      showMessage(context, 'هذا الرمز ليس رمز دفع من ترياق بنك.', error: true);
      return;
    }
    _handled = true;
    openPayLink(context, link, replace: true);
  }

  @override
  Widget build(BuildContext context) {
    final camera = widget.useCamera && ScanScreen.cameraAvailable;
    return Scaffold(
      appBar: AppBar(title: const Text('الدفع والتحويل بالرمز')),
      body: ListView(
        padding: const EdgeInsets.all(20),
        children: [
          if (camera)
            ClipRRect(
              borderRadius: BorderRadius.circular(20),
              child: SizedBox(
                height: 300,
                child: MobileScanner(
                  onDetect: (capture) {
                    final value = capture.barcodes.firstOrNull?.rawValue;
                    if (value != null) _use(value);
                  },
                  errorBuilder: (_, _) => const Center(child: Text('لا يمكن فتح الكاميرا. أدخل الرمز يدوياً بالأسفل.')),
                ),
              ),
            )
          else
            Container(
              height: 160,
              alignment: Alignment.center,
              decoration: BoxDecoration(color: const Color(0xFFE6F4EF), borderRadius: BorderRadius.circular(20)),
              child: const Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Icon(Icons.qr_code_2, size: 56, color: BrandColors.primary),
                  SizedBox(height: 8),
                  Text('المسح بالكاميرا متاح في تطبيق الموبايل', style: TextStyle(color: BrandColors.primaryDark)),
                ],
              ),
            ),
          FutureBuilder<NfcState>(
            future: _nfc,
            builder: (context, nfc) => switch (nfc.data ?? NfcState.none) {
              NfcState.none => const SizedBox.shrink(),
              NfcState.off => TextButton.icon(onPressed: Nfc.instance.openSettings, icon: const Icon(Icons.contactless_outlined), label: const Text('شغّل NFC للدفع باللمس')),
              _ => const Padding(
                padding: EdgeInsets.only(top: 14),
                child: Row(mainAxisAlignment: MainAxisAlignment.center, children: [
                  Icon(Icons.contactless_rounded, color: BrandColors.primary),
                  SizedBox(width: 8),
                  Text('أو قرّب موبايلك من لصاقة المحل', style: TextStyle(fontWeight: FontWeight.w700)),
                ]),
              ),
            },
          ),
          const SizedBox(height: 20),
          const Text('أو أدخل الرمز يدوياً', style: TextStyle(fontWeight: FontWeight.w700)),
          const SizedBox(height: 8),
          TextField(
            key: const ValueKey('manual'),
            controller: _manual,
            textDirection: TextDirection.ltr,
            decoration: const InputDecoration(hintText: 'teryaqpay://… أو رمز دفع pi_… أو رقم محفظة أو موبايل'),
            onSubmitted: _use,
          ),
          const SizedBox(height: 12),
          FilledButton(key: const ValueKey('open'), onPressed: () => _use(_manual.text), child: const Text('متابعة')),
        ],
      ),
    );
  }
}
