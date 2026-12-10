import 'dart:math';

/// Money is integer minor units everywhere (SYP has 2): 750,000.00 SYP is
/// 75000000. Never a double.
abstract final class Money {
  /// 75000000 -> "750,000 ل.س"; 7500050 -> "75,000.50 ل.س".
  static String format(int minor, {bool symbol = true}) {
    final negative = minor < 0;
    final abs = minor.abs();
    final pounds = _group((abs ~/ 100).toString());
    final cents = abs % 100;
    final text = cents == 0 ? pounds : '$pounds.${cents.toString().padLeft(2, '0')}';
    return '${negative ? '-' : ''}$text${symbol ? ' ل.س' : ''}';
  }

  /// "+25,000 ل.س" / "-15,000 ل.س" for statements. The signed number is
  /// isolated left-to-right so the sign stays next to it in Arabic text.
  static String signed(int minor, {required bool incoming}) =>
      '\u2066${incoming ? '+' : '-'}${format(minor, symbol: false)}\u2069 ل.س';

  /// What the customer typed (whole pounds, Arabic or Western digits,
  /// commas allowed) -> minor units; null if it isn't an amount.
  static int? parse(String input) {
    final digits = westernDigits(input).replaceAll(RegExp(r'[,\s٬،]'), '');
    if (!RegExp(r'^\d{1,12}$').hasMatch(digits)) return null;
    final pounds = int.parse(digits);
    return pounds == 0 ? null : pounds * 100;
  }

  static String _group(String digits) {
    final out = StringBuffer();
    for (var i = 0; i < digits.length; i++) {
      if (i > 0 && (digits.length - i) % 3 == 0) out.write(',');
      out.write(digits[i]);
    }
    return out.toString();
  }
}

/// ٠١٢… / ۰۱۲… -> 012…, for numbers typed on an Arabic keyboard.
String westernDigits(String input) {
  const arabic = '٠١٢٣٤٥٦٧٨٩';
  const persian = '۰۱۲۳۴۵۶۷۸۹';
  final out = StringBuffer();
  for (final ch in input.split('')) {
    final a = arabic.indexOf(ch);
    final p = persian.indexOf(ch);
    out.write(a >= 0 ? '$a' : (p >= 0 ? '$p' : ch));
  }
  return out.toString();
}

/// A fresh Idempotency-Key for one money movement. Made once per payment
/// and reused on retries, so a lost response never means paying twice.
String newIdempotencyKey() {
  final r = Random.secure();
  return List.generate(16, (_) => r.nextInt(256).toRadixString(16).padLeft(2, '0')).join();
}

/// "700000000013" -> "7000 0000 0013".
String formatWalletNumber(String number) =>
    RegExp(r'^\d{12}$').hasMatch(number)
        ? '${number.substring(0, 4)} ${number.substring(4, 8)} ${number.substring(8)}'
        : number;

/// "+963933123456" -> "0933 123 456".
String formatPhone(String e164) {
  final m = RegExp(r'^\+963(9\d{2})(\d{3})(\d{3})$').firstMatch(e164);
  return m == null ? e164 : '0${m[1]} ${m[2]} ${m[3]}';
}
