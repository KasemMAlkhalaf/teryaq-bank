import 'dart:convert';
import 'dart:typed_data';

import 'package:http/http.dart' as http;

import '../token_store.dart';
import 'models.dart';
import 'phase6_models.dart';

/// A failed API call: the backend's stable [code], its Arabic [message], and
/// per-field messages for validation errors.
class ApiException implements Exception {
  const ApiException(this.status, this.code, this.message, [this.details]);

  final int status;
  final String code;
  final String message;
  final Map<String, List<String>>? details;

  String? field(String name) => details?[name]?.first;

  @override
  String toString() => message;
}

/// A photo for identity verification, as bytes (works on phones and web).
class Upload {
  const Upload(this.bytes, this.filename);
  final Uint8List bytes;
  final String filename;
}

/// Client for the Teryaq Bank /api/v1. Responses are {"data", "meta"} or
/// {"error": {code, message, details}}. Money calls take an idempotency key
/// that the caller makes once per payment and reuses on retries.
class ApiClient {
  ApiClient({required String baseUrl, TokenStore? tokens, http.Client? client})
    : _base = baseUrl.replaceAll(RegExp(r'/+$'), ''),
      _tokens = tokens ?? MemoryTokenStore(),
      _client = client ?? http.Client();

  final String _base;
  final TokenStore _tokens;
  final http.Client _client;

  /// Set by the session: called when the server says the token is gone (401).
  void Function()? onSignedOut;

  Future<bool> hasToken() async => await _tokens.read() != null;
  Future<void> forgetToken() => _tokens.write(null);

  Future<Json?> _send(String method, String path, {Object? body, String? idempotencyKey}) async {
    final request = http.Request(method, Uri.parse('$_base/$path'))
      ..headers.addAll({'Accept': 'application/json', 'Accept-Language': 'ar'});
    if (body != null) {
      request.headers['Content-Type'] = 'application/json';
      request.body = jsonEncode(body);
    }
    if (idempotencyKey != null) request.headers['Idempotency-Key'] = idempotencyKey;
    await _authorize(request);
    return _handle(() => _client.send(request));
  }

  Future<void> _authorize(http.BaseRequest request) async {
    final token = await _tokens.read();
    if (token != null) request.headers['Authorization'] = 'Bearer $token';
  }

  Future<Json?> _handle(Future<http.StreamedResponse> Function() send) async {
    final http.Response response;
    try {
      response = await http.Response.fromStream(await send().timeout(const Duration(seconds: 20)));
    } catch (_) {
      throw const ApiException(0, 'network_error', 'تعذّر الاتصال بترياق بنك. تحقق من الإنترنت ثم حاول مجدداً.');
    }
    if (response.statusCode == 204) return null;
    Json? json;
    try {
      json = jsonDecode(utf8.decode(response.bodyBytes)) as Json;
    } catch (_) {}
    if (response.statusCode >= 400) {
      final error = json?['error'] as Json?;
      if (response.statusCode == 401 && await hasToken()) {
        await forgetToken();
        onSignedOut?.call();
      }
      throw ApiException(
        response.statusCode,
        error?['code'] as String? ?? 'http_error',
        error?['message'] as String? ?? 'تعذّر تنفيذ الطلب.',
        (error?['details'] as Json?)?.map((k, v) => MapEntry(k, [if (v is List) ...v.map((m) => '$m') else '$v'])),
      );
    }
    return json;
  }

  Json _data(Json? json) => json!['data'] as Json;

  // ------------------------------------------------------------ sign-in

  Future<Challenge> register({required String name, required String phone, required String password}) async =>
      Challenge.fromJson((await _send('POST', 'auth/register', body: {'name': name, 'phone': phone, 'password': password}))!);

  Future<Challenge> login({required String phone, required String password}) async =>
      Challenge.fromJson((await _send('POST', 'auth/login', body: {'phone': phone, 'password': password}))!);

  /// Step 2: the SMS code. Keeps the token in secure storage.
  Future<User> verifyLogin(String challengeId, String code) async {
    final d = _data(await _send('POST', 'auth/login/verify', body: {'challenge_id': challengeId, 'code': code}));
    await _tokens.write(d['token'] as String);
    return User.fromJson(d['user'] as Json);
  }

  Future<User> me() async => User.fromJson(_data(await _send('GET', 'auth/me')));

  Future<void> logout({bool everywhere = false}) async {
    try {
      await _send('POST', everywhere ? 'auth/logout-all' : 'auth/logout');
    } finally {
      await _tokens.write(null);
    }
  }

  /// Returns the dev code in local development (null otherwise).
  Future<String?> forgotPassword(String phone) async =>
      ((await _send('POST', 'auth/password/forgot', body: {'phone': phone}))?['meta'] as Json?)?['dev_code'] as String?;

  Future<String> resetPassword({required String phone, required String code, required String password}) async =>
      '${_data(await _send('POST', 'auth/password/reset', body: {'phone': phone, 'code': code, 'password': password}))['message']}';

