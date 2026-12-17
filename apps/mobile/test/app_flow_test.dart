import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:teryaq_bank/app.dart';
import 'package:teryaq_bank/features/pay/scan_screen.dart';

import 'fake_bank.dart';

/// Signs in through the real screens (password, then the SMS code, which
/// the fake returns as dev_code and the code screen fills in).
Future<void> signIn(WidgetTester tester, FakeBank bank, {Stream<Uri>? links}) async {
  tester.view.physicalSize = const Size(1080, 2340);
  tester.view.devicePixelRatio = 2.6;
  addTearDown(tester.view.reset);
  await tester.pumpWidget(TeryaqBankApp(api: bank.client(), links: links));
  await tester.pumpAndSettle();
  await tester.enterText(find.byKey(const ValueKey('phone')), '0999000011');
  await tester.enterText(find.byKey(const ValueKey('password')), 'Demo12345');
  await tester.tap(find.byKey(const ValueKey('login')));
  await tester.pumpAndSettle();
  expect(find.text('رمز التحقق'), findsOneWidget);
  await tester.tap(find.byKey(const ValueKey('verify')));
  await tester.pumpAndSettle();
}

Future<void> typePin(WidgetTester tester, String pin) async {
  for (final d in pin.split('')) {
    await tester.tap(find.byKey(ValueKey('pin-$d')));
    await tester.pump();
  }
  await tester.pump(const Duration(milliseconds: 200));
  await tester.pumpAndSettle();
}

