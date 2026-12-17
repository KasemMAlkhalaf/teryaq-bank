import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:teryaq_bank/core/nfc.dart';
import 'package:teryaq_bank/core/scope.dart';
import 'package:teryaq_bank/core/session.dart';
import 'package:teryaq_bank/features/merchant/merchant_screen.dart';

import 'fake_bank.dart';

class FakeNfc extends Nfc {
  FakeNfc([this._state = NfcState.full]);

  final NfcState _state;
  String? shared;
  final written = <(String, bool)>[];
  String? failWith;

  @override
  Future<NfcState> state() async => _state;
  @override
  Future<void> share(String url) async => shared = url;
  @override
  Future<void> stopShare() async => shared = null;
  @override
  Future<void> stopWriting() async {}
  @override
  Future<void> writeTag(String url, {required bool lock}) async {
    if (failWith != null) throw PlatformException(code: failWith!);
    written.add((url, lock));
  }
}

Future<FakeBank> openShop(WidgetTester tester, FakeNfc nfc) async {
  Nfc.instance = nfc;
  addTearDown(() => Nfc.instance = const Nfc());
  tester.view.physicalSize = const Size(1080, 2340);
  tester.view.devicePixelRatio = 2.6;
  addTearDown(tester.view.reset);
  final bank = FakeBank()..merchant = true;
  await bank.store.write('tok-1');
  final api = bank.client();
  final session = SessionController(api);
  addTearDown(session.dispose);
  await tester.pumpWidget(
    AppScope(
      api: api,
      session: session,
      child: const MaterialApp(home: Directionality(textDirection: TextDirection.rtl, child: MerchantScreen())),
    ),
  );
  await tester.pumpAndSettle();
  return bank;
}

Future<void> askFor(WidgetTester tester, String amount) async {
  await tester.tap(find.byKey(const ValueKey('receive')));
  await tester.pumpAndSettle();
  await tester.enterText(find.byKey(const ValueKey('amount')), amount);
  await tester.tap(find.byKey(const ValueKey('ask')));
  // Not pumpAndSettle: the waiting spinner never settles.
  for (var i = 0; i < 5; i++) {
    await tester.pump(const Duration(milliseconds: 100));
  }
}

Future<void> nextCheck(WidgetTester tester) async {
  await tester.pump(const Duration(seconds: 2));
  for (var i = 0; i < 5; i++) {
    await tester.pump(const Duration(milliseconds: 100));
  }
}

void main() {
  testWidgets('receive by touch: shares the request, then shows it was paid and stops sharing', (tester) async {
    final nfc = FakeNfc();
    final bank = await openShop(tester, nfc);
    await askFor(tester, '25000');
    expect(nfc.shared, 'https://bank.kasemalkhalaf.org/t/pay/pi_shop');
    expect(find.byKey(const ValueKey('touch')), findsOneWidget);
    expect(find.text('25,000 ل.س'), findsOneWidget);

    bank.shopPayment = 'succeeded';
    await nextCheck(tester);
    expect(find.text('وصل المبلغ'), findsOneWidget);
    expect(find.text('24,750 ل.س'), findsOneWidget);
    expect(nfc.shared, isNull);
  });

  testWidgets('leaving before it is paid cancels the request and stops sharing', (tester) async {
    final nfc = FakeNfc();
    final bank = await openShop(tester, nfc);
    await askFor(tester, '25000');
    await tester.ensureVisible(find.byKey(const ValueKey('cancel')));
    await tester.tap(find.byKey(const ValueKey('cancel')));
    await tester.pumpAndSettle();
    expect(bank.shopPayment, 'cancelled');
    expect(nfc.shared, isNull);
  });

  testWidgets('a phone without NFC still receives with the QR code, and has no sticker button', (tester) async {
    final nfc = FakeNfc(NfcState.none);
    final bank = await openShop(tester, nfc);
    expect(find.byKey(const ValueKey('tag')), findsNothing);
    await askFor(tester, '25000');
    expect(find.byKey(const ValueKey('touch')), findsNothing);
    expect(nfc.shared, isNull);
    expect(find.text('بانتظار الزبون…'), findsOneWidget);
    bank.shopPayment = 'expired';
    await nextCheck(tester);
    expect(find.text('لم يُدفع الطلب'), findsOneWidget);
  });

  testWidgets('writes the shop link on a sticker, locked only when asked, and explains failures', (tester) async {
    final nfc = FakeNfc()..failWith = 'read_only';
    await openShop(tester, nfc);
    await tester.ensureVisible(find.byKey(const ValueKey('tag')));
    await tester.tap(find.byKey(const ValueKey('tag')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('write')));
    await tester.pumpAndSettle();
    expect(find.textContaining('هذه اللصاقة مقفلة'), findsOneWidget);

    nfc.failWith = null;
    await tester.tap(find.byKey(const ValueKey('write')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('lock')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('write')));
    await tester.pumpAndSettle();
    expect(nfc.written, [('https://bank.kasemalkhalaf.org/t/m/K7Q2MX9A', false), ('https://bank.kasemalkhalaf.org/t/m/K7Q2MX9A', true)]);
  });
}