  Future<void> changePassword(String current, String next) =>
      _send('POST', 'auth/password/change', body: {'current_password': current, 'password': next});

  // ------------------------------------------------------------ PIN

  Future<void> setPin(String pin, {String? currentPin}) =>
      _send('POST', 'me/pin', body: {'pin': pin, 'pin_confirmation': pin, 'current_pin': ?currentPin});

  Future<String?> forgotPin() async => ((await _send('POST', 'me/pin/forgot'))?['meta'] as Json?)?['dev_code'] as String?;

  Future<void> resetPin(String code, String pin) =>
      _send('POST', 'me/pin/reset', body: {'code': code, 'pin': pin, 'pin_confirmation': pin});

  // ------------------------------------------------------------ wallet

  Future<Wallet> wallet() async => Wallet.fromJson(_data(await _send('GET', 'wallet')));

  Future<Paged<Movement>> movements({int page = 1, int perPage = 20, String? type}) async {
    final json = await _send('GET', 'wallet/transactions?page=$page&per_page=$perPage${type == null ? '' : '&type=$type'}');
    final meta = json!['meta'] as Json;
    return Paged([for (final m in json['data'] as List) Movement.fromJson(m as Json)], meta['page'] as int, meta['last_page'] as int);
  }

  // ------------------------------------------------------------ transfers

  Future<TransferPreview> previewTransfer(String to, int amount) async =>
      TransferPreview.fromJson(_data(await _send('POST', 'transfers/preview', body: {'to': to, 'amount_minor': amount})));

  Future<Receipt> transfer({required String to, required int amount, String? note, required String pin, required String key}) async {
    final d = _data(await _send('POST', 'transfers', body: {'to': to, 'amount_minor': amount, 'note': ?note, 'pin': pin}, idempotencyKey: key));
    return Receipt(
      title: 'تحويل إلى ${(d['to'] as Json?)?['name'] ?? ''}',
      reference: '${d['reference']}',
      amount: d['amount_minor'] as int,
      fee: d['fee_minor'] as int? ?? 0,
      balanceAfter: d['balance_after_minor'] as int?,
      note: d['note'] as String?,
    );
  }

  // ------------------------------------------------------------ cash-out

  Future<int> cashOutFee(int amount) async => _data(await _send('POST', 'withdrawals/quote', body: {'amount_minor': amount}))['fee_minor'] as int;

  Future<Withdrawal> requestCashOut({required int amount, required String pin, required String key}) async =>
      Withdrawal.fromJson(_data(await _send('POST', 'withdrawals', body: {'amount_minor': amount, 'pin': pin}, idempotencyKey: key)));

  Future<List<Withdrawal>> withdrawals() async =>
      [for (final w in (await _send('GET', 'withdrawals'))!['data'] as List) Withdrawal.fromJson(w as Json)];

  Future<Withdrawal> cancelCashOut(int id) async => Withdrawal.fromJson(_data(await _send('POST', 'withdrawals/$id/cancel')));

  // ------------------------------------------------------------ paying merchants

  Future<PayRequest> payRequest(String id) async => PayRequest.fromJson(_data(await _send('GET', 'pay/intents/$id')));

  Future<Receipt> payRequestNow(String id, {required String pin, required String key}) async =>
      _payReceipt(_data(await _send('POST', 'pay/intents/$id', body: {'pin': pin}, idempotencyKey: key)));

  Future<Shop> shop(String code) async => Shop.fromJson(_data(await _send('GET', 'pay/merchants/$code')));

  Future<Receipt> payShop(String code, {required int amount, String? note, required String pin, required String key}) async =>
      _payReceipt(_data(await _send('POST', 'pay/merchants/$code', body: {'amount_minor': amount, 'note': ?note, 'pin': pin}, idempotencyKey: key)));

  Receipt _payReceipt(Json d) => Receipt(
    title: 'دفع إلى ${d['merchant']}',
    reference: '${d['reference']}',
    amount: d['amount_minor'] as int,
    balanceAfter: d['balance_after_minor'] as int?,
  );

  // ------------------------------------------------------------ automatic payments

  Future<List<Mandate>> mandates() async => [for (final m in (await _send('GET', 'pay/mandates'))!['data'] as List) Mandate.fromJson(m as Json)];

  Future<Mandate> mandate(String id) async => Mandate.fromJson(_data(await _send('GET', 'pay/mandates/$id')));

  Future<Mandate> approveMandate(String id, String pin) async =>
      Mandate.fromJson(_data(await _send('POST', 'pay/mandates/$id/approve', body: {'pin': pin})));

  Future<Mandate> revokeMandate(String id) async => Mandate.fromJson(_data(await _send('POST', 'pay/mandates/$id/revoke')));

  // ------------------------------------------------------------ identity (KYC)

  Future<KycStatus> kyc() async => KycStatus.fromJson(_data(await _send('GET', 'kyc')));