void main() {
  setUpAll(() => ScanScreen.cameraAvailable = false);

  testWidgets('a wrong password stays on the sign-in screen with the server message', (tester) async {
    final bank = FakeBank();
    await tester.pumpWidget(TeryaqBankApp(api: bank.client()));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const ValueKey('phone')), '0999000011');
    await tester.enterText(find.byKey(const ValueKey('password')), 'wrong');
    await tester.tap(find.byKey(const ValueKey('login')));
    await tester.pumpAndSettle();
    expect(find.text('رقم الهاتف أو كلمة المرور غير صحيحة.'), findsOneWidget);
    expect(await bank.store.read(), isNull);
  });

  testWidgets('two-step sign-in opens the wallet with the balance and wallet number', (tester) async {
    final bank = FakeBank();
    await signIn(tester, bank);

    expect(find.text('مرحباً رامي'), findsOneWidget);
    expect(find.text('750,000 ل.س'), findsOneWidget);
    expect(find.text('7000 0000 0112'), findsOneWidget);
    expect(await bank.store.read(), 'tok-1');

    // The balance can be hidden (someone looking over the shoulder).
    await tester.tap(find.byTooltip('إخفاء الرصيد'));
    await tester.pump();
    expect(find.text('••••••'), findsOneWidget);
  });

  testWidgets('an agent sees the agent balance on the home screen, apart from the wallet', (tester) async {
    final bank = FakeBank()
      ..roles = ['customer', 'agent']
      ..balance = 0;
    await signIn(tester, bank);

    expect(find.text('0 ل.س'), findsOneWidget);
    expect(find.text('رصيد الوكيل'), findsOneWidget);
    expect(find.text('5,000,000 ل.س'), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('agent-float')));
    await tester.pumpAndSettle();
    expect(find.text('نقطة الوكيل'), findsOneWidget);
  });

  testWidgets('an automatic payment link is approved with the PIN and can be stopped', (tester) async {
    final bank = FakeBank();
    final links = StreamController<Uri>();
    addTearDown(links.close);
    await signIn(tester, bank, links: links.stream);
    links.add(Uri.parse('teryaqpay://mandate/mnd_test'));
    await tester.pumpAndSettle();
    expect(find.text('جيم برو (تجريبي)'), findsOneWidget);
    expect(find.text('150,000 ل.س'), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('approve')));
    await tester.pumpAndSettle();
    await typePin(tester, '246810');
    expect(bank.mandateStatus, 'active');
    expect(find.text('مفعّل'), findsOneWidget);
    expect(bank.balance, 75000000); // approving moves no money

    await tester.ensureVisible(find.byKey(const ValueKey('stop')));
    await tester.pumpAndSettle(const Duration(seconds: 5));
    await tester.tap(find.byKey(const ValueKey('stop')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('stop-yes')));
    await tester.pumpAndSettle();
    expect(bank.mandateStatus, 'revoked');
  });

  testWidgets('a customer has no agent balance card', (tester) async {
    final bank = FakeBank();
    await signIn(tester, bank);
    expect(find.byKey(const ValueKey('agent-float')), findsNothing);
    expect(bank.requests.where((r) => r.url.path.endsWith('/agent')), isEmpty);
  });

  testWidgets('send: confirm the real recipient, a wrong PIN asks again, then a receipt', (tester) async {
    final bank = FakeBank();
    await signIn(tester, bank);
    await tester.tap(find.text('إرسال'));
    await tester.pumpAndSettle();

    await tester.enterText(find.byKey(const ValueKey('to')), '0999000012');
    await tester.enterText(find.byKey(const ValueKey('amount')), '25,000');
    await tester.tap(find.byKey(const ValueKey('next')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('recipient')), findsOneWidget);
    expect(find.text('لينا'), findsOneWidget);
    expect(find.text('مجاناً'), findsOneWidget);

    await tester.tap(find.byKey(const ValueKey('confirm')));
    await tester.pumpAndSettle();
    await typePin(tester, '111111');
    expect(find.text('الرقم السري غير صحيح. بقي لك 4 محاولات.'), findsOneWidget);
    await typePin(tester, '246810');

    expect(find.text('تمت العملية'), findsOneWidget);
    expect(find.text('725,000 ل.س'), findsOneWidget); // balance after
    // Both tries carried the same Idempotency-Key: a retry never pays twice.
    final keys = bank.requests.where((r) => r.url.path.endsWith('/transfers')).map((r) => r.headers['Idempotency-Key']).toSet();
    expect(keys, hasLength(1));
    expect(keys.single, hasLength(32));

    await tester.tap(find.text('تم'));
    await tester.pumpAndSettle();
    expect(find.text('725,000 ل.س'), findsOneWidget); // the home screen reloaded
    expect(find.text('تحويل إلى لينا'), findsOneWidget);
  });

  testWidgets('a payment request typed or scanned is shown and paid with the PIN', (tester) async {
    final bank = FakeBank();
    await signIn(tester, bank);
    await tester.tap(find.byTooltip('مسح رمز QR للدفع'));
    await tester.pumpAndSettle();

    await tester.enterText(find.byKey(const ValueKey('manual')), 'https://not-ours.example');
    await tester.tap(find.byKey(const ValueKey('open')));
    await tester.pump();
    expect(find.text('هذا الرمز ليس رمز دفع من ترياق بنك.'), findsOneWidget);

    await tester.enterText(find.byKey(const ValueKey('manual')), 'teryaqpay://pay/pi_test');
    await tester.tap(find.byKey(const ValueKey('open')));
    await tester.pumpAndSettle();
    expect(find.text('ترياق ماركت (تجريبي)'), findsOneWidget);
    expect(find.text('90,000 ل.س'), findsOneWidget);

    await tester.tap(find.byKey(const ValueKey('pay')));
    await tester.pumpAndSettle();
    await typePin(tester, '246810');
    expect(find.text('تمت العملية'), findsOneWidget);
    expect(find.text('دفع إلى ترياق ماركت (تجريبي)'), findsOneWidget);
  });

  testWidgets('a teryaqpay:// link opened from Teryaq Market goes straight to paying', (tester) async {
    final bank = FakeBank();
    final links = StreamController<Uri>();
    addTearDown(links.close);
    await signIn(tester, bank, links: links.stream);

    links.add(Uri.parse('teryaqpay://pay/pi_test'));
    await tester.pump();
    await tester.pumpAndSettle();
    expect(find.text('طلب دفع'), findsOneWidget);
    expect(find.text('90,000 ل.س'), findsOneWidget);
  });

  testWidgets('a link touched or opened before signing in opens right after it', (tester) async {
    final bank = FakeBank();
    await signIn(tester, bank, links: Stream.value(Uri.parse('https://bank.kasemalkhalaf.org/t/pay/pi_test')));
    expect(find.text('طلب دفع'), findsOneWidget);
    expect(find.text('90,000 ل.س'), findsOneWidget);
  });

  testWidgets('cash-out shows the 6-digit code for the agent', (tester) async {
    final bank = FakeBank();
    await signIn(tester, bank);
    await tester.tap(find.text('سحب نقدي'));
    await tester.pumpAndSettle();

    await tester.enterText(find.byKey(const ValueKey('amount')), '20000');
    await tester.pumpAndSettle();
    expect(find.textContaining('الرسوم 500 ل.س'), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('cash-out')));
    await tester.pumpAndSettle();
    await typePin(tester, '246810');

    expect(find.byKey(const ValueKey('withdrawal-code')), findsOneWidget);
    expect(find.text('804211'), findsOneWidget);
    await tester.tap(find.text('إغلاق'));
    await tester.pumpAndSettle();
  });

  testWidgets('when the server drops the session the app goes back to sign-in', (tester) async {
    final bank = FakeBank();
    await signIn(tester, bank);
    bank.expireTokens = true;

    await tester.tap(find.byTooltip('تحديث'));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('login')), findsOneWidget);
    expect(await bank.store.read(), isNull);
  });

  testWidgets('pays a bill: biller, subscriber number, amount due, PIN, receipt', (tester) async {
    final bank = FakeBank();
    await signIn(tester, bank);
    await tester.tap(find.text('الفواتير'));
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const ValueKey('biller-demo-electricity')));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const ValueKey('bill-account')), '12345672');
    await tester.tap(find.byKey(const ValueKey('inquire')));
    await tester.pumpAndSettle();
    expect(find.text('45,000 ل.س'), findsOneWidget);
    expect(find.text('مشترك تجريبي'), findsOneWidget);

    await tester.tap(find.byKey(const ValueKey('pay-bill')));
    await tester.pumpAndSettle();
    await typePin(tester, '246810');
    expect(find.text('تمت العملية'), findsOneWidget);
    expect(find.text('دفع فاتورة الكهرباء (تجريبي)'), findsOneWidget);
  });

  testWidgets('a bill the biller refuses says the money came back', (tester) async {
    final bank = FakeBank();
    await signIn(tester, bank);
    await tester.tap(find.text('الفواتير'));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('biller-demo-electricity')));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const ValueKey('bill-account')), '7777779');
    await tester.tap(find.byKey(const ValueKey('inquire')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('pay-bill')));
    await tester.pumpAndSettle();
    await typePin(tester, '246810');

    expect(find.textContaining('أعيد المبلغ إلى محفظتك'), findsOneWidget);
    expect(bank.balance, 75000000);
  });

  testWidgets('cards need identity verification first', (tester) async {
    final bank = FakeBank();
    await signIn(tester, bank);
    await tester.tap(find.text('بطاقاتي'));
    await tester.pumpAndSettle();
    expect(find.text('وثّق هويتك (المستوى 2) لتحصل على بطاقة افتراضية.'), findsOneWidget);
    expect(find.byKey(const ValueKey('issue-card')), findsNothing);
  });
}
