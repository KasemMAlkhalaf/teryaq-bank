import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:qr_flutter/qr_flutter.dart';

import '../../core/api/models.dart';
import '../../core/money.dart';
import '../../core/pay_link.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';

/// "Receive": my QR code (another Teryaq Bank user scans it to send me
/// money), my wallet number and my phone number.
class ReceiveScreen extends StatelessWidget {
  const ReceiveScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final scope = AppScope.of(context);
    final user = scope.session.user!;
    return Scaffold(
      appBar: AppBar(title: const Text('استقبال')),
      body: FutureBuilder<Wallet>(
        future: scope.api.wallet(),
        builder: (context, snap) {
          if (!snap.hasData) {
            return Center(child: snap.hasError ? Text(errorText(snap.error!)) : const CircularProgressIndicator());
          }
          final wallet = snap.data!;
          return ListView(
            padding: const EdgeInsets.all(24),
            children: [
              Text(user.name, textAlign: TextAlign.center, style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800)),
              const Text('امسح الرمز من تطبيق ترياق بنك لإرسال المال إليّ', textAlign: TextAlign.center, style: TextStyle(color: BrandColors.textMuted)),
              const SizedBox(height: 20),
              Center(
                child: Container(
                  padding: const EdgeInsets.all(16),
                  decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(20), border: Border.all(color: BrandColors.border)),
                  child: QrImageView(
                    data: PayLink.forWallet(wallet.number),
                    size: 220,
                    eyeStyle: const QrEyeStyle(eyeShape: QrEyeShape.square, color: BrandColors.primaryDark),
                    dataModuleStyle: const QrDataModuleStyle(dataModuleShape: QrDataModuleShape.square, color: BrandColors.primaryDark),
                    semanticsLabel: 'رمز QR لمحفظتي',
                  ),
                ),
              ),
              const SizedBox(height: 20),
              _CopyTile(label: 'رقم المحفظة', value: wallet.number, display: formatWalletNumber(wallet.number)),
              const SizedBox(height: 8),
              _CopyTile(label: 'رقم الموبايل', value: user.phone, display: formatPhone(user.phone)),
              const SizedBox(height: 16),
              const Text('يمكنك أيضاً الإيداع نقداً لدى أي وكيل ترياق بنك برقم موبايلك.', textAlign: TextAlign.center, style: TextStyle(color: BrandColors.textMuted, fontSize: 12)),
            ],
          );
        },
      ),
    );
  }
}

class _CopyTile extends StatelessWidget {
  const _CopyTile({required this.label, required this.value, required this.display});

  final String label;
  final String value;
  final String display;

  @override
  Widget build(BuildContext context) => Card(
    child: ListTile(
      title: Text(label, style: const TextStyle(color: BrandColors.textMuted, fontSize: 13)),
      subtitle: Text(display, textDirection: TextDirection.ltr, textAlign: TextAlign.start, style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w700, color: BrandColors.text)),
      trailing: IconButton(
        tooltip: 'نسخ',
        icon: const Icon(Icons.copy),
        onPressed: () {
          Clipboard.setData(ClipboardData(text: value));
          showMessage(context, 'نُسخ $label');
        },
      ),
    ),
  );
}
