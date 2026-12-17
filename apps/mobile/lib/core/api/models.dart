// Typed views of the Teryaq Bank API responses (see backend docs/README).

typedef Json = Map<String, dynamic>;

int _int(Object? v) => v is int ? v : int.tryParse('$v') ?? 0;
DateTime? _date(Object? v) => v == null ? null : DateTime.tryParse('$v')?.toLocal();

class User {
  const User({
    required this.id,
    required this.name,
    required this.phone,
    required this.kycLevel,
    required this.kycLabel,
    required this.pinSet,
    required this.roles,
    this.securityHoldUntil,
  });

  factory User.fromJson(Json j) => User(
    id: _int(j['id']),
    name: '${j['name']}',
    phone: '${j['phone']}',
    kycLevel: _int((j['kyc'] as Json?)?['level']),
    kycLabel: '${(j['kyc'] as Json?)?['label'] ?? ''}',
    pinSet: j['pin_set'] == true,
    roles: [for (final r in (j['roles'] as List? ?? const [])) '$r'],
    securityHoldUntil: _date(j['security_hold_until']),
  );

  final int id;
  final String name;
  final String phone;
  final int kycLevel;
  final String kycLabel;
  final bool pinSet;
  final List<String> roles;
  final DateTime? securityHoldUntil;

  bool get isAgent => roles.contains('agent');
  bool get onHold => securityHoldUntil != null && securityHoldUntil!.isAfter(DateTime.now());
}

/// Step 1 of a sign-in: the password was right, an SMS code is on its way.
class Challenge {
  const Challenge({required this.id, required this.sentTo, required this.message, this.devCode});

  factory Challenge.fromJson(Json body) {
    final d = body['data'] as Json;
    return Challenge(
      id: '${d['challenge_id']}',
      sentTo: '${d['sent_to']}',
      message: '${d['message']}',
      devCode: (body['meta'] as Json?)?['dev_code'] as String?,
    );
  }

  final String id;
  final String sentTo;
  final String message;

  /// Local development only (the API returns it when no SMS provider exists).
  final String? devCode;
}

class Limits {
  const Limits({required this.maxBalance, required this.dailyOut, required this.monthlyOut});

  factory Limits.fromJson(Json j) => Limits(
    maxBalance: _int(j['max_balance_minor']),
    dailyOut: _int(j['daily_out_minor']),
    monthlyOut: _int(j['monthly_out_minor']),
  );

  final int maxBalance;
  final int dailyOut;
  final int monthlyOut;
}

class Wallet {
  const Wallet({
    required this.number,
    required this.balance,
    required this.status,
    required this.statusLabel,
    required this.kycLevel,
    required this.kycLabel,
    required this.limits,
    required this.pinSet,
    this.securityHoldUntil,
  });

  factory Wallet.fromJson(Json j) {
    final kyc = j['kyc'] as Json;
    return Wallet(
      number: '${j['number']}',
      balance: _int(j['balance_minor']),
      status: '${j['status']}',
      statusLabel: '${j['status_label']}',
      kycLevel: _int(kyc['level']),
      kycLabel: '${kyc['label']}',
      limits: Limits.fromJson(kyc['limits'] as Json),
      pinSet: j['pin_set'] == true,
      securityHoldUntil: _date(j['security_hold_until']),
    );
  }

  final String number;
  final int balance;
  final String status;
  final String statusLabel;
  final int kycLevel;
  final String kycLabel;
  final Limits limits;
  final bool pinSet;
  final DateTime? securityHoldUntil;

  bool get frozen => status != 'active';
}

/// One line of a statement, from the holder's point of view.
class Movement {
  const Movement({
    required this.id,
    required this.reference,
    required this.type,
    required this.typeLabel,
    required this.incoming,
    required this.amount,
    required this.balanceAfter,
    required this.postedAt,
    this.counterparty,
    this.note,
    this.fee = 0,
  });

