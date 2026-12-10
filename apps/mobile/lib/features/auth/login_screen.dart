import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../../widgets/brand.dart';
import 'code_screen.dart';
import 'forgot_password_screen.dart';
import 'register_screen.dart';

/// Step 1 of signing in: phone + password. The code screen does step 2.
class LoginScreen extends StatefulWidget {
  const LoginScreen({super.key});

  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final _phone = TextEditingController();
  final _password = TextEditingController();
  bool _busy = false;
  bool _hidden = true;
  String? _error;

  @override
  void dispose() {
    _phone.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_phone.text.trim().isEmpty || _password.text.isEmpty) {
      setState(() => _error = 'أدخل رقم الموبايل وكلمة المرور.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    final session = AppScope.of(context).session;
    try {
      final challenge = await session.login(_phone.text.trim(), _password.text);
      if (!mounted) return;
      await Navigator.of(context).push(MaterialPageRoute<void>(
        builder: (_) => CodeScreen(
          challenge: challenge,
          resend: () => session.login(_phone.text.trim(), _password.text),
        ),
      ));
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: ListView(
        padding: EdgeInsets.zero,
        children: [
          Container(
            decoration: const BoxDecoration(
              gradient: BrandColors.heroGradient,
              borderRadius: BorderRadius.vertical(bottom: Radius.circular(32)),
            ),
            clipBehavior: Clip.antiAlias,
            child: SafeArea(
              bottom: false,
              child: Stack(
                children: [
                  const PositionedDirectional(
                    end: -40,
                    top: -20,
                    child: Opacity(opacity: .07, child: BrandMark(size: 220, white: true)),
                  ),
                  Container(
                    width: double.infinity,
                    padding: const EdgeInsets.fromLTRB(24, 36, 24, 64),
                    child: Column(
                      children: [
                        Container(
                          width: 88,
                          height: 88,
                          alignment: Alignment.center,
                          decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(26), boxShadow: brandShadow),
                          child: const BrandMark(size: 60),
                        ),
                        const SizedBox(height: 16),
                        const Text('ترياق بنك', style: TextStyle(fontSize: 28, fontWeight: FontWeight.w800, color: Colors.white)),
                        const Text('محفظتك الرقمية لحياة أسهل', style: TextStyle(color: Colors.white70)),
                      ],
                    ),
                  ),
                ],
              ),
            ),
          ),
          Transform.translate(
            offset: const Offset(0, -36),
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 16),
              child: Container(
                padding: const EdgeInsets.fromLTRB(20, 24, 20, 12),
                decoration: BoxDecoration(
                  color: BrandColors.surface,
                  borderRadius: BorderRadius.circular(24),
                  border: Border.all(color: BrandColors.border),
                  boxShadow: brandShadow,
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    const Text('تسجيل الدخول', style: TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
                    const Text('أدخل رقم موبايلك وكلمة المرور.', style: TextStyle(color: BrandColors.textMuted, fontSize: 13)),
                    const SizedBox(height: 18),
                    ..._form(),
                  ],
                ),
              ),
            ),
          ),
          Padding(
            padding: const EdgeInsets.fromLTRB(24, 0, 24, 32),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                OutlinedButton.icon(
                  onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const RegisterScreen())),
                  icon: const Icon(Icons.person_add_alt_rounded),
                  label: const Text('فتح حساب جديد'),
                ),
                const SizedBox(height: 20),
                const Row(
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    Icon(Icons.lock_rounded, size: 14, color: BrandColors.textMuted),
                    SizedBox(width: 6),
                    Flexible(
                      child: Text(
                        'لن نطلب منك رمز الدخول أو رقمك السري باتصال أو رسالة أبداً.',
                        textAlign: TextAlign.center,
                        style: TextStyle(color: BrandColors.textMuted, fontSize: 12),
                      ),
                    ),
                  ],
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }

  List<Widget> _form() => [
            TextField(
              key: const ValueKey('phone'),
              controller: _phone,
              keyboardType: TextInputType.phone,
              textDirection: TextDirection.ltr,
              autofillHints: const [AutofillHints.telephoneNumber],
              decoration: const InputDecoration(labelText: 'رقم الموبايل', hintText: '09XX XXX XXX', prefixIcon: Icon(Icons.phone_iphone)),
            ),
            const SizedBox(height: 12),
            TextField(
              key: const ValueKey('password'),
              controller: _password,
              obscureText: _hidden,
              autofillHints: const [AutofillHints.password],
              onSubmitted: (_) => _submit(),
              decoration: InputDecoration(
                labelText: 'كلمة المرور',
                prefixIcon: const Icon(Icons.lock_outline),
                suffixIcon: IconButton(
                  tooltip: _hidden ? 'إظهار' : 'إخفاء',
                  icon: Icon(_hidden ? Icons.visibility_outlined : Icons.visibility_off_outlined),
                  onPressed: () => setState(() => _hidden = !_hidden),
                ),
              ),
            ),
            if (_error != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(_error!, style: const TextStyle(color: BrandColors.danger))),
            const SizedBox(height: 20),
            FilledButton(
              key: const ValueKey('login'),
              onPressed: _busy ? null : _submit,
              child: _busy ? const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2.5)) : const Text('تسجيل الدخول'),
            ),
            TextButton(
              onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const ForgotPasswordScreen())),
              child: const Text('نسيت كلمة المرور؟'),
            ),
  ];
}
