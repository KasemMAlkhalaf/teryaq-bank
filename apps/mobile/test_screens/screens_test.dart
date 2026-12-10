import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:teryaq_bank/app.dart';
import 'package:teryaq_bank/features/pay/scan_screen.dart';

import '../test/app_flow_test.dart' show typePin;
import '../test/fake_bank.dart';

/// Phone-sized pictures of the main screens with the real Cairo font, for
/// reviewing layout and Arabic text. Not part of the normal test run:
///   flutter test test_screens --update-goldens
/// writes test_screens/goldens/*.png.
Future<void> _fonts() async {
  final cairo = FontLoader('Cairo');
  for (final w in ['400Regular', '600SemiBold', '700Bold', '800ExtraBold']) {
    cairo.addFont(rootBundle.load('assets/fonts/Cairo_$w.ttf'));
  }
  await cairo.load();
  ScanScreen.cameraAvailable = false;
  // Material icons from the Flutter SDK cache.
  final sdk = File(Platform.resolvedExecutable).parent.parent.parent.parent.parent.parent.path;
  final icons = File('$sdk/bin/cache/artifacts/material_fonts/MaterialIcons-Regular.otf');
  if (icons.existsSync()) {
    await (FontLoader('MaterialIcons')..addFont(Future.value(ByteData.sublistView(icons.readAsBytesSync())))).load();
  }
}

Future<void> _shot(WidgetTester tester, String name) async {
  await tester.pumpAndSettle();
  await expectLater(find.byType(MaterialApp), matchesGoldenFile('goldens/$name.png'));
}

void main() {
  setUpAll(_fonts);

  testWidgets('screens', (tester) async {
    tester.view.physicalSize = const Size(1170, 2532);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);
    final bank = FakeBank();
    bank.movements.addAll([
      {'id': 3, 'reference': 'TB1', 'type': 'payment', 'type_label': 'دفع', 'flow': 'out', 'amount_minor': 1500000, 'balance_after_minor': 75000000, 'note': 'مشتريات', 'counterparty': {'name': 'بقالة الحي'}, 'fee_minor': 0, 'posted_at': DateTime.now().toUtc().toIso8601String()},
      {'id': 2, 'reference': 'TB2', 'type': 'transfer', 'type_label': 'تحويل', 'flow': 'in', 'amount_minor': 2500000, 'balance_after_minor': 76500000, 'note': 'حصة العشاء', 'counterparty': {'name': 'لينا'}, 'fee_minor': 0, 'posted_at': '2026-11-16T18:20:00Z'},
      {'id': 1, 'reference': 'TB3', 'type': 'deposit', 'type_label': 'إيداع', 'flow': 'in', 'amount_minor': 74000000, 'balance_after_minor': 74000000, 'note': null, 'counterparty': {'name': 'محل الأمانة'}, 'fee_minor': 0, 'posted_at': '2026-11-15T09:05:00Z'},
    ]);

    await tester.pumpWidget(TeryaqBankApp(api: bank.client()));
    // Images decode asynchronously; load the logos before the first picture.
    await tester.runAsync(() async {
      final context = tester.element(find.byType(Scaffold).first);
      for (final name in ['mark', 'mark_white']) {
        await precacheImage(AssetImage('assets/images/$name.png'), context);
      }
    });
    await _shot(tester, '01-login');
    await tester.enterText(find.byKey(const ValueKey('phone')), '0999000011');
    await tester.enterText(find.byKey(const ValueKey('password')), 'Demo12345');
    await tester.tap(find.byKey(const ValueKey('login')));
    await _shot(tester, '02-code');
    await tester.tap(find.byKey(const ValueKey('verify')));
    await _shot(tester, '03-home');

    await tester.tap(find.text('إرسال'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const ValueKey('to')), '0999000012');
    await tester.enterText(find.byKey(const ValueKey('amount')), '25000');
    await tester.tap(find.byKey(const ValueKey('next')));
    await _shot(tester, '04-send-confirm');
    await tester.tap(find.byKey(const ValueKey('confirm')));
    await tester.pumpAndSettle();
    for (final d in '246'.split('')) {
      await tester.tap(find.byKey(ValueKey('pin-$d')));
      await tester.pump();
    }
    await _shot(tester, '05-pin');
    for (final d in '810'.split('')) {
      await tester.tap(find.byKey(ValueKey('pin-$d')));
      await tester.pump();
    }
    await tester.pump(const Duration(milliseconds: 200));
    await _shot(tester, '06-receipt');
    await tester.tap(find.text('تم'));
    await tester.pumpAndSettle();

    await tester.tap(find.byTooltip('مسح رمز QR للدفع'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const ValueKey('manual')), 'teryaqpay://pay/pi_test');
    await tester.tap(find.byKey(const ValueKey('open')));
    await _shot(tester, '07-pay-request');
    tester.state<NavigatorState>(find.byType(Navigator).first).pop();
    await tester.pumpAndSettle();

    await tester.tap(find.text('سحب نقدي'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const ValueKey('amount')), '20000');
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('cash-out')));
    await tester.pumpAndSettle();
    await typePin(tester, '246810');
    await _shot(tester, '08-cash-out-code');
    await tester.tap(find.text('إغلاق'));
    await tester.pumpAndSettle();
    tester.state<NavigatorState>(find.byType(Navigator).first).pop();
    await tester.pumpAndSettle();

    await tester.tap(find.text('العمليات'));
    await _shot(tester, '09-history');
    await tester.tap(find.text('حسابي'));
    await _shot(tester, '10-account');
  });
}