  factory Movement.fromJson(Json j) => Movement(
    id: _int(j['id']),
    reference: '${j['reference']}',
    type: '${j['type']}',
    typeLabel: '${j['type_label']}',
    incoming: j['flow'] == 'in',
    amount: _int(j['amount_minor']),
    balanceAfter: _int(j['balance_after_minor']),
    postedAt: _date(j['posted_at']) ?? DateTime.now(),
    counterparty: (j['counterparty'] as Json?)?['name'] as String?,
    note: j['note'] as String?,
    fee: _int(j['fee_minor']),
  );

  final int id;
  final String reference;
  final String type;
  final String typeLabel;
  final bool incoming;
  final int amount;
  final int balanceAfter;
  final DateTime postedAt;
  final String? counterparty;
  final String? note;
  final int fee;

  /// "تحويل إلى سارة م." / "دفع إلى بقالة الحي" / "إيداع نقدي".
  String get title {
    final who = counterparty;
    if (who == null) return typeLabel;
    return switch (type) {
      'transfer' => incoming ? 'تحويل من $who' : 'تحويل إلى $who',
      'payment' => 'دفع إلى $who',
      'refund' => 'استرداد من $who',
      'deposit' => 'إيداع لدى $who',
      _ => '$typeLabel · $who',
    };
  }
}

class Paged<T> {
  const Paged(this.items, this.page, this.lastPage);
  final List<T> items;
  final int page;
  final int lastPage;
  bool get hasMore => page < lastPage;
}

class TransferPreview {
  const TransferPreview({required this.recipientName, required this.recipientWallet, required this.amount, required this.fee, required this.total, required this.balanceAfter, required this.dailyLeft});

  factory TransferPreview.fromJson(Json j) => TransferPreview(
    recipientName: '${(j['recipient'] as Json)['name']}',
    recipientWallet: '${(j['recipient'] as Json)['wallet']}',
    amount: _int(j['amount_minor']),
    fee: _int(j['fee_minor']),
    total: _int(j['total_minor']),
    balanceAfter: _int(j['balance_after_minor']),
    dailyLeft: _int((j['remaining'] as Json?)?['daily_out_minor']),
  );

  final String recipientName;
  final String recipientWallet;
  final int amount;
  final int fee;
  final int total;
  final int balanceAfter;
  final int dailyLeft;
}

/// What the app shows after any successful movement.
class Receipt {
  const Receipt({required this.title, required this.reference, required this.amount, this.fee = 0, this.balanceAfter, this.note});

  final String title;
  final String reference;
  final int amount;
  final int fee;
  final int? balanceAfter;
  final String? note;
}

class Withdrawal {
  const Withdrawal({required this.id, required this.amount, required this.fee, required this.status, required this.statusLabel, required this.expiresAt, this.code});

  factory Withdrawal.fromJson(Json j) => Withdrawal(
    id: _int(j['id']),
    amount: _int(j['amount_minor']),
    fee: _int(j['fee_minor']),
    status: '${j['status']}',
    statusLabel: '${j['status_label']}',
    expiresAt: _date(j['expires_at']) ?? DateTime.now(),
    code: j['code'] as String?,
  );

  final int id;
  final int amount;
  final int fee;
  final String status;
  final String statusLabel;
  final DateTime expiresAt;
  final String? code;

  bool get open => status == 'pending' && expiresAt.isAfter(DateTime.now());
}

class PayRequest {
  const PayRequest({required this.id, required this.merchant, required this.amount, required this.payable, required this.statusLabel, this.description, this.reference});

  factory PayRequest.fromJson(Json j) => PayRequest(
    id: '${j['id']}',
    merchant: '${(j['merchant'] as Json)['name']}',
    amount: _int(j['amount_minor']),
    payable: j['payable'] == true,
    statusLabel: '${j['status_label']}',
    description: j['description'] as String?,
    reference: j['reference'] as String?,
  );

  final String id;
  final String merchant;
  final int amount;
  final bool payable;
  final String statusLabel;
  final String? description;
  final String? reference;
}

/// The same request seen by the shop's owner, who waits for it to be paid.
class ShopPayment {
  const ShopPayment({required this.id, required this.status, required this.amount, required this.link, this.net, this.reference});

