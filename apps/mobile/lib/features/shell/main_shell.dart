import 'package:flutter/material.dart';

import '../../core/theme.dart';
import '../../widgets/brand.dart';
import '../account/account_tab.dart';
import '../history/history_tab.dart';
import '../home/home_tab.dart';
import '../pay/scan_screen.dart';

/// The signed-in app: home, statement, scan to pay, account.
class MainShell extends StatefulWidget {
  const MainShell({super.key});

  @override
  State<MainShell> createState() => _MainShellState();
}

class _MainShellState extends State<MainShell> {
  int _tab = 0;

  static const _titles = ['ترياق بنك', 'العمليات', 'حسابي'];

  @override
  Widget build(BuildContext context) {
    final tabs = [
      HomeTab(onSeeAll: () => setState(() => _tab = 1)),
      const HistoryTab(),
      const AccountTab(),
    ];
    return Scaffold(
      appBar: AppBar(
        centerTitle: false,
        titleSpacing: 16,
        title: Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            if (_tab == 0) ...[const BrandMark(size: 30), const SizedBox(width: 10)],
            Text(_titles[_tab]),
          ],
        ),
        actions: [
          Padding(
            padding: const EdgeInsetsDirectional.only(end: 12),
            child: IconButton.filledTonal(
              tooltip: 'مسح رمز QR للدفع',
              style: IconButton.styleFrom(backgroundColor: BrandColors.mint, foregroundColor: BrandColors.forest),
              icon: const Icon(Icons.qr_code_scanner_rounded),
              onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const ScanScreen())),
            ),
          ),
        ],
      ),
      body: SafeArea(child: IndexedStack(index: _tab, children: tabs)),
      bottomNavigationBar: DecoratedBox(
        decoration: const BoxDecoration(border: Border(top: BorderSide(color: BrandColors.border))),
        child: NavigationBar(
          selectedIndex: _tab,
          onDestinationSelected: (i) => setState(() => _tab = i),
          destinations: const [
            NavigationDestination(icon: Icon(Icons.home_outlined), selectedIcon: Icon(Icons.home_rounded), label: 'الرئيسية'),
            NavigationDestination(icon: Icon(Icons.receipt_long_outlined), selectedIcon: Icon(Icons.receipt_long_rounded), label: 'العمليات'),
            NavigationDestination(icon: Icon(Icons.person_outline_rounded), selectedIcon: Icon(Icons.person_rounded), label: 'حسابي'),
          ],
        ),
      ),
    );
  }
}
