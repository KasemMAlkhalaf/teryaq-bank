CREATE FUNCTION public.audit_logs_append_only() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    RAISE EXCEPTION 'audit_logs is append-only (% refused)', TG_OP;
END;
$$;

CREATE FUNCTION public.journal_entry_balanced() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE
    line_count integer;
    unbalanced integer;
BEGIN
    SELECT count(*) INTO line_count FROM journal_lines WHERE entry_id = NEW.entry_id;
    IF line_count < 2 THEN
        RAISE EXCEPTION 'journal entry % has % line(s); at least 2 are required', NEW.entry_id, line_count;
    END IF;
    SELECT count(*) INTO unbalanced FROM (
        SELECT currency
        FROM journal_lines WHERE entry_id = NEW.entry_id
        GROUP BY currency
        HAVING sum(CASE WHEN direction = 'debit' THEN amount_minor ELSE -amount_minor END) <> 0
    ) t;
    IF unbalanced > 0 THEN
        RAISE EXCEPTION 'journal entry % does not balance', NEW.entry_id;
    END IF;
    RETURN NULL;
END;
$$;

CREATE FUNCTION public.ledger_append_only() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    RAISE EXCEPTION '% is append-only (% refused)', TG_TABLE_NAME, TG_OP;
END;
$$;

CREATE TABLE public.aml_alerts (
    id bigint NOT NULL,
    user_id bigint NOT NULL,
    entry_id bigint,
    rule character varying(30) NOT NULL,
    severity character varying(10) NOT NULL,
    details jsonb NOT NULL,
    status character varying(10) DEFAULT 'open'::character varying NOT NULL,
    reviewed_by bigint,
    reviewed_at timestamp(0) without time zone,
    review_note character varying(500),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT aml_severity_check CHECK (((severity)::text = ANY ((ARRAY['low'::character varying, 'medium'::character varying, 'high'::character varying])::text[]))),
    CONSTRAINT aml_status_check CHECK (((status)::text = ANY ((ARRAY['open'::character varying, 'cleared'::character varying, 'escalated'::character varying])::text[])))
);

CREATE SEQUENCE public.aml_alerts_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.aml_alerts_id_seq OWNED BY public.aml_alerts.id;

CREATE TABLE public.audit_logs (
    id bigint NOT NULL,
    actor_id bigint,
    action character varying(80) NOT NULL,
    subject_type character varying(60),
    subject_id bigint,
    properties jsonb,
    ip_address character varying(45),
    user_agent character varying(255),
    created_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

CREATE SEQUENCE public.audit_logs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.audit_logs_id_seq OWNED BY public.audit_logs.id;

CREATE TABLE public.bill_payments (
    id bigint NOT NULL,
    reference character varying(30) NOT NULL,
    user_id bigint NOT NULL,
    wallet_id bigint NOT NULL,
    biller character varying(40) NOT NULL,
    account character varying(40) NOT NULL,
    customer_name character varying(120),
    amount_minor bigint NOT NULL,
    fee_minor bigint DEFAULT '0'::bigint NOT NULL,
    status character varying(12) NOT NULL,
    biller_reference character varying(80),
    failure_reason character varying(255),
    idempotency_key character varying(100) NOT NULL,
    entry_id bigint NOT NULL,
    refund_entry_id bigint,
    completed_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT bill_payments_amount_check CHECK (((amount_minor > 0) AND (fee_minor >= 0))),
    CONSTRAINT bill_payments_status_check CHECK (((status)::text = ANY ((ARRAY['processing'::character varying, 'paid'::character varying, 'refunded'::character varying])::text[])))
);

CREATE SEQUENCE public.bill_payments_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.bill_payments_id_seq OWNED BY public.bill_payments.id;

CREATE TABLE public.card_transactions (
    id bigint NOT NULL,
    card_id bigint NOT NULL,
    authorization_id character varying(80) NOT NULL,
    amount_minor bigint NOT NULL,
    merchant_name character varying(120) NOT NULL,
    merchant_category character varying(10),
    status character varying(10) NOT NULL,
    decline_code character varying(40),
    entry_id bigint,
    reversal_entry_id bigint,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT card_tx_amount_check CHECK ((amount_minor > 0)),
    CONSTRAINT card_tx_approved_check CHECK ((((status)::text = 'declined'::text) = (entry_id IS NULL))),
    CONSTRAINT card_tx_status_check CHECK (((status)::text = ANY ((ARRAY['approved'::character varying, 'declined'::character varying, 'reversed'::character varying])::text[])))
);

CREATE SEQUENCE public.card_transactions_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.card_transactions_id_seq OWNED BY public.card_transactions.id;

CREATE TABLE public.cards (
    id bigint NOT NULL,
    user_id bigint NOT NULL,
    wallet_id bigint NOT NULL,
    issuer_token character varying(80) NOT NULL,
    brand character varying(20) NOT NULL,
    last4 character(4) NOT NULL,
    exp_month smallint NOT NULL,
    exp_year smallint NOT NULL,
    holder_name character varying(60) NOT NULL,
    status character varying(10) DEFAULT 'active'::character varying NOT NULL,
    daily_limit_minor bigint NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT cards_last4_check CHECK ((last4 ~ '^[0-9]{4}$'::text)),
    CONSTRAINT cards_limit_check CHECK ((daily_limit_minor > 0)),
    CONSTRAINT cards_status_check CHECK (((status)::text = ANY ((ARRAY['active'::character varying, 'frozen'::character varying, 'closed'::character varying])::text[])))
);

CREATE SEQUENCE public.cards_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.cards_id_seq OWNED BY public.cards.id;

CREATE TABLE public.cash_out_requests (
    id bigint NOT NULL,
    user_id bigint NOT NULL,
    wallet_id bigint NOT NULL,
    amount_minor bigint NOT NULL,
    fee_minor bigint NOT NULL,
    code text NOT NULL,
    attempts smallint DEFAULT '0'::smallint NOT NULL,
    status character varying(12) DEFAULT 'pending'::character varying NOT NULL,
    idempotency_key character varying(100) NOT NULL,
    hold_entry_id bigint NOT NULL,
    settle_entry_id bigint,
    agent_account_id bigint,
    expires_at timestamp(0) without time zone NOT NULL,
    closed_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT cash_out_amount_check CHECK (((amount_minor > 0) AND (fee_minor >= 0))),
    CONSTRAINT cash_out_status_check CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'completed'::character varying, 'cancelled'::character varying, 'expired'::character varying])::text[])))
);

