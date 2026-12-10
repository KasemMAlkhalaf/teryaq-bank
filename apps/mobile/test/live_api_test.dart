@Tags(['live'])
@Timeout(Duration(minutes: 4))
library;

import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:teryaq_bank/core/api/api_client.dart';
import 'package:teryaq_bank/core/money.dart';

/// The app's client against the REAL bank API (fresh demo seed), to prove
/// the models match what the server sends. Skipped unless LIVE_API is set:
///   LIVE_API=http://127.0.0.1:8200/api/v1 flutter test --tags live
void main() {
  final base = Platform.environment['LIVE_API'];

  if (base == null) {
    test('live API checks', () {}, skip: 'set LIVE_API to run against a real server');
    return;
  }

  setUpAll(() => HttpOverrides.global = null); // real sockets for this file

  Future<ApiClient> signedIn(String phone) async {
    final api = ApiClient(baseUrl: base);
    var challenge = await api.login(phone: phone, password: 'Demo12345');
    if (challenge.devCode == null) {
      await Future<void>.delayed(const Duration(seconds: 61)); // the SMS cooldown
      challenge = await api.login(phone: phone, password: 'Demo12345');
    }
    await api.verifyLogin(challenge.id, challenge.devCode!);
    return api;
  }

  test('customer: wallet, statement, transfer, cash-out, KYC status', () async {
    final api = await signedIn('0999000011');
    final user = await api.me();
    expect(user.pinSet, isTrue);

    final wallet = await api.wallet();
    expect(wallet.number, hasLength(12));
    expect(wallet.limits.dailyOut, greaterThan(0));

    final page = await api.movements(perPage: 5);
    expect(page.items, isNotEmpty);
    expect(page.items.first.title, isNotEmpty);

    final preview = await api.previewTransfer('0999000012', 100000);
    expect(preview.recipientName, 'لينا');
    expect(preview.balanceAfter, wallet.balance - 100000);

    final key = newIdempotencyKey();
    final receipt = await api.transfer(to: '0999000012', amount: 100000, note: 'اختبار التطبيق', pin: '246810', key: key);
    final again = await api.transfer(to: '0999000012', amount: 100000, note: 'اختبار التطبيق', pin: '246810', key: key);
    expect(again.reference, receipt.reference); // paid once
    expect(receipt.balanceAfter, wallet.balance - 100000);

    await expectLater(
      api.transfer(to: '0999000012', amount: 100000, pin: '000000', key: newIdempotencyKey()),
      throwsA(isA<ApiException>().having((e) => e.code, 'code', 'pin_invalid')),
    );

    expect(await api.cashOutFee(2000000), 50000);
    final w = await api.requestCashOut(amount: 2000000, pin: '246810', key: newIdempotencyKey());
    expect(w.code, matches(RegExp(r'^\d{6}$')));
    expect(w.open, isTrue);
    final cancelled = await api.cancelCashOut(w.id);
    expect(cancelled.status, 'cancelled');

    final kyc = await api.kyc();
    expect(kyc.level, greaterThanOrEqualTo(1));
    expect(await api.myMerchant(), isNull);
    await api.logout();
  });

  test('merchant owner and shop QR payment', () async {
    final owner = await signedIn('0999000032');
    final shop = await owner.myMerchant();
    expect(shop!.active, isTrue);
    final before = await owner.settlement();

    final customer = await signedIn('0999000011');
    final info = await customer.shop(shop.code);
    expect(info.name, shop.name);
    final paid = await customer.payShop(shop.code, amount: 150000, note: 'من التطبيق', pin: '246810', key: newIdempotencyKey());
    expect(paid.title, contains(shop.name));

    final after = await owner.settlement();
    expect(after.count, before.count + 1);
  });

  test('agent float', () async {
    final agent = await signedIn('0999000021');
    expect((await agent.me()).isAgent, isTrue);
    final float = await agent.agentFloat();
    expect(float.balance, greaterThan(0));
  });
}
