// Bills and cards (Phase 6).

import 'models.dart';

int _int(Object? v) => v is int ? v : int.tryParse('$v') ?? 0;

class Biller {
  const Biller({required this.code, required this.name, required this.category, required this.accountLabel, required this.partial});

  factory Biller.fromJson(Json j) => Biller(
    code: '${j['code']}',
    name: '${j['name']}',
    category: '${j['category']}',
    accountLabel: '${j['account_label']}',
    partial: j['partial'] == true,
  );

  final String code;
  final String name;
  final String category;
  final String accountLabel;

  /// Any amount (top-ups) rather than exactly the bill.
  final bool partial;
}

class BillDue {
  const BillDue({required this.biller, required this.account, required this.amount, this.customerName, this.period, this.dueDate});

  factory BillDue.fromJson(Json j) => BillDue(
    biller: '${j['biller']}',
    account: '${j['account']}',
    amount: _int(j['amount_minor']),
    customerName: j['customer_name'] as String?,
    period: j['period'] as String?,
    dueDate: j['due_date'] as String?,
  );

  final String biller;
  final String account;
  final int amount;
  final String? customerName;
  final String? period;
  final String? dueDate;
}

class BillResult {
  const BillResult({required this.status, required this.statusLabel, required this.billerName, required this.amount, required this.reference, this.billerReference, this.failureReason, this.balanceAfter});

  factory BillResult.fromJson(Json j) => BillResult(
    status: '${j['status']}',
    statusLabel: '${j['status_label']}',
    billerName: '${j['biller_name']}',
    amount: _int(j['amount_minor']),
    reference: '${j['reference']}',
    billerReference: j['biller_reference'] as String?,
    failureReason: j['failure_reason'] as String?,
    balanceAfter: j['balance_after_minor'] as int?,
  );

  final String status; // paid | processing | refunded
  final String statusLabel;
  final String billerName;
  final int amount;
  final String reference;
  final String? billerReference;
  final String? failureReason;
  final int? balanceAfter;
}

class BankCard {
  const BankCard({required this.id, required this.brand, required this.masked, required this.expiry, required this.holderName, required this.status, required this.statusLabel, required this.dailyLimit});

  factory BankCard.fromJson(Json j) => BankCard(
    id: _int(j['id']),
    brand: '${j['brand']}',
    masked: '${j['masked']}',
    expiry: '${j['expiry']}',
    holderName: '${j['holder_name']}',
    status: '${j['status']}',
    statusLabel: '${j['status_label']}',
    dailyLimit: _int(j['daily_limit_minor']),
  );

  final int id;
  final String brand;
  final String masked;
  final String expiry;
  final String holderName;
  final String status;
  final String statusLabel;
  final int dailyLimit;

  bool get active => status == 'active';
}

class CardTx {
  const CardTx({required this.amount, required this.merchant, required this.status, required this.statusLabel, this.declineReason});

  factory CardTx.fromJson(Json j) => CardTx(
    amount: _int(j['amount_minor']),
    merchant: '${j['merchant_name']}',
    status: '${j['status']}',
    statusLabel: '${j['status_label']}',
    declineReason: j['decline_reason'] as String?,
  );

  final int amount;
  final String merchant;
  final String status;
  final String statusLabel;
  final String? declineReason;
}