CREATE SEQUENCE public.cash_out_requests_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.cash_out_requests_id_seq OWNED BY public.cash_out_requests.id;

CREATE TABLE public.journal_entries (
    id bigint NOT NULL,
    reference character varying(30) NOT NULL,
    type character varying(30) NOT NULL,
    description character varying(255) NOT NULL,
    idempotency_key character varying(100),
    request_hash character(64),
    reverses_entry_id bigint,
    created_by bigint,
    metadata jsonb,
    posted_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT journal_entries_type_check CHECK (((type)::text = ANY ((ARRAY['deposit'::character varying, 'withdrawal'::character varying, 'transfer'::character varying, 'payment'::character varying, 'refund'::character varying, 'fee'::character varying, 'adjustment'::character varying, 'reversal'::character varying])::text[])))
);

CREATE SEQUENCE public.journal_entries_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.journal_entries_id_seq OWNED BY public.journal_entries.id;

CREATE TABLE public.journal_lines (
    id bigint NOT NULL,
    entry_id bigint NOT NULL,
    account_id bigint NOT NULL,
    currency character(3) NOT NULL,
    direction character varying(6) NOT NULL,
    amount_minor bigint NOT NULL,
    balance_after_minor bigint NOT NULL,
    created_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT journal_lines_amount_check CHECK ((amount_minor > 0)),
    CONSTRAINT journal_lines_direction_check CHECK (((direction)::text = ANY ((ARRAY['debit'::character varying, 'credit'::character varying])::text[])))
);

CREATE SEQUENCE public.journal_lines_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.journal_lines_id_seq OWNED BY public.journal_lines.id;

CREATE TABLE public.kyc_documents (
    id bigint NOT NULL,
    submission_id bigint NOT NULL,
    kind character varying(10) NOT NULL,
    path character varying(255) NOT NULL,
    mime character varying(50) NOT NULL,
    size integer NOT NULL,
    sha256 character(64) NOT NULL,
    created_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT kyc_documents_kind_check CHECK (((kind)::text = ANY ((ARRAY['front'::character varying, 'back'::character varying, 'selfie'::character varying])::text[])))
);

CREATE SEQUENCE public.kyc_documents_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.kyc_documents_id_seq OWNED BY public.kyc_documents.id;

CREATE TABLE public.kyc_submissions (
    id bigint NOT NULL,
    user_id bigint NOT NULL,
    level smallint DEFAULT '2'::smallint NOT NULL,
    status character varying(10) DEFAULT 'pending'::character varying NOT NULL,
    id_type character varying(20) NOT NULL,
    id_number text NOT NULL,
    id_number_hash character(64) NOT NULL,
    full_name character varying(150) NOT NULL,
    birth_date date NOT NULL,
    reviewed_by bigint,
    reviewed_at timestamp(0) without time zone,
    rejection_reason character varying(255),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT kyc_id_type_check CHECK (((id_type)::text = ANY ((ARRAY['national_id'::character varying, 'passport'::character varying])::text[]))),
    CONSTRAINT kyc_status_check CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'approved'::character varying, 'rejected'::character varying])::text[])))
);

CREATE SEQUENCE public.kyc_submissions_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.kyc_submissions_id_seq OWNED BY public.kyc_submissions.id;

CREATE TABLE public.ledger_accounts (
    id bigint NOT NULL,
    number character varying(20) NOT NULL,
    type character varying(20) NOT NULL,
    name_ar character varying(150),
    owner_user_id bigint,
    currency character(3) NOT NULL,
    normal_side character varying(6) NOT NULL,
    status character varying(10) DEFAULT 'active'::character varying NOT NULL,
    allow_negative boolean DEFAULT false NOT NULL,
    balance_minor bigint DEFAULT '0'::bigint NOT NULL,
    frozen_at timestamp(0) without time zone,
    frozen_reason character varying(255),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT ledger_accounts_balance_check CHECK ((allow_negative OR (balance_minor >= 0))),
    CONSTRAINT ledger_accounts_currency_check CHECK ((currency ~ '^[A-Z]{3}$'::text)),
    CONSTRAINT ledger_accounts_owner_check CHECK ((((type)::text = 'system'::text) = (owner_user_id IS NULL))),
    CONSTRAINT ledger_accounts_side_check CHECK (((normal_side)::text = ANY ((ARRAY['debit'::character varying, 'credit'::character varying])::text[]))),
    CONSTRAINT ledger_accounts_status_check CHECK (((status)::text = ANY ((ARRAY['active'::character varying, 'frozen'::character varying, 'closed'::character varying])::text[]))),
    CONSTRAINT ledger_accounts_type_check CHECK (((type)::text = ANY ((ARRAY['customer_wallet'::character varying, 'merchant_wallet'::character varying, 'agent_wallet'::character varying, 'system'::character varying])::text[])))
);

