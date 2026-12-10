import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../../widgets/pin_pad.dart';

/// Create, change or reset (by SMS) the transaction PIN. All three use the
/// in-app keypad; the PIN is sent once and never stored on the phone.
class PinScreen extends StatefulWidget {
  const PinScreen({super.key});

  @override
  State<PinScreen> createState() => _PinScreenState();
}

class _PinScreenState extends State<PinScreen> {
  final _code = TextEditingController();
  bool _resetting = false;
  bool _busy = false;

  @override
  void dispose() {
    _code.dispose();
    super.dispose();
  }

  /// Asks for a new PIN twice; null if the two differ or the sheet was closed.
  Future<String?> _newPin() async {
    final first = await askPin(context, title: 'الرقم السري الجديد', subtitle: 'ستة أرقام، تجنّب 123456 والتكرار');
    if (first == null || !mounted) return null;
    final again = await askPin(context, title: 'أعد إدخال الرقم السري');
    if (again == null || !mounted) return null;
    if (again != first) {
      showMessage(context, 'الرقمان غير متطابقين.', error: true);
      return null;
    }
    return first;
  }

  Future<void> _run(Future<void> Function() action, String done) async {
    setState(() => _busy = true);
    try {
      await action();
      if (!mounted) return;
      await AppScope.of(context).session.refresh();
      if (!mounted) return;
      AppScope.of(context).session.walletChanged();
      showMessage(context, done);
      Navigator.of(context).pop();
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, error: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _setOrChange(bool hasPin) async {
    final api = AppScope.of(context).api;
    String? current;
    if (hasPin) {
      current = await askPin(context, title: 'الرقم السري الحالي');
      if (current == null) return;
    }
    final next = await _newPin();
    if (next == null) return;
    await _run(() => api.setPin(next, currentPin: current), 'حُفظ الرقم السري.');
  }

  Future<void> _sendCode() async {
    try {
      final dev = await AppScope.of(context).api.forgotPin();
      setState(() {
        _resetting = true;
        if (dev != null) _code.text = dev;
      });
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, error: true);
    }
  }

  Future<void> _reset() async {
    final next = await _newPin();
    if (next == null || !mounted) return;
    final api = AppScope.of(context).api;
    await _run(() => api.resetPin(_code.text.trim(), next), 'تم تعيين الرقم السري. الإرسال متوقف 24 ساعة حفاظاً على أمانك.');
  }

  @override
  Widget build(BuildContext context) {
    final hasPin = AppScope.of(context).session.user?.pinSet ?? false;
    return Scaffold(
      appBar: AppBar(title: const Text('الرقم السري للعمليات')),
      body: ListView(
        padding: const EdgeInsets.all(20),
        children: [
          const Icon(Icons.pin_outlined, size: 48, color: BrandColors.primary),
          const SizedBox(height: 8),
          const Text(
            'تطلبه منك ترياق بنك لكل تحويل ودفع وسحب. لا تشاركه مع أحد، ولن نطلبه منك باتصال أو رسالة.',
            textAlign: TextAlign.center,
            style: TextStyle(color: BrandColors.textMuted),
          ),
          const SizedBox(height: 24),
          FilledButton(
            key: const ValueKey('set-pin'),
            onPressed: _busy ? null : () => _setOrChange(hasPin),
            child: Text(hasPin ? 'تغيير الرقم السري' : 'إنشاء الرقم السري'),
          ),
          if (hasPin) ...[
            const SizedBox(height: 24),
            const Divider(),
            const SizedBox(height: 8),
            const Text('نسيت الرقم السري؟', style: TextStyle(fontWeight: FontWeight.w700)),
            const SizedBox(height: 8),
            if (!_resetting)
              OutlinedButton(onPressed: _sendCode, child: const Text('أرسل رمز التحقق إلى موبايلي'))
            else ...[
              TextField(controller: _code, keyboardType: TextInputType.number, maxLength: 6, decoration: const InputDecoration(labelText: 'الرمز المرسل', counterText: '')),
              const SizedBox(height: 8),
              FilledButton(onPressed: _busy ? null : _reset, child: const Text('تعيين رقم سري جديد')),
              const SizedBox(height: 8),
              const Text('بعد إعادة التعيين يتوقف الإرسال 24 ساعة حفاظاً على أمانك.', style: TextStyle(color: BrandColors.textMuted, fontSize: 12)),
            ],
          ],
        ],
      ),
    );
  }
}
