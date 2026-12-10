import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import 'code_screen.dart';

/// Open an account: name, phone, password, then the SMS code (which also
/// confirms the number and opens the wallet).
class RegisterScreen extends StatefulWidget {
  const RegisterScreen({super.key});

  @override
  State<RegisterScreen> createState() => _RegisterScreenState();
}

class _RegisterScreenState extends State<RegisterScreen> {
  final _name = TextEditingController();
  final _phone = TextEditingController();
  final _password = TextEditingController();
  bool _busy = false;
  ApiException? _error;

  @override
  void dispose() {
    _name.dispose();
    _phone.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    setState(() {
      _busy = true;
      _error = null;
    });
    final session = AppScope.of(context).session;
    try {
      final challenge = await session.register(_name.text.trim(), _phone.text.trim(), _password.text);
      if (!mounted) return;
      await Navigator.of(context).push(MaterialPageRoute<void>(
        builder: (_) => CodeScreen(challenge: challenge, resend: () => session.login(_phone.text.trim(), _password.text)),
      ));
    } on ApiException catch (e) {
      setState(() => _error = e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('حساب جديد')),
      body: ListView(
        padding: const EdgeInsets.all(24),
        children: [
          TextField(controller: _name, decoration: InputDecoration(labelText: 'الاسم الكامل', errorText: _error?.field('name'))),
          const SizedBox(height: 12),
          TextField(
            controller: _phone,
            keyboardType: TextInputType.phone,
            textDirection: TextDirection.ltr,
            decoration: InputDecoration(labelText: 'رقم الموبايل', hintText: '09XX XXX XXX', errorText: _error?.field('phone')),
          ),
          const SizedBox(height: 12),
          TextField(
            controller: _password,
            obscureText: true,
            decoration: InputDecoration(labelText: 'كلمة المرور', helperText: '8 أحرف على الأقل، فيها حرف ورقم', errorText: _error?.field('password')),
          ),
          if (_error != null && _error!.details == null)
            Padding(padding: const EdgeInsets.only(top: 12), child: Text(_error!.message, style: const TextStyle(color: BrandColors.danger))),
          const SizedBox(height: 24),
          FilledButton(onPressed: _busy ? null : _submit, child: const Text('متابعة')),
          const SizedBox(height: 16),
          const Text(
            'بعد تأكيد رقمك تُفتح محفظتك بالمستوى الأساسي. لرفع حدودك وثّق هويتك لاحقاً من حسابك.',
            textAlign: TextAlign.center,
            style: TextStyle(color: BrandColors.textMuted, fontSize: 12),
          ),
        ],
      ),
    );
  }
}