CREATE SEQUENCE public.ledger_accounts_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.ledger_accounts_id_seq OWNED BY public.ledger_accounts.id;

CREATE TABLE public.ledger_requests (
    id bigint NOT NULL,
    type character varying(20) NOT NULL,
    status character varying(10) DEFAULT 'pending'::character varying NOT NULL,
    payload jsonb NOT NULL,
    amount_minor bigint NOT NULL,
    reason character varying(500) NOT NULL,
    requested_by bigint NOT NULL,
    reviewed_by bigint,
    reviewed_at timestamp(0) without time zone,
    review_note character varying(500),
    entry_id bigint,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT ledger_requests_four_eyes CHECK (((reviewed_by IS NULL) OR (reviewed_by <> requested_by))),
    CONSTRAINT ledger_requests_status_check CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'approved'::character varying, 'rejected'::character varying, 'failed'::character varying])::text[]))),
    CONSTRAINT ledger_requests_type_check CHECK (((type)::text = ANY ((ARRAY['adjustment'::character varying, 'reversal'::character varying, 'agent_float'::character varying])::text[])))
);

CREATE SEQUENCE public.ledger_requests_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.ledger_requests_id_seq OWNED BY public.ledger_requests.id;

CREATE TABLE public.login_challenges (
    id uuid NOT NULL,
    user_id bigint NOT NULL,
    device character varying(100),
    ip_address character varying(45),
    expires_at timestamp(0) without time zone NOT NULL,
    completed_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);

CREATE TABLE public.merchant_api_keys (
    id bigint NOT NULL,
    merchant_id bigint NOT NULL,
    name character varying(60) NOT NULL,
    key_id character varying(32) NOT NULL,
    secret_hash character(64) NOT NULL,
    webhook_url character varying(255),
    webhook_secret text NOT NULL,
    last_used_at timestamp(0) without time zone,
    revoked_at timestamp(0) without time zone,
    created_by bigint NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);

CREATE SEQUENCE public.merchant_api_keys_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.merchant_api_keys_id_seq OWNED BY public.merchant_api_keys.id;

CREATE TABLE public.merchants (
    id bigint NOT NULL,
    owner_user_id bigint NOT NULL,
    name character varying(120) NOT NULL,
    category character varying(40) NOT NULL,
    code character varying(12) NOT NULL,
    status character varying(10) DEFAULT 'pending'::character varying NOT NULL,
    fee_bp smallint NOT NULL,
    wallet_id bigint,
    reviewed_by bigint,
    reviewed_at timestamp(0) without time zone,
    status_reason character varying(255),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT merchants_fee_check CHECK ((fee_bp <= 1000)),
    CONSTRAINT merchants_status_check CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'active'::character varying, 'suspended'::character varying, 'rejected'::character varying])::text[])))
);

CREATE SEQUENCE public.merchants_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.merchants_id_seq OWNED BY public.merchants.id;

CREATE TABLE public.payment_intents (
    id character varying(32) NOT NULL,
    merchant_id bigint NOT NULL,
    api_key_id bigint,
    source character varying(12) NOT NULL,
    amount_minor bigint NOT NULL,
    currency character(3) NOT NULL,
    status character varying(20) DEFAULT 'requires_payment'::character varying NOT NULL,
    merchant_reference character varying(100),
    description character varying(140),
    idempotency_key character varying(100),
    payer_user_id bigint,
    entry_id bigint,
    fee_minor bigint DEFAULT '0'::bigint NOT NULL,
    refunded_minor bigint DEFAULT '0'::bigint NOT NULL,
    metadata jsonb,
    expires_at timestamp(0) without time zone NOT NULL,
    paid_at timestamp(0) without time zone,
    closed_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    mandate_id character varying(32),
    CONSTRAINT payment_intents_amount_check CHECK (((amount_minor > 0) AND (fee_minor >= 0) AND (fee_minor <= amount_minor))),
    CONSTRAINT payment_intents_mandate_check CHECK ((((source)::text = 'mandate'::text) = (mandate_id IS NOT NULL))),
    CONSTRAINT payment_intents_paid_check CHECK ((((status)::text = 'succeeded'::text) = (entry_id IS NOT NULL))),
    CONSTRAINT payment_intents_refund_check CHECK (((refunded_minor >= 0) AND (refunded_minor <= amount_minor))),
    CONSTRAINT payment_intents_source_check CHECK (((source)::text = ANY ((ARRAY['api'::character varying, 'qr_static'::character varying, 'mandate'::character varying, 'app'::character varying])::text[]))),
    CONSTRAINT payment_intents_status_check CHECK (((status)::text = ANY ((ARRAY['requires_payment'::character varying, 'succeeded'::character varying, 'cancelled'::character varying, 'expired'::character varying])::text[])))
);

