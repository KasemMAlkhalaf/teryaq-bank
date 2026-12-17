import 'money.dart';

/// What a scanned QR code or an opened teryaqpay:// link asks for.
sealed class PayLink {
  const PayLink();

  /// teryaqpay://pay/{id}       a payment request (Teryaq Market, a shop's till)
  /// teryaqpay://mandate/{id}   a request to allow automatic payments (a gym subscription)
  /// teryaqpay://m/{code}       a shop's printed QR: the customer types the amount
  /// teryaqpay://w/{number}     someone's "receive" QR: a transfer to them
  ///
  /// Also accepts a bare payment code (pi_…, copied from a web checkout), and
  /// a bare wallet number or Syrian mobile number (a transfer).
  static PayLink? parse(String raw) {
    final text = westernDigits(raw.trim());
    if (RegExp(r'^pi_[A-Za-z0-9]+$').hasMatch(text)) return PayRequestLink(text);
    if (RegExp(r'^mnd_[A-Za-z0-9]+$').hasMatch(text)) return MandateLink(text);
    final link = RegExp(r'^teryaqpay://(pay|mandate|m|w)/([A-Za-z0-9_]+)$').firstMatch(text);
    if (link != null) {
      return switch (link[1]) {
        'pay' => link[2]!.startsWith('pi_') ? PayRequestLink(link[2]!) : null,
        'mandate' => link[2]!.startsWith('mnd_') ? MandateLink(link[2]!) : null,
        'm' => ShopLink(link[2]!.toUpperCase()),
        _ => RegExp(r'^70\d{10}$').hasMatch(link[2]!) ? PersonLink(link[2]!) : null,
      };
    }
    final digits = text.replaceAll(RegExp(r'[\s-]'), '');
    if (RegExp(r'^70\d{10}$').hasMatch(digits)) return PersonLink(digits);
    if (RegExp(r'^(?:\+963|00963|0)?9\d{8}$').hasMatch(digits)) return PersonLink(digits);
    return null;
  }

  static String forWallet(String number) => 'teryaqpay://w/$number';
}

class PayRequestLink extends PayLink {
  const PayRequestLink(this.id);
  final String id;
}

class MandateLink extends PayLink {
  const MandateLink(this.id);
  final String id;
}

class ShopLink extends PayLink {
  const ShopLink(this.code);
  final String code;
}

class PersonLink extends PayLink {
  const PersonLink(this.to);

  /// A wallet number or a phone number, as the transfer API accepts.
  final String to;
}