  factory ShopPayment.fromJson(Json j) => ShopPayment(
    id: '${j['id']}',
    status: '${j['status']}',
    amount: _int(j['amount_minor']),
    link: '${j['qr_payload']}',
    net: j['net_minor'] as int?,
    reference: j['ledger_reference'] as String?,
  );

  final String id;
  final String status;
  final int amount;

  /// teryaqpay://pay/{id}
  final String link;
  final int? net;
  final String? reference;

  bool get waiting => status == 'requires_payment';
  bool get paid => status == 'succeeded';
}

/// An automatic payment a merchant asks for, or the customer has approved.
class Mandate {
  const Mandate({required this.id, required this.merchant, required this.description, required this.maxAmount, required this.intervalDays, required this.status, required this.statusLabel, required this.approvable});

  factory Mandate.fromJson(Json j) => Mandate(
    id: '${j['id']}',
    merchant: '${(j['merchant'] as Json)['name']}',
    description: '${j['description'] ?? ''}',
    maxAmount: _int(j['max_amount_minor']),
    intervalDays: _int(j['interval_days']),
    status: '${j['status']}',
    statusLabel: '${j['status_label']}',
    approvable: j['approvable'] == true,
  );

  final String id;
  final String merchant;
  final String description;
  final int maxAmount;
  final int intervalDays;
  final String status;
  final String statusLabel;
  final bool approvable;

  bool get active => status == 'active';
}

class Shop {
  const Shop({required this.code, required this.name, required this.category});

  factory Shop.fromJson(Json j) => Shop(code: '${j['code']}', name: '${j['name']}', category: '${j['category_label'] ?? ''}');

  final String code;
  final String name;
  final String category;
}

class KycStatus {
  const KycStatus({required this.level, required this.label, this.submissionStatus, this.submissionLabel, this.rejectionReason, this.nextLimits});

  factory KycStatus.fromJson(Json j) {
    final s = j['submission'] as Json?;
    final next = j['next_level_limits'] as Json?;
    return KycStatus(
      level: _int(j['level']),
      label: '${j['label']}',
      submissionStatus: s?['status'] as String?,
      submissionLabel: s?['status_label'] as String?,
      rejectionReason: s?['rejection_reason'] as String?,
      nextLimits: next == null ? null : Limits.fromJson(next),
    );
  }

  final int level;
  final String label;
  final String? submissionStatus;
  final String? submissionLabel;
  final String? rejectionReason;
  final Limits? nextLimits;

  bool get pending => submissionStatus == 'pending';
}

class MerchantAccount {
  const MerchantAccount({required this.name, required this.code, required this.status, required this.statusLabel, required this.balance, required this.feeBp, this.qrPayload});

  factory MerchantAccount.fromJson(Json j) => MerchantAccount(
    name: '${j['name']}',
    code: '${j['code']}',
    status: '${j['status']}',
    statusLabel: '${j['status_label']}',
    balance: _int((j['wallet'] as Json?)?['balance_minor']),
    feeBp: _int(j['fee_bp']),
    qrPayload: j['qr_payload'] as String?,
  );

  final String name;
  final String code;
  final String status;
  final String statusLabel;
  final int balance;
  final int feeBp;
  final String? qrPayload;

  bool get active => status == 'active';
}

class Settlement {
  const Settlement({required this.count, required this.gross, required this.fees, required this.refunds, required this.net, required this.payouts});

  factory Settlement.fromJson(Json j) => Settlement(
    count: _int((j['payments'] as Json)['count']),
    gross: _int((j['payments'] as Json)['gross_minor']),
    fees: _int((j['payments'] as Json)['fees_minor']),
    refunds: _int((j['refunds'] as Json)['amount_minor']),
    net: _int(j['net_minor']),
    payouts: _int(j['payouts_minor']),
  );

  final int count;
  final int gross;
  final int fees;
  final int refunds;
  final int net;
  final int payouts;
}

class AgentFloat {
  const AgentFloat({required this.businessName, required this.number, required this.balance});

  factory AgentFloat.fromJson(Json j) => AgentFloat(businessName: '${j['business_name']}', number: '${j['number']}', balance: _int(j['balance_minor']));

  final String businessName;
  final String number;
  final int balance;
}
