import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../core/api/api_client.dart';
import '../../core/api/models.dart';
import '../../core/money.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';

/// Step 2 of signing in: the 6-digit SMS code. On success the session holds
/// the user and the app shows the wallet (this screen is popped).
class CodeScreen extends StatefulWidget {
  const CodeScreen({super.key, required this.challenge, required this.resend});

  final Challenge challenge;

  /// Asks for a new challenge (the same step 1 again).
  final Future<Challenge> Function() resend;

  @override
  State<CodeScreen> createState() => _CodeScreenState();
}

class _CodeScreenState extends State<CodeScreen> {
  late Challenge _challenge = widget.challenge;
  late final _code = TextEditingController(text: widget.challenge.devCode ?? '');
  bool _busy = false;
  String? _error;
  int _wait = 60;
  Timer? _timer;

  @override
  void initState() {
    super.initState();
    _tick();
  }

  void _tick() {
    _timer?.cancel();
    _wait = 60;
    _timer = Timer.periodic(const Duration(seconds: 1), (t) {
      if (!mounted || _wait == 0) return t.cancel();
      setState(() => _wait--);
    });
  }

  @override
  void dispose() {
    _timer?.cancel();
    _code.dispose();
    super.dispose();
  }

  Future<void> _verify() async {
    final code = westernDigits(_code.text.trim());
    if (code.length != 6) {
      setState(() => _error = 'الرمز من 6 أرقام.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await AppScope.of(context).session.verify(_challenge.id, code);
      if (mounted) Navigator.of(context).popUntil((r) => r.isFirst);
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _resend() async {
    try {
      final next = await widget.resend();
      setState(() {
        _challenge = next;
        if (next.devCode != null) _code.text = next.devCode!;
        _error = null;
      });
      _tick();
      if (mounted) showMessage(context, next.message);
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('رمز التحقق')),
      body: ListView(
        padding: const EdgeInsets.all(24),
        children: [
          const Icon(Icons.sms_outlined, size: 48, color: BrandColors.primary),
          const SizedBox(height: 12),
          Text('أرسلنا رمزاً من 6 أرقام إلى رقمك المنتهي بـ', textAlign: TextAlign.center, style: const TextStyle(color: BrandColors.textMuted)),
          Text(_challenge.sentTo, textAlign: TextAlign.center, textDirection: TextDirection.ltr, style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w700)),
          const SizedBox(height: 24),
          TextField(
            key: const ValueKey('code'),
            controller: _code,
            autofocus: true,
            keyboardType: TextInputType.number,
            textAlign: TextAlign.center,
            maxLength: 6,
            autofillHints: const [AutofillHints.oneTimeCode],
            inputFormatters: [FilteringTextInputFormatter.allow(RegExp(r'[0-9٠-٩]'))],
            style: const TextStyle(fontSize: 28, letterSpacing: 12, fontWeight: FontWeight.w700),
            onChanged: (v) {
              if (westernDigits(v).length == 6) _verify();
            },
            decoration: InputDecoration(counterText: '', errorText: _error),
          ),
          if (_challenge.devCode != null)
            const Padding(
              padding: EdgeInsets.only(top: 4),
              child: Text('بيئة التطوير: عُبّئ الرمز تلقائياً.', textAlign: TextAlign.center, style: TextStyle(color: BrandColors.textMuted, fontSize: 12)),
            ),
          const SizedBox(height: 20),
          FilledButton(key: const ValueKey('verify'), onPressed: _busy ? null : _verify, child: const Text('تأكيد')),
          TextButton(
            onPressed: _wait > 0 ? null : _resend,
            child: Text(_wait > 0 ? 'إعادة الإرسال بعد $_wait ثانية' : 'أرسل رمزاً جديداً'),
          ),
        ],
      ),
    );
  }
}