CREATE TABLE public.payment_mandates (
    id character varying(32) NOT NULL,
    merchant_id bigint NOT NULL,
    api_key_id bigint,
    payer_user_id bigint,
    status character varying(10) DEFAULT 'pending'::character varying NOT NULL,
    max_amount_minor bigint NOT NULL,
    currency character(3) NOT NULL,
    interval_days smallint NOT NULL,
    merchant_reference character varying(100),
    description character varying(140) NOT NULL,
    idempotency_key character varying(80) NOT NULL,
    ended_by character varying(10),
    expires_at timestamp(0) without time zone NOT NULL,
    approved_at timestamp(0) without time zone,
    last_charged_at timestamp(0) without time zone,
    ended_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT payment_mandates_active_check CHECK ((((status)::text <> 'active'::text) OR ((payer_user_id IS NOT NULL) AND (approved_at IS NOT NULL)))),
    CONSTRAINT payment_mandates_limits_check CHECK (((max_amount_minor > 0) AND ((interval_days >= 1) AND (interval_days <= 366)))),
    CONSTRAINT payment_mandates_status_check CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'active'::character varying, 'revoked'::character varying, 'expired'::character varying])::text[])))
);

CREATE TABLE public.payment_refunds (
    id character varying(32) NOT NULL,
    intent_id character varying(32) NOT NULL,
    amount_minor bigint NOT NULL,
    fee_returned_minor bigint NOT NULL,
    reason character varying(255) NOT NULL,
    idempotency_key character varying(100) NOT NULL,
    entry_id bigint NOT NULL,
    created_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT payment_refunds_amount_check CHECK (((amount_minor > 0) AND (fee_returned_minor >= 0)))
);

CREATE TABLE public.permission_role (
    role_id bigint NOT NULL,
    permission_id bigint NOT NULL
);

CREATE TABLE public.permissions (
    id bigint NOT NULL,
    name character varying(100) NOT NULL,
    label_ar character varying(150) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);

CREATE SEQUENCE public.permissions_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.permissions_id_seq OWNED BY public.permissions.id;

CREATE TABLE public.personal_access_tokens (
    id bigint NOT NULL,
    tokenable_type character varying(255) NOT NULL,
    tokenable_id bigint NOT NULL,
    name text NOT NULL,
    token character varying(64) NOT NULL,
    abilities text,
    last_used_at timestamp(0) without time zone,
    expires_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);

CREATE SEQUENCE public.personal_access_tokens_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.personal_access_tokens_id_seq OWNED BY public.personal_access_tokens.id;

CREATE TABLE public.role_user (
    role_id bigint NOT NULL,
    user_id bigint NOT NULL,
    created_at timestamp(0) without time zone
);

CREATE TABLE public.roles (
    id bigint NOT NULL,
    name character varying(50) NOT NULL,
    label_ar character varying(100) NOT NULL,
    label_en character varying(100) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);

CREATE SEQUENCE public.roles_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.roles_id_seq OWNED BY public.roles.id;

CREATE TABLE public.users (
    id bigint NOT NULL,
    name character varying(100) NOT NULL,
    phone character varying(20) NOT NULL,
    phone_verified_at timestamp(0) without time zone,
    email character varying(255),
    email_verified_at timestamp(0) without time zone,
    password character varying(255) NOT NULL,
    locale character varying(5) DEFAULT 'ar'::character varying NOT NULL,
    status character varying(20) DEFAULT 'active'::character varying NOT NULL,
    suspended_at timestamp(0) without time zone,
    suspension_reason character varying(255),
    last_login_at timestamp(0) without time zone,
    kyc_level smallint DEFAULT '0'::smallint NOT NULL,
    pin_hash character varying(255),
    pin_set_at timestamp(0) without time zone,
    pin_failed_attempts smallint DEFAULT '0'::smallint NOT NULL,
    pin_locked_until timestamp(0) without time zone,
    security_hold_until timestamp(0) without time zone,
    remember_token character varying(100),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT users_kyc_level_check CHECK (((kyc_level >= 0) AND (kyc_level <= 3))),
    CONSTRAINT users_locale_check CHECK (((locale)::text = ANY ((ARRAY['ar'::character varying, 'en'::character varying])::text[]))),
    CONSTRAINT users_status_check CHECK (((status)::text = ANY ((ARRAY['active'::character varying, 'suspended'::character varying])::text[])))
);

CREATE SEQUENCE public.users_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.users_id_seq OWNED BY public.users.id;

CREATE TABLE public.verification_codes (
    id bigint NOT NULL,
    phone character varying(20) NOT NULL,
    purpose character varying(30) NOT NULL,
    code_hash character varying(64) NOT NULL,
    attempts smallint DEFAULT '0'::smallint NOT NULL,
    expires_at timestamp(0) without time zone NOT NULL,
    consumed_at timestamp(0) without time zone,
    ip_address character varying(45),
    created_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT verification_codes_purpose_check CHECK (((purpose)::text = ANY ((ARRAY['login'::character varying, 'password_reset'::character varying, 'pin_reset'::character varying])::text[])))
);

CREATE SEQUENCE public.verification_codes_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.verification_codes_id_seq OWNED BY public.verification_codes.id;

CREATE SEQUENCE public.wallet_number_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

CREATE TABLE public.webhook_deliveries (
    id bigint NOT NULL,
    merchant_id bigint NOT NULL,
    api_key_id bigint NOT NULL,
    event character varying(40) NOT NULL,
    payload jsonb NOT NULL,
    url character varying(255) NOT NULL,
    status character varying(10) DEFAULT 'pending'::character varying NOT NULL,
    attempts smallint DEFAULT '0'::smallint NOT NULL,
    next_attempt_at timestamp(0) without time zone,
    last_response_code smallint,
    last_error character varying(255),
    delivered_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT webhook_deliveries_status_check CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'delivered'::character varying, 'failed'::character varying])::text[])))
);

