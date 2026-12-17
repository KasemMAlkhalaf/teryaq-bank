import 'dart:convert';

import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:teryaq_bank/core/api/api_client.dart';
import 'package:teryaq_bank/core/token_store.dart';

/// A small in-memory Teryaq Bank, close enough to the real contract (paths,
/// shapes, error codes, Arabic messages) to drive the screens in tests.
class FakeBank {
  final store = MemoryTokenStore();
  final requests = <http.Request>[];
  int balance = 75000000;
  String pin = '246810';
  final movements = <Map<String, dynamic>>[];
  final paidKeys = <String, Map<String, dynamic>>{};
  bool expireTokens = false;
  List<String> roles = ['customer'];
  int agentFloat = 500000000;
  String mandateStatus = 'pending';

  /// The signed-in user owns a shop, and the status of what it asked for.
  bool merchant = false;
  String shopPayment = 'requires_payment';

  Map<String, dynamic> get _mandate => {
    'id': 'mnd_test', 'merchant': {'name': 'جيم برو (تجريبي)', 'category': 'services'}, 'description': 'اشتراك شهري',
    'max_amount_minor': 15000000, 'interval_days': 25, 'status': mandateStatus,
    'status_label': {'pending': 'بانتظار موافقتك', 'active': 'مفعّل', 'revoked': 'ملغى'}[mandateStatus], 'approvable': mandateStatus == 'pending',
  };

  ApiClient client() => ApiClient(baseUrl: 'http://bank.test/api/v1', tokens: store, client: MockClient(_handle));

  http.Response _json(Object body, [int status = 200]) => http.Response.bytes(utf8.encode(jsonEncode(body)), status);

  http.Response _error(int status, String code, String message, [Map<String, dynamic>? details]) =>
      _json({'error': {'code': code, 'message': message, 'details': ?details}}, status);

  Map<String, dynamic> get user => {
    'id': 1, 'name': 'رامي حداد', 'phone': '+963999000011', 'phone_verified': true,
    'kyc': {'level': 1, 'label': 'أساسي'}, 'pin_set': true, 'security_hold_until': null, 'roles': roles,
  };

  void _move(String type, String label, bool incoming, int amount, String? who, {String? note}) {
    balance += incoming ? amount : -amount;
    movements.insert(0, {
      'id': movements.length + 1, 'reference': 'TB261117TEST${movements.length}', 'type': type, 'type_label': label,
      'flow': incoming ? 'in' : 'out', 'amount_minor': amount, 'balance_after_minor': balance, 'note': note,
      'counterparty': who == null ? null : {'name': who}, 'fee_minor': 0, 'posted_at': '2026-11-17T10:00:00+00:00',
    });
  }

