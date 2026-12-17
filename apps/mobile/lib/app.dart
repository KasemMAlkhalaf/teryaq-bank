import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
   
import 'core/api/api_client.dart';
import 'core/pay_link.dart';
import 'core/scope.dart';
import 'core/session.dart';
import 'core/theme.dart';
import 'features/auth/login_screen.dart';
import 'features/pay/scan_screen.dart';
import 'features/shell/main_shell.dart';
import 'widgets/brand.dart';

class TeryaqBankApp extends StatefulWidget {
  const TeryaqBankApp({super.key, required this.api, this.links});

  final ApiClient api;

  /// teryaqpay:// links opened from outside (Teryaq Market, a browser, a
  /// scanned code in the camera app). Null in tests.
  final Stream<Uri>? links;

  @override
  State<TeryaqBankApp> createState() => _TeryaqBankAppState();
}

class _TeryaqBankAppState extends State<TeryaqBankApp> {
  late final SessionController _session = SessionController(widget.api);
  final _navigator = GlobalKey<NavigatorState>();
  StreamSubscription<Uri>? _sub;

  /// A link that arrived before sign-in; opened right after it.
  PayLink? _waiting;

  @override
  void initState() {
    super.initState();
    _session.restore();
    _session.addListener(_openWaiting);
    _sub = widget.links?.listen((uri) {
      final link = PayLink.parse(uri.toString());
      if (link == null) return;
      _waiting = link;
      _openWaiting();
    });
  }

  void _openWaiting() {
    final link = _waiting;
    final navigator = _navigator.currentState;
    if (link == null || !_session.signedIn || navigator == null) return;
    _waiting = null;
    // After the frame: signing in closes the sign-in screens right after the
    // session changes, and would close this one with them.
    WidgetsBinding.instance.addPostFrameCallback((_) {
      _navigator.currentState?.push(MaterialPageRoute<void>(builder: (_) => payLinkScreen(link)));
    });
    WidgetsBinding.instance.ensureVisualUpdate();
  }

  @override
  void dispose() {
    _sub?.cancel();
    _session.removeListener(_openWaiting);
    _session.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AppScope(
      api: widget.api,
      session: _session,
      child: MaterialApp(
        navigatorKey: _navigator,
        title: 'ترياق بنك',
        debugShowCheckedModeBanner: false,
        theme: buildTheme(),
        locale: const Locale('ar'),
        supportedLocales: const [Locale('ar'), Locale('en')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        builder: (context, child) => _demoBuild ? _DemoStrip(child: child!) : child!,
        home: ListenableBuilder(
          listenable: _session,
          builder: (context, _) {
            if (_session.restoring) return const _Splash();
            return _session.signedIn ? const MainShell() : const LoginScreen();
          },
        ),
      ),
    );
  }
}

/// The public demo build (`--dart-define=DEMO=true`) says on every screen
/// that it is not a real bank.
const _demoBuild = bool.fromEnvironment('DEMO');

class _DemoStrip extends StatelessWidget {
  const _DemoStrip({required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) => Column(
    children: [
      Material(
        color: BrandColors.warning,
        child: SafeArea(
          bottom: false,
          child: SizedBox(
            width: double.infinity,
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 5),
              child: Text(
                'نسخة تجريبية للعرض · ليست بنكاً حقيقياً · البيانات وهمية وتُمسح يومياً',
                textAlign: TextAlign.center,
                style: Theme.of(context).textTheme.labelSmall?.copyWith(color: Colors.white, fontWeight: FontWeight.w700),
              ),
            ),
          ),
        ),
      ),
      Expanded(
        child: MediaQuery.removePadding(context: context, removeTop: true, child: child),
      ),
    ],
  );
}

class _Splash extends StatelessWidget {
  const _Splash();

  @override
  Widget build(BuildContext context) => const Scaffold(
    body: DecoratedBox(
      decoration: BoxDecoration(gradient: BrandColors.heroGradient),
      child: Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            BrandMark(size: 96, white: true),
            SizedBox(height: 20),
            Text('ترياق بنك', style: TextStyle(color: Colors.white, fontSize: 28, fontWeight: FontWeight.w800)),
            Text('محفظتك الرقمية لحياة أسهل', style: TextStyle(color: Colors.white70)),
            SizedBox(height: 32),
            SizedBox(width: 26, height: 26, child: CircularProgressIndicator(color: Colors.white, strokeWidth: 2.5)),
          ],
        ),
      ),
    ),
  );
}