CREATE SEQUENCE public.webhook_deliveries_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.webhook_deliveries_id_seq OWNED BY public.webhook_deliveries.id;

ALTER TABLE ONLY public.aml_alerts ALTER COLUMN id SET DEFAULT nextval('public.aml_alerts_id_seq'::regclass);

ALTER TABLE ONLY public.audit_logs ALTER COLUMN id SET DEFAULT nextval('public.audit_logs_id_seq'::regclass);

ALTER TABLE ONLY public.bill_payments ALTER COLUMN id SET DEFAULT nextval('public.bill_payments_id_seq'::regclass);

ALTER TABLE ONLY public.card_transactions ALTER COLUMN id SET DEFAULT nextval('public.card_transactions_id_seq'::regclass);

ALTER TABLE ONLY public.cards ALTER COLUMN id SET DEFAULT nextval('public.cards_id_seq'::regclass);

ALTER TABLE ONLY public.cash_out_requests ALTER COLUMN id SET DEFAULT nextval('public.cash_out_requests_id_seq'::regclass);

ALTER TABLE ONLY public.journal_entries ALTER COLUMN id SET DEFAULT nextval('public.journal_entries_id_seq'::regclass);

ALTER TABLE ONLY public.journal_lines ALTER COLUMN id SET DEFAULT nextval('public.journal_lines_id_seq'::regclass);

ALTER TABLE ONLY public.kyc_documents ALTER COLUMN id SET DEFAULT nextval('public.kyc_documents_id_seq'::regclass);

ALTER TABLE ONLY public.kyc_submissions ALTER COLUMN id SET DEFAULT nextval('public.kyc_submissions_id_seq'::regclass);

ALTER TABLE ONLY public.ledger_accounts ALTER COLUMN id SET DEFAULT nextval('public.ledger_accounts_id_seq'::regclass);

ALTER TABLE ONLY public.ledger_requests ALTER COLUMN id SET DEFAULT nextval('public.ledger_requests_id_seq'::regclass);

ALTER TABLE ONLY public.merchant_api_keys ALTER COLUMN id SET DEFAULT nextval('public.merchant_api_keys_id_seq'::regclass);

ALTER TABLE ONLY public.merchants ALTER COLUMN id SET DEFAULT nextval('public.merchants_id_seq'::regclass);

ALTER TABLE ONLY public.permissions ALTER COLUMN id SET DEFAULT nextval('public.permissions_id_seq'::regclass);

ALTER TABLE ONLY public.personal_access_tokens ALTER COLUMN id SET DEFAULT nextval('public.personal_access_tokens_id_seq'::regclass);

ALTER TABLE ONLY public.roles ALTER COLUMN id SET DEFAULT nextval('public.roles_id_seq'::regclass);

ALTER TABLE ONLY public.users ALTER COLUMN id SET DEFAULT nextval('public.users_id_seq'::regclass);

ALTER TABLE ONLY public.verification_codes ALTER COLUMN id SET DEFAULT nextval('public.verification_codes_id_seq'::regclass);

ALTER TABLE ONLY public.webhook_deliveries ALTER COLUMN id SET DEFAULT nextval('public.webhook_deliveries_id_seq'::regclass);

ALTER TABLE ONLY public.aml_alerts
    ADD CONSTRAINT aml_alerts_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.audit_logs
    ADD CONSTRAINT audit_logs_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.bill_payments
    ADD CONSTRAINT bill_payments_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.bill_payments
    ADD CONSTRAINT bill_payments_reference_unique UNIQUE (reference);

ALTER TABLE ONLY public.bill_payments
    ADD CONSTRAINT bill_payments_user_id_idempotency_key_unique UNIQUE (user_id, idempotency_key);

ALTER TABLE ONLY public.card_transactions
    ADD CONSTRAINT card_transactions_authorization_id_unique UNIQUE (authorization_id);

ALTER TABLE ONLY public.card_transactions
    ADD CONSTRAINT card_transactions_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.cards
    ADD CONSTRAINT cards_issuer_token_unique UNIQUE (issuer_token);

ALTER TABLE ONLY public.cards
    ADD CONSTRAINT cards_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.cash_out_requests
    ADD CONSTRAINT cash_out_requests_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.cash_out_requests
    ADD CONSTRAINT cash_out_requests_user_id_idempotency_key_unique UNIQUE (user_id, idempotency_key);

ALTER TABLE ONLY public.journal_entries
    ADD CONSTRAINT journal_entries_idempotency_key_unique UNIQUE (idempotency_key);

ALTER TABLE ONLY public.journal_entries
    ADD CONSTRAINT journal_entries_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.journal_entries
    ADD CONSTRAINT journal_entries_reference_unique UNIQUE (reference);

ALTER TABLE ONLY public.journal_entries
    ADD CONSTRAINT journal_entries_reverses_entry_id_unique UNIQUE (reverses_entry_id);

ALTER TABLE ONLY public.journal_lines
    ADD CONSTRAINT journal_lines_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.kyc_documents
    ADD CONSTRAINT kyc_documents_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.kyc_documents
    ADD CONSTRAINT kyc_documents_submission_id_kind_unique UNIQUE (submission_id, kind);

ALTER TABLE ONLY public.kyc_submissions
    ADD CONSTRAINT kyc_submissions_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.ledger_accounts
    ADD CONSTRAINT ledger_accounts_id_currency_unique UNIQUE (id, currency);

ALTER TABLE ONLY public.ledger_accounts
    ADD CONSTRAINT ledger_accounts_number_unique UNIQUE (number);

