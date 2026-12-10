/** Shapes of the bank's staff API (backend resources). */

export interface Overview {
  queues: Partial<Record<'kyc_pending' | 'aml_open' | 'merchants_pending' | 'ledger_requests_pending' | 'cash_outs_pending' | 'bills_processing', number>>;
  money?: {
    customer_wallets: { count: number; balance_minor: number };
    merchant_wallets: { count: number; balance_minor: number };
    agent_floats: { count: number; balance_minor: number };
    system: { id: number; number: string; name: string; balance_minor: number }[];
    today: { type: string; entries: number; volume_minor: number }[];
  };
  ledger?: { ok: boolean; checked_at: string; entries: number };
  customers: { count: number };
}

export interface StaffUser {
  id: number;
  name: string;
  phone: string;
  phone_verified: boolean;
  kyc: { level: number; label: string };
  pin_set: boolean;
  security_hold_until: string | null;
  roles: string[];
  status: 'active' | 'suspended';
  suspension_reason: string | null;
  last_login_at: string | null;
  created_at: string;
}

export interface Account {
  id: number;
  number: string;
  number_display: string;
  type: 'customer_wallet' | 'merchant_wallet' | 'agent_wallet' | 'system';
  type_label: string;
  name: string | null;
  owner: { id: number; name: string; phone: string; kyc_level: number } | null;
  currency: string;
  normal_side: string;
  balance_minor: number;
  status: 'active' | 'frozen' | 'closed';
  status_label: string;
  frozen_at: string | null;
  frozen_reason: string | null;
  opened_at: string;
}

export interface Line {
  id: number;
  reference: string;
  type: string;
  type_label: string;
  description: string;
  flow: 'in' | 'out';
  amount_minor: number;
  balance_after_minor: number;
  counterparty: { name: string; wallet: string } | null;
  posted_at: string;
}

export interface Entry {
  reference: string;
  type: string;
  type_label: string;
  description: string;
  posted_at: string;
  created_by: { id: number; name: string } | null;
  reverses: string | null;
  reversed_by: string | null;
  metadata: Record<string, unknown> | null;
  lines: { account: string; account_name: string | null; direction: 'debit' | 'credit'; amount_minor: number; balance_after_minor: number }[];
}

export interface Verify {
  ok: boolean;
  checked_at: string;
  accounts: number;
  entries: number;
  unbalanced_entries: string[];
  mismatched_accounts: { number: string; stored_minor: number; computed_minor: number; last_line_minor: number | null }[];
  trial_balance: { currency: string; debit_normal_minor: number; credit_normal_minor: number; balanced: boolean }[];
}

export interface KycItem {
  id: number;
  status: 'pending' | 'approved' | 'rejected';
  status_label: string;
  user: { id: number; name: string; phone: string; kyc_level: number };
  id_type: string;
  id_type_label: string;
  id_number: string;
  full_name: string;
  birth_date: string;
  rejection_reason: string | null;
  reviewed_by: string | null;
  reviewed_at: string | null;
  submitted_at: string;
  documents: { id: number; kind: string; kind_label: string; mime: string; size: number }[] | null;
}

export interface AmlAlert {
  id: number;
  rule: string;
  rule_label: string;
  severity: 'low' | 'medium' | 'high';
  status: 'open' | 'cleared' | 'escalated';
  status_label: string;
  user: { id: number; name: string; phone: string };
  details: Record<string, unknown>;
  review_note: string | null;
  reviewed_by: string | null;
  created_at: string;
}

export interface Merchant {
  id: number;
  name: string;
  category: string;
  category_label: string;
  code: string;
  status: 'pending' | 'active' | 'suspended' | 'rejected';
  status_label: string;
  status_reason: string | null;
  fee_bp: number;
  wallet: { number: string; balance_minor: number; status: string } | null;
  owner: { id: number; name: string; phone: string; kyc_level: number };
  created_at: string;
}

export interface LedgerRequest {
  id: number;
  type: 'agent_float' | 'adjustment' | 'reversal';
  type_label: string;
  status: 'pending' | 'approved' | 'rejected' | 'failed';
  status_label: string;
  payload: Record<string, string>;
  amount_minor: number;
  reason: string;
  requested_by: { id: number; name: string };
  reviewed_by: { id: number; name: string } | null;
  review_note: string | null;
  entry: string | null;
  created_at: string;
  reviewed_at: string | null;
}

export interface AuditLog {
  id: number;
  action: string;
  actor: { id: number; name: string } | null;
  subject_type: string | null;
  subject_id: number | null;
  properties: Record<string, unknown> | null;
  ip_address: string | null;
  created_at: string;
}

export interface CardRow {
  id: number;
  brand: string;
  last4: string;
  masked: string;
  expiry: string;
  status: 'active' | 'frozen' | 'closed';
  status_label: string;
  daily_limit_minor: number;
  transactions: { id: number; amount_minor: number; merchant_name: string; status: string; status_label: string; decline_reason: string | null; created_at: string }[];
}
