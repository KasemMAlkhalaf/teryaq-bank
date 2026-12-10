import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';

/// Password recovery by SMS. It doesn't sign in: afterwards the customer
/// signs in normally, and sending money waits 24 hours (security hold).
class ForgotPasswordScreen extends StatefulWidget {
  const ForgotPasswordScreen({super.key});

  @override
  State<ForgotPasswordScreen> createState() => _ForgotPasswordScreenState();
}

class _ForgotPasswordScreenState extends State<ForgotPasswordScreen> {
  final _phone = TextEditingController();
  final _code = TextEditingController();
  final _password = TextEditingController();
  bool _sent = false;
  bool _busy = false;
  ApiException? _error;

  @override
  void dispose() {
    _phone.dispose();
    _code.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _run(Future<void> Function() action) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await action();
    } on ApiException catch (e) {
      setState(() => _error = e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final api = AppScope.of(context).api;
    return Scaffold(
      appBar: AppBar(title: const Text('استعادة كلمة المرور')),
      body: ListView(
        padding: const EdgeInsets.all(24),
        children: [
          TextField(
            controller: _phone,
            enabled: !_sent,
            keyboardType: TextInputType.phone,
            textDirection: TextDirection.ltr,
            decoration: InputDecoration(labelText: 'رقم الموبايل', errorText: _error?.field('phone')),
          ),
          if (_sent) ...[
            const SizedBox(height: 12),
            TextField(controller: _code, keyboardType: TextInputType.number, maxLength: 6, decoration: InputDecoration(labelText: 'الرمز المرسل', counterText: '', errorText: _error?.field('code'))),
            const SizedBox(height: 12),
            TextField(controller: _password, obscureText: true, decoration: InputDecoration(labelText: 'كلمة المرور الجديدة', errorText: _error?.field('password'))),
          ],
          if (_error != null && _error!.details == null)
            Padding(padding: const EdgeInsets.only(top: 12), child: Text(_error!.message, style: const TextStyle(color: BrandColors.danger))),
          const SizedBox(height: 20),
          FilledButton(
            onPressed: _busy
                ? null
                : () => _run(() async {
                    if (!_sent) {
                      final dev = await api.forgotPassword(_phone.text.trim());
                      setState(() {
                        _sent = true;
                        if (dev != null) _code.text = dev;
                      });
                      return;
                    }
                    final message = await api.resetPassword(phone: _phone.text.trim(), code: _code.text.trim(), password: _password.text);
                    if (!context.mounted) return;
                    showMessage(context, message);
                    Navigator.of(context).pop();
                  }),
            child: Text(_sent ? 'حفظ كلمة المرور' : 'أرسل الرمز'),
          ),
        ],
      ),
    );
  }
}