ALTER TABLE ONLY public.ledger_accounts
    ADD CONSTRAINT ledger_accounts_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.ledger_requests
    ADD CONSTRAINT ledger_requests_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.login_challenges
    ADD CONSTRAINT login_challenges_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.merchant_api_keys
    ADD CONSTRAINT merchant_api_keys_key_id_unique UNIQUE (key_id);

ALTER TABLE ONLY public.merchant_api_keys
    ADD CONSTRAINT merchant_api_keys_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.merchants
    ADD CONSTRAINT merchants_code_unique UNIQUE (code);

ALTER TABLE ONLY public.merchants
    ADD CONSTRAINT merchants_owner_user_id_unique UNIQUE (owner_user_id);

ALTER TABLE ONLY public.merchants
    ADD CONSTRAINT merchants_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.merchants
    ADD CONSTRAINT merchants_wallet_id_unique UNIQUE (wallet_id);

ALTER TABLE ONLY public.payment_intents
    ADD CONSTRAINT payment_intents_merchant_id_idempotency_key_unique UNIQUE (merchant_id, idempotency_key);

ALTER TABLE ONLY public.payment_intents
    ADD CONSTRAINT payment_intents_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.payment_mandates
    ADD CONSTRAINT payment_mandates_merchant_id_idempotency_key_unique UNIQUE (merchant_id, idempotency_key);

ALTER TABLE ONLY public.payment_mandates
    ADD CONSTRAINT payment_mandates_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.payment_refunds
    ADD CONSTRAINT payment_refunds_intent_id_idempotency_key_unique UNIQUE (intent_id, idempotency_key);

ALTER TABLE ONLY public.payment_refunds
    ADD CONSTRAINT payment_refunds_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.permission_role
    ADD CONSTRAINT permission_role_pkey PRIMARY KEY (role_id, permission_id);

ALTER TABLE ONLY public.permissions
    ADD CONSTRAINT permissions_name_unique UNIQUE (name);

ALTER TABLE ONLY public.permissions
    ADD CONSTRAINT permissions_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.personal_access_tokens
    ADD CONSTRAINT personal_access_tokens_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.personal_access_tokens
    ADD CONSTRAINT personal_access_tokens_token_unique UNIQUE (token);

ALTER TABLE ONLY public.role_user
    ADD CONSTRAINT role_user_pkey PRIMARY KEY (role_id, user_id);

ALTER TABLE ONLY public.roles
    ADD CONSTRAINT roles_name_unique UNIQUE (name);

ALTER TABLE ONLY public.roles
    ADD CONSTRAINT roles_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_email_unique UNIQUE (email);

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_phone_unique UNIQUE (phone);

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.verification_codes
    ADD CONSTRAINT verification_codes_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.webhook_deliveries
    ADD CONSTRAINT webhook_deliveries_pkey PRIMARY KEY (id);

CREATE INDEX aml_alerts_status_created_at_index ON public.aml_alerts USING btree (status, created_at);

CREATE INDEX aml_alerts_user_id_rule_created_at_index ON public.aml_alerts USING btree (user_id, rule, created_at);

CREATE INDEX audit_logs_action_index ON public.audit_logs USING btree (action);

CREATE INDEX audit_logs_actor_id_created_at_index ON public.audit_logs USING btree (actor_id, created_at);

CREATE INDEX audit_logs_created_at_index ON public.audit_logs USING btree (created_at);

CREATE INDEX audit_logs_subject_type_subject_id_index ON public.audit_logs USING btree (subject_type, subject_id);

CREATE INDEX bill_payments_status_created_at_index ON public.bill_payments USING btree (status, created_at);

CREATE INDEX card_transactions_card_id_created_at_index ON public.card_transactions USING btree (card_id, created_at);

CREATE INDEX cards_user_id_status_index ON public.cards USING btree (user_id, status);

CREATE INDEX cash_out_requests_status_expires_at_index ON public.cash_out_requests USING btree (status, expires_at);

CREATE INDEX journal_entries_posted_at_index ON public.journal_entries USING btree (posted_at);

CREATE INDEX journal_entries_type_posted_at_index ON public.journal_entries USING btree (type, posted_at);

CREATE INDEX journal_lines_account_id_id_index ON public.journal_lines USING btree (account_id, id);

CREATE INDEX journal_lines_entry_id_index ON public.journal_lines USING btree (entry_id);

CREATE UNIQUE INDEX kyc_one_identity ON public.kyc_submissions USING btree (id_number_hash) WHERE ((status)::text = 'approved'::text);

CREATE UNIQUE INDEX kyc_one_pending ON public.kyc_submissions USING btree (user_id) WHERE ((status)::text = 'pending'::text);

CREATE INDEX kyc_submissions_status_created_at_index ON public.kyc_submissions USING btree (status, created_at);

CREATE UNIQUE INDEX ledger_accounts_one_wallet ON public.ledger_accounts USING btree (owner_user_id, type, currency) WHERE ((type)::text = ANY ((ARRAY['customer_wallet'::character varying, 'merchant_wallet'::character varying, 'agent_wallet'::character varying])::text[]));

CREATE INDEX ledger_accounts_type_status_index ON public.ledger_accounts USING btree (type, status);

CREATE INDEX ledger_requests_status_created_at_index ON public.ledger_requests USING btree (status, created_at);

CREATE INDEX login_challenges_user_id_created_at_index ON public.login_challenges USING btree (user_id, created_at);

CREATE INDEX payment_intents_mandate_id_index ON public.payment_intents USING btree (mandate_id);