  Future<void> submitKyc({
    required String idType,
    required String idNumber,
    required String fullName,
    required String birthDate,
    required Upload front,
    Upload? back,
    required Upload selfie,
  }) async {
    final request = http.MultipartRequest('POST', Uri.parse('$_base/kyc'))
      ..headers.addAll({'Accept': 'application/json', 'Accept-Language': 'ar'})
      ..fields.addAll({'id_type': idType, 'id_number': idNumber, 'full_name': fullName, 'birth_date': birthDate});
    for (final (field, file) in [('front', front), ('back', back), ('selfie', selfie)]) {
      if (file != null) request.files.add(http.MultipartFile.fromBytes(field, file.bytes, filename: file.filename));
    }
    await _authorize(request);
    await _handle(() => _client.send(request));
  }

  // ------------------------------------------------------------ merchant owner

  /// The signed-in user's business, or null if they have none.
  Future<MerchantAccount?> myMerchant() async {
    try {
      return MerchantAccount.fromJson(_data(await _send('GET', 'merchants/mine')));
    } on ApiException catch (e) {
      if (e.code == 'merchant_not_found') return null;
      rethrow;
    }
  }

  Future<Settlement> settlement() async => Settlement.fromJson(_data(await _send('GET', 'merchants/mine/settlement')));

  /// Asks for an amount; the customer opens it by touch or QR code.
  Future<ShopPayment> requestShopPayment({required int amount, String? note, required String key}) async =>
      ShopPayment.fromJson(_data(await _send('POST', 'merchants/mine/payments', body: {'amount_minor': amount, 'description': ?note}, idempotencyKey: key)));

  Future<ShopPayment> shopPayment(String id) async => ShopPayment.fromJson(_data(await _send('GET', 'merchants/mine/payments/$id')));

  Future<void> cancelShopPayment(String id) => _send('POST', 'merchants/mine/payments/$id/cancel');

  Future<Receipt> payout({required int amount, required String pin, required String key}) async {
    final d = _data(await _send('POST', 'merchants/mine/payouts', body: {'amount_minor': amount, 'pin': pin}, idempotencyKey: key));
    return Receipt(title: 'تحويل إلى محفظتك الشخصية', reference: '${d['reference']}', amount: d['amount_minor'] as int);
  }

  // ------------------------------------------------------------ agent

  Future<AgentFloat> agentFloat() async => AgentFloat.fromJson(_data(await _send('GET', 'agent')));

  Future<Receipt> agentCashIn({required String to, required int amount, required String pin, required String key}) async {
    final d = _data(await _send('POST', 'agent/cash-in', body: {'to': to, 'amount_minor': amount, 'pin': pin}, idempotencyKey: key));
    return Receipt(
      title: 'إيداع لـ ${(d['customer'] as Json?)?['name'] ?? ''}',
      reference: '${d['reference']}',
      amount: d['amount_minor'] as int,
      balanceAfter: d['float_balance_after_minor'] as int?,
    );
  }

  Future<Receipt> agentCashOut({required String phone, required String code, required int amount, required String pin, required String key}) async {
    final d = _data(await _send('POST', 'agent/cash-out', body: {'phone': phone, 'code': code, 'amount_minor': amount, 'pin': pin}, idempotencyKey: key));
    return Receipt(
      title: 'سلّم العميل المبلغ نقداً',
      reference: '${d['reference']}',
      amount: d['pay_cash_minor'] as int,
      balanceAfter: d['float_balance_after_minor'] as int?,
    );
  }

  // ------------------------------------------------------------ bills

  Future<List<Biller>> billers() async => [for (final b in (await _send('GET', 'bills/billers'))!['data'] as List) Biller.fromJson(b as Json)];

  Future<BillDue> inquireBill(String biller, String account) async =>
      BillDue.fromJson(_data(await _send('POST', 'bills/inquiry', body: {'biller': biller, 'account': account})));

  Future<BillResult> payBill({required String biller, required String account, required int amount, required String pin, required String key}) async =>
      BillResult.fromJson(_data(await _send('POST', 'bills/pay', body: {'biller': biller, 'account': account, 'amount_minor': amount, 'pin': pin}, idempotencyKey: key)));

  // ------------------------------------------------------------ cards

  /// The cards, and whether the bank offers them at all (meta.enabled).
  Future<(List<BankCard>, bool)> cards() async {
    final json = (await _send('GET', 'cards'))!;
    return ([for (final c in json['data'] as List) BankCard.fromJson(c as Json)], (json['meta'] as Json?)?['enabled'] == true);
  }

  Future<BankCard> issueCard(String pin) async => BankCard.fromJson(_data(await _send('POST', 'cards', body: {'pin': pin})));

  Future<BankCard> setCardStatus(int id, String action) async =>
      BankCard.fromJson(_data(await _send('POST', 'cards/$id/status', body: {'action': action})));

  Future<List<CardTx>> cardTransactions(int id) async =>
      [for (final t in (await _send('GET', 'cards/$id/transactions'))!['data'] as List) CardTx.fromJson(t as Json)];
}