  Future<http.Response> _handle(http.Request r) async {
    requests.add(r);
    final path = r.url.path.replaceFirst('/api/v1/', '');
    final body = r.body.isEmpty ? <String, dynamic>{} : jsonDecode(r.body) as Map<String, dynamic>;
    final authed = r.headers['Authorization'] == 'Bearer tok-1';

    if (path == 'auth/login') {
      if (body['password'] != 'Demo12345') return _error(401, 'invalid_credentials', 'رقم الهاتف أو كلمة المرور غير صحيحة.');
      return _json({'data': {'challenge_id': 'ch-1', 'sent_to': '•••• ••• 011', 'code_sent': true, 'message': 'أرسلنا رمز الدخول إلى رقمك.'}, 'meta': {'dev_code': '123456'}}, 202);
    }
    if (path == 'auth/login/verify') {
      if (body['code'] != '123456') return _error(422, 'code_invalid', 'الرمز غير صحيح أو انتهت صلاحيته.');
      return _json({'data': {'user': user, 'token': 'tok-1', 'token_type': 'Bearer'}});
    }
    if (!authed || expireTokens) return _error(401, 'unauthenticated', 'يجب تسجيل الدخول.');

    bool pinOk() => body['pin'] == pin;
    http.Response badPin() => _error(422, 'pin_invalid', 'الرقم السري غير صحيح. بقي لك 4 محاولات.', {'attempts_left': 4});

    switch ((r.method, path)) {
      case ('GET', 'agent') when roles.contains('agent'):
        return _json({'data': {'number': '700000000393', 'number_display': '7000 0000 0393', 'business_name': 'محل الأمانة',
          'balance_minor': agentFloat, 'status': 'active', 'status_label': 'فعّال'}});
      case ('GET', 'auth/me'):
        return _json({'data': user});
      case ('POST', 'auth/logout'):
        return http.Response('', 204);
      case ('GET', 'wallet'):
        return _json({'data': {
          'number': '700000000112', 'number_display': '7000 0000 0112', 'currency': 'SYP', 'balance_minor': balance,
          'status': 'active', 'status_label': 'فعّال', 'pin_set': true, 'security_hold_until': null,
          'kyc': {'level': 1, 'label': 'أساسي', 'limits': {'max_balance_minor': 200000000, 'daily_out_minor': 50000000, 'monthly_out_minor': 500000000}},
        }});
      case ('GET', 'wallet/transactions'):
        final per = int.parse(r.url.queryParameters['per_page'] ?? '20');
        return _json({'data': movements.take(per).toList(), 'meta': {'page': 1, 'per_page': per, 'total': movements.length, 'last_page': 1}});
      case ('POST', 'transfers/preview'):
        if (body['to'] != '0999000012') return _error(404, 'recipient_not_found', 'لا توجد محفظة ترياق بنك بهذا الرقم.');
        final amount = body['amount_minor'] as int;
        return _json({'data': {
          'recipient': {'name': 'لينا', 'wallet': '•••• 0120'}, 'amount_minor': amount, 'fee_minor': 0, 'total_minor': amount,
          'balance_after_minor': balance - amount, 'remaining': {'daily_out_minor': 50000000},
        }});
      case ('POST', 'transfers'):
        final key = r.headers['Idempotency-Key'];
        if (key == null) return _error(400, 'idempotency_key_required', 'يلزم مفتاح العملية.');
        if (paidKeys[key] != null) return _json({'data': paidKeys[key]}, 201);
        if (!pinOk()) return badPin();
        _move('transfer', 'تحويل', false, body['amount_minor'] as int, 'لينا', note: body['note'] as String?);
        return _json({'data': paidKeys[key] = {
          'reference': movements.first['reference'], 'amount_minor': body['amount_minor'], 'fee_minor': 0,
          'to': {'name': 'لينا'}, 'note': body['note'], 'balance_after_minor': balance,
        }}, 201);
      case ('POST', 'withdrawals/quote'):
        return _json({'data': {'fee_minor': 50000}});
      case ('POST', 'withdrawals'):
        if (!pinOk()) return badPin();
        _move('withdrawal', 'سحب', false, (body['amount_minor'] as int) + 50000, null);
        return _json({'data': {'id': 1, 'amount_minor': body['amount_minor'], 'fee_minor': 50000, 'status': 'pending', 'status_label': 'بانتظار الاستلام من وكيل', 'code': '804211', 'expires_at': DateTime.now().add(const Duration(minutes: 30)).toUtc().toIso8601String()}}, 201);
      case ('GET', 'withdrawals'):
        return _json({'data': []});
      case ('GET', 'pay/intents/pi_test'):
        return _json({'data': {'id': 'pi_test', 'merchant': {'name': 'ترياق ماركت (تجريبي)', 'category': 'online'}, 'amount_minor': 9000000, 'description': 'طلب TM-1', 'reference': 'TM-1', 'status': 'requires_payment', 'status_label': 'بانتظار الدفع', 'payable': true, 'fee_minor': 0}});
      case ('POST', 'pay/intents/pi_test'):
        if (!pinOk()) return badPin();
        _move('payment', 'دفع', false, 9000000, 'ترياق ماركت (تجريبي)');
        return _json({'data': {'payment': 'pi_test', 'reference': movements.first['reference'], 'merchant': 'ترياق ماركت (تجريبي)', 'amount_minor': 9000000, 'fee_minor': 0, 'balance_after_minor': balance}});
      case ('GET', 'pay/mandates'):
        return _json({'data': [if (mandateStatus != 'pending') _mandate]});
      case ('GET', 'pay/mandates/mnd_test'):
        return _json({'data': _mandate});
      case ('POST', 'pay/mandates/mnd_test/approve'):
        if (!pinOk()) return badPin();
        mandateStatus = 'active';
        return _json({'data': _mandate});
      case ('POST', 'pay/mandates/mnd_test/revoke'):
        mandateStatus = 'revoked';
        return _json({'data': _mandate});
      case ('GET', 'bills/billers'):
        return _json({'data': [
          {'code': 'demo-electricity', 'name': 'الكهرباء (تجريبي)', 'category': 'electricity', 'account_label': 'رقم الاشتراك', 'partial': false},
          {'code': 'demo-mobile', 'name': 'رصيد موبايل (تجريبي)', 'category': 'mobile_topup', 'account_label': 'رقم الموبايل', 'partial': true},
        ]});
      case ('POST', 'bills/inquiry'):
        return _json({'data': {'biller': body['biller'], 'account': body['account'], 'customer_name': 'مشترك تجريبي', 'amount_minor': 4500000, 'period': '2026-10', 'due_date': '2026-11-30', 'partial': false}});
      case ('POST', 'bills/pay'):
        if (!pinOk()) return badPin();
        final refused = '${body['account']}'.endsWith('9');
        if (!refused) _move('payment', 'دفع', false, body['amount_minor'] as int, 'الكهرباء (تجريبي)');
        return _json({'data': {
          'reference': 'BP1', 'biller_name': 'الكهرباء (تجريبي)', 'amount_minor': body['amount_minor'],
          'status': refused ? 'refunded' : 'paid', 'status_label': refused ? 'لم تتم وأعيد المبلغ' : 'مدفوعة',
          'biller_reference': refused ? null : 'DEMO-ABC', 'failure_reason': refused ? 'رفضت الجهة الدفعة (تجريبي).' : null,
          'balance_after_minor': balance,
        }}, 201);
      case ('GET', 'cards'):
        return _json({'data': [], 'meta': {'enabled': true, 'min_kyc_level': 2}});
      case ('POST', 'merchants/mine/payments'):
      case ('GET', 'merchants/mine/payments/pi_shop'):
        return _json({'data': {'id': 'pi_shop', 'status': shopPayment, 'amount_minor': 2500000, 'qr_payload': 'teryaqpay://pay/pi_shop',
          'net_minor': shopPayment == 'succeeded' ? 2475000 : null, 'ledger_reference': shopPayment == 'succeeded' ? 'TB1' : null}});
      case ('POST', 'merchants/mine/payments/pi_shop/cancel'):
        shopPayment = 'cancelled';
        return _json({'data': {'id': 'pi_shop', 'status': shopPayment, 'amount_minor': 2500000, 'qr_payload': 'teryaqpay://pay/pi_shop'}});
      case ('GET', 'merchants/mine/settlement') when merchant:
        return _json({'data': {'date': '2026-12-17', 'payments': {'count': 0, 'gross_minor': 0, 'fees_minor': 0}, 'refunds': {'amount_minor': 0}, 'net_minor': 0, 'payouts_minor': 0}});
      case ('GET', 'merchants/mine') when merchant:
        return _json({'data': {'name': 'بقالة الحي (تجريبي)', 'code': 'K7Q2MX9A', 'status': 'active', 'status_label': 'فعّال', 'fee_bp': 100,
          'qr_payload': 'teryaqpay://m/K7Q2MX9A', 'wallet': {'balance_minor': 0}}});
      case ('GET', 'merchants/mine'):
        return _error(404, 'merchant_not_found', 'لا يوجد حساب تاجر لهذا المستخدم.');
    }
    return _error(404, 'not_found', 'العنصر المطلوب غير موجود.');
  }
}