CREATE INDEX payment_intents_merchant_id_created_at_index ON public.payment_intents USING btree (merchant_id, created_at);

CREATE INDEX payment_intents_merchant_id_merchant_reference_index ON public.payment_intents USING btree (merchant_id, merchant_reference);

CREATE INDEX payment_intents_status_expires_at_index ON public.payment_intents USING btree (status, expires_at);

CREATE INDEX payment_mandates_payer_user_id_status_index ON public.payment_mandates USING btree (payer_user_id, status);

CREATE INDEX personal_access_tokens_expires_at_index ON public.personal_access_tokens USING btree (expires_at);

CREATE INDEX personal_access_tokens_tokenable_type_tokenable_id_index ON public.personal_access_tokens USING btree (tokenable_type, tokenable_id);

CREATE INDEX role_user_user_id_index ON public.role_user USING btree (user_id);

CREATE INDEX users_status_index ON public.users USING btree (status);

CREATE INDEX verification_codes_phone_purpose_created_at_index ON public.verification_codes USING btree (phone, purpose, created_at);

CREATE INDEX webhook_deliveries_status_next_attempt_at_index ON public.webhook_deliveries USING btree (status, next_attempt_at);

CREATE TRIGGER audit_logs_append_only BEFORE DELETE OR UPDATE ON public.audit_logs FOR EACH ROW EXECUTE FUNCTION public.audit_logs_append_only();

CREATE TRIGGER journal_entries_append_only BEFORE DELETE OR UPDATE ON public.journal_entries FOR EACH ROW EXECUTE FUNCTION public.ledger_append_only();

CREATE TRIGGER journal_lines_append_only BEFORE DELETE OR UPDATE ON public.journal_lines FOR EACH ROW EXECUTE FUNCTION public.ledger_append_only();

CREATE CONSTRAINT TRIGGER journal_lines_balanced AFTER INSERT ON public.journal_lines DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.journal_entry_balanced();

ALTER TABLE ONLY public.aml_alerts
    ADD CONSTRAINT aml_alerts_entry_id_foreign FOREIGN KEY (entry_id) REFERENCES public.journal_entries(id);

ALTER TABLE ONLY public.aml_alerts
    ADD CONSTRAINT aml_alerts_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES public.users(id);

ALTER TABLE ONLY public.aml_alerts
    ADD CONSTRAINT aml_alerts_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id);

ALTER TABLE ONLY public.audit_logs
    ADD CONSTRAINT audit_logs_actor_id_foreign FOREIGN KEY (actor_id) REFERENCES public.users(id);

ALTER TABLE ONLY public.bill_payments
    ADD CONSTRAINT bill_payments_entry_id_foreign FOREIGN KEY (entry_id) REFERENCES public.journal_entries(id);

ALTER TABLE ONLY public.bill_payments
    ADD CONSTRAINT bill_payments_refund_entry_id_foreign FOREIGN KEY (refund_entry_id) REFERENCES public.journal_entries(id);

ALTER TABLE ONLY public.bill_payments
    ADD CONSTRAINT bill_payments_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id);

ALTER TABLE ONLY public.bill_payments
    ADD CONSTRAINT bill_payments_wallet_id_foreign FOREIGN KEY (wallet_id) REFERENCES public.ledger_accounts(id);

ALTER TABLE ONLY public.card_transactions
    ADD CONSTRAINT card_transactions_card_id_foreign FOREIGN KEY (card_id) REFERENCES public.cards(id);

ALTER TABLE ONLY public.card_transactions
    ADD CONSTRAINT card_transactions_entry_id_foreign FOREIGN KEY (entry_id) REFERENCES public.journal_entries(id);

ALTER TABLE ONLY public.card_transactions
    ADD CONSTRAINT card_transactions_reversal_entry_id_foreign FOREIGN KEY (reversal_entry_id) REFERENCES public.journal_entries(id);

ALTER TABLE ONLY public.cards
    ADD CONSTRAINT cards_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id);

ALTER TABLE ONLY public.cards
    ADD CONSTRAINT cards_wallet_id_foreign FOREIGN KEY (wallet_id) REFERENCES public.ledger_accounts(id);

ALTER TABLE ONLY public.cash_out_requests
    ADD CONSTRAINT cash_out_requests_agent_account_id_foreign FOREIGN KEY (agent_account_id) REFERENCES public.ledger_accounts(id);

ALTER TABLE ONLY public.cash_out_requests
    ADD CONSTRAINT cash_out_requests_hold_entry_id_foreign FOREIGN KEY (hold_entry_id) REFERENCES public.journal_entries(id);

ALTER TABLE ONLY public.cash_out_requests
    ADD CONSTRAINT cash_out_requests_settle_entry_id_foreign FOREIGN KEY (settle_entry_id) REFERENCES public.journal_entries(id);

ALTER TABLE ONLY public.cash_out_requests
    ADD CONSTRAINT cash_out_requests_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id);

ALTER TABLE ONLY public.cash_out_requests
    ADD CONSTRAINT cash_out_requests_wallet_id_foreign FOREIGN KEY (wallet_id) REFERENCES public.ledger_accounts(id);

ALTER TABLE ONLY public.journal_entries
    ADD CONSTRAINT journal_entries_created_by_foreign FOREIGN KEY (created_by) REFERENCES public.users(id);

ALTER TABLE ONLY public.journal_entries
    ADD CONSTRAINT journal_entries_reverses_entry_id_foreign FOREIGN KEY (reverses_entry_id) REFERENCES public.journal_entries(id);

