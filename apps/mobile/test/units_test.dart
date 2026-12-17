import 'package:flutter_test/flutter_test.dart';
import 'package:teryaq_bank/core/money.dart';
import 'package:teryaq_bank/core/pay_link.dart';

void main() {
  test('money is formatted from minor units and parsed from whole pounds', () {
    expect(Money.format(75000000), '750,000 ل.س');
    expect(Money.format(7500050), '75,000.50 ل.س');
    expect(Money.format(0), '0 ل.س');
    expect(Money.format(-250000), '-2,500 ل.س');
    expect(Money.signed(2500000, incoming: true), '\u2066+25,000\u2069 ل.س');
    expect(Money.parse('٢٥٠٬٠٠٠'), 25000000);
    expect(Money.parse('1,500'), 150000);
    expect(Money.parse('0'), isNull);
    expect(Money.parse('12.5'), isNull);
    expect(Money.parse('abc'), isNull);
  });

  test('payment links and codes are recognised', () {
    expect((PayLink.parse('teryaqpay://pay/pi_abc123') as PayRequestLink).id, 'pi_abc123');
    expect((PayLink.parse(' pi_abc123 ') as PayRequestLink).id, 'pi_abc123'); // copied from a web checkout
    expect((PayLink.parse('teryaqpay://mandate/mnd_abc123') as MandateLink).id, 'mnd_abc123');
    expect(PayLink.parse('teryaqpay://mandate/pi_abc123'), isNull);
    expect((PayLink.parse('teryaqpay://m/k7q2mx9a') as ShopLink).code, 'K7Q2MX9A');
    expect((PayLink.parse('teryaqpay://w/700000000112') as PersonLink).to, '700000000112');
    expect((PayLink.parse('7000 0000 0112') as PersonLink).to, '700000000112');
    expect((PayLink.parse('٠٩٩٩٠٠٠٠١٢') as PersonLink).to, '0999000012');
    expect(PayLink.parse('https://evil.example/pay'), isNull);
    // NFC tags carry web addresses, of our site only.
    expect(PayLink.web('teryaqpay://m/K7Q2MX9A'), 'https://bank.kasemalkhalaf.org/t/m/K7Q2MX9A');
    expect((PayLink.parse('https://bank.kasemalkhalaf.org/t/m/K7Q2MX9A') as ShopLink).code, 'K7Q2MX9A');
    expect((PayLink.parse('https://bank.kasemalkhalaf.org/t/pay/pi_abc123') as PayRequestLink).id, 'pi_abc123');
    for (final bad in [
      'https://bank.kasemalkhalaf.org.evil.example/t/m/K7Q2MX9A',
      'https://evil.example/t/m/K7Q2MX9A',
      'http://bank.kasemalkhalaf.org/t/m/K7Q2MX9A',
      'https://bankxkasemalkhalaf.org/t/m/K7Q2MX9A',
    ]) {
      expect(PayLink.parse(bad), isNull, reason: bad);
    }
    expect('${PayLink.fromAddress(Uri.parse('https://any.host/t/pay/pi_abc123#/'))}', 'teryaqpay://pay/pi_abc123');
    expect(PayLink.fromAddress(Uri.parse('https://any.host/#/')), isNull);
    expect(PayLink.parse('teryaqpay://pay/not-an-intent'), isNull);
    expect(PayLink.parse('teryaqpay://w/123'), isNull);
  });

  test('idempotency keys are unique and long enough for the API', () {
    final keys = {for (var i = 0; i < 200; i++) newIdempotencyKey()};
    expect(keys.length, 200);
    expect(keys.first.length, 32);
  });

  test('numbers are shown the way people read them', () {
    expect(formatWalletNumber('700000000112'), '7000 0000 0112');
    expect(formatPhone('+963999000011'), '0999 000 011');
  });
}