ALTER TABLE ONLY public.journal_lines
    ADD CONSTRAINT journal_lines_account_id_currency_foreign FOREIGN KEY (account_id, currency) REFERENCES public.ledger_accounts(id, currency);

ALTER TABLE ONLY public.journal_lines
    ADD CONSTRAINT journal_lines_entry_id_foreign FOREIGN KEY (entry_id) REFERENCES public.journal_entries(id);

ALTER TABLE ONLY public.kyc_documents
    ADD CONSTRAINT kyc_documents_submission_id_foreign FOREIGN KEY (submission_id) REFERENCES public.kyc_submissions(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.kyc_submissions
    ADD CONSTRAINT kyc_submissions_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES public.users(id);

ALTER TABLE ONLY public.kyc_submissions
    ADD CONSTRAINT kyc_submissions_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id);

ALTER TABLE ONLY public.ledger_accounts
    ADD CONSTRAINT ledger_accounts_owner_user_id_foreign FOREIGN KEY (owner_user_id) REFERENCES public.users(id);

ALTER TABLE ONLY public.ledger_requests
    ADD CONSTRAINT ledger_requests_entry_id_foreign FOREIGN KEY (entry_id) REFERENCES public.journal_entries(id);

ALTER TABLE ONLY public.ledger_requests
    ADD CONSTRAINT ledger_requests_requested_by_foreign FOREIGN KEY (requested_by) REFERENCES public.users(id);

ALTER TABLE ONLY public.ledger_requests
    ADD CONSTRAINT ledger_requests_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES public.users(id);

ALTER TABLE ONLY public.login_challenges
    ADD CONSTRAINT login_challenges_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.merchant_api_keys
    ADD CONSTRAINT merchant_api_keys_created_by_foreign FOREIGN KEY (created_by) REFERENCES public.users(id);

ALTER TABLE ONLY public.merchant_api_keys
    ADD CONSTRAINT merchant_api_keys_merchant_id_foreign FOREIGN KEY (merchant_id) REFERENCES public.merchants(id);

ALTER TABLE ONLY public.merchants
    ADD CONSTRAINT merchants_owner_user_id_foreign FOREIGN KEY (owner_user_id) REFERENCES public.users(id);

ALTER TABLE ONLY public.merchants
    ADD CONSTRAINT merchants_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES public.users(id);

ALTER TABLE ONLY public.merchants
    ADD CONSTRAINT merchants_wallet_id_foreign FOREIGN KEY (wallet_id) REFERENCES public.ledger_accounts(id);

ALTER TABLE ONLY public.payment_intents
    ADD CONSTRAINT payment_intents_api_key_id_foreign FOREIGN KEY (api_key_id) REFERENCES public.merchant_api_keys(id);

ALTER TABLE ONLY public.payment_intents
    ADD CONSTRAINT payment_intents_entry_id_foreign FOREIGN KEY (entry_id) REFERENCES public.journal_entries(id);

ALTER TABLE ONLY public.payment_intents
    ADD CONSTRAINT payment_intents_mandate_id_foreign FOREIGN KEY (mandate_id) REFERENCES public.payment_mandates(id);

ALTER TABLE ONLY public.payment_intents
    ADD CONSTRAINT payment_intents_merchant_id_foreign FOREIGN KEY (merchant_id) REFERENCES public.merchants(id);

ALTER TABLE ONLY public.payment_intents
    ADD CONSTRAINT payment_intents_payer_user_id_foreign FOREIGN KEY (payer_user_id) REFERENCES public.users(id);

ALTER TABLE ONLY public.payment_mandates
    ADD CONSTRAINT payment_mandates_api_key_id_foreign FOREIGN KEY (api_key_id) REFERENCES public.merchant_api_keys(id);

ALTER TABLE ONLY public.payment_mandates
    ADD CONSTRAINT payment_mandates_merchant_id_foreign FOREIGN KEY (merchant_id) REFERENCES public.merchants(id);

ALTER TABLE ONLY public.payment_mandates
    ADD CONSTRAINT payment_mandates_payer_user_id_foreign FOREIGN KEY (payer_user_id) REFERENCES public.users(id);

ALTER TABLE ONLY public.payment_refunds
    ADD CONSTRAINT payment_refunds_entry_id_foreign FOREIGN KEY (entry_id) REFERENCES public.journal_entries(id);

ALTER TABLE ONLY public.payment_refunds
    ADD CONSTRAINT payment_refunds_intent_id_foreign FOREIGN KEY (intent_id) REFERENCES public.payment_intents(id);

ALTER TABLE ONLY public.permission_role
    ADD CONSTRAINT permission_role_permission_id_foreign FOREIGN KEY (permission_id) REFERENCES public.permissions(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.permission_role
    ADD CONSTRAINT permission_role_role_id_foreign FOREIGN KEY (role_id) REFERENCES public.roles(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.role_user
    ADD CONSTRAINT role_user_role_id_foreign FOREIGN KEY (role_id) REFERENCES public.roles(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.role_user
    ADD CONSTRAINT role_user_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.webhook_deliveries
    ADD CONSTRAINT webhook_deliveries_api_key_id_foreign FOREIGN KEY (api_key_id) REFERENCES public.merchant_api_keys(id);

ALTER TABLE ONLY public.webhook_deliveries
    ADD CONSTRAINT webhook_deliveries_merchant_id_foreign FOREIGN KEY (merchant_id) REFERENCES public.merchants(id);
