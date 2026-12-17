<?php

/*
 * Bank-wide settings that need a deploy to change. Amounts are integers in
 * minor units (SYP has 2: 500,000.00 SYP = 50000000).
 */
return [
    'currency' => env('BANK_CURRENCY', 'SYP'),
    'currency_minor_units' => 2,

    // One-time SMS codes: sign-in, phone verification, password and PIN recovery.
    'verification' => [
        'ttl_minutes' => 5,
        'max_attempts' => 5,
        'resend_seconds' => 60,
        'max_per_hour' => 5,
    ],

    // A sign-in is password + SMS code. The first step leaves a challenge
    // that the code must complete within this time.
    'login_challenge_minutes' => 5,

    // Transaction PIN (6 digits, approves money movements from Phase 2).
    'pin' => [
        'max_attempts' => 5,
        'lock_minutes' => 30,
    ],

    // After a password or PIN reset, money can't leave the account for this
    // long: someone who took over the phone number can't empty the wallet at once.
    'security_hold_hours' => 24,

    /*
     * Know-your-customer levels and what each allows. Enforced on money
     * movements from Phase 2; shown to the user from Phase 1.
     *   0: registered, number not confirmed — no wallet.
     *   1: number confirmed — a basic wallet.
     *   2: identity document reviewed (Phase 2).
     *   3: full review, e.g. address and source of funds (later).
     */
    'kyc' => [
        'levels' => [
            0 => ['label_ar' => 'غير موثّق', 'max_balance_minor' => 0, 'daily_out_minor' => 0, 'monthly_out_minor' => 0],
            1 => ['label_ar' => 'أساسي', 'max_balance_minor' => 200_000_000, 'daily_out_minor' => 50_000_000, 'monthly_out_minor' => 500_000_000],
            2 => ['label_ar' => 'موثّق بالهوية', 'max_balance_minor' => 2_000_000_000, 'daily_out_minor' => 500_000_000, 'monthly_out_minor' => 5_000_000_000],
            3 => ['label_ar' => 'موثّق بالكامل', 'max_balance_minor' => 20_000_000_000, 'daily_out_minor' => 5_000_000_000, 'monthly_out_minor' => 50_000_000_000],
        ],
    ],

    /*
     * The bank's own ledger accounts, created by the EssentialsSeeder in
     * every environment. normal = the side that increases the balance.
     */
    'system_accounts' => [
        // Money the bank holds at partner banks and agents: backs every wallet.
        'SYS-SETTLEMENT' => ['name_ar' => 'أموال التسوية لدى الشركاء', 'normal' => 'debit'],
        // Fees the bank has earned.
        'SYS-FEES' => ['name_ar' => 'إيرادات الرسوم', 'normal' => 'credit'],
        // Money in flight that can't be matched yet; must return to zero.
        'SYS-SUSPENSE' => ['name_ar' => 'حساب معلّق', 'normal' => 'credit', 'allow_negative' => true],
        // Cash-outs a customer has asked for but no agent has paid yet.
        'SYS-CASHOUT-HOLD' => ['name_ar' => 'سحوبات نقدية بانتظار الاستلام', 'normal' => 'credit'],
        // Bills customers paid that the bank still has to pass on to the billers.
        'SYS-BILLERS-PAYABLE' => ['name_ar' => 'مستحقات جهات الفواتير', 'normal' => 'credit'],
        // Card spending the bank owes the card network (settled by the issuer partner).
        'SYS-CARD-SETTLEMENT' => ['name_ar' => 'تسويات البطاقات', 'normal' => 'credit'],
    ],

    // Daily and monthly limits are counted in this timezone.
    'timezone' => 'Asia/Damascus',

    /*
     * Fees, charged to the customer in the same entry as the movement.
     * bp = basis points (100 = 1%); min/max in minor units. 0 bp = free.
     */
    'fees' => [
        'transfer' => ['bp' => 0, 'min_minor' => 0, 'max_minor' => 0],
        'cash_in' => ['bp' => 0, 'min_minor' => 0, 'max_minor' => 0],
        'cash_out' => ['bp' => 100, 'min_minor' => 50_000, 'max_minor' => 2_500_000], // 1%, 500 to 25,000 SYP
        'bill' => ['bp' => 0, 'min_minor' => 0, 'max_minor' => 0],
        'card' => ['bp' => 0, 'min_minor' => 0, 'max_minor' => 0],
    ],

    /*
     * Bill payments (Phase 6). Each biller is reached through the BillerGateway
     * adapter (BILLER_DRIVER): `fake` in development; a real biller is a new
     * driver once there is a contract. Names here are placeholders (تجريبي).
     */
    'billers' => [
        'demo-electricity' => ['name_ar' => 'الكهرباء (تجريبي)', 'category' => 'electricity', 'account_label' => 'رقم الاشتراك', 'pattern' => '/^\d{6,12}$/', 'partial' => false],
        'demo-water' => ['name_ar' => 'المياه (تجريبي)', 'category' => 'water', 'account_label' => 'رقم الاشتراك', 'pattern' => '/^\d{6,12}$/', 'partial' => false],
        'demo-landline' => ['name_ar' => 'الهاتف الأرضي والإنترنت (تجريبي)', 'category' => 'telecom', 'account_label' => 'رقم الهاتف الأرضي', 'pattern' => '/^0\d{8,9}$/', 'partial' => true],
        'demo-mobile' => ['name_ar' => 'رصيد موبايل (تجريبي)', 'category' => 'mobile_topup', 'account_label' => 'رقم الموبايل', 'pattern' => '/^09\d{8}$/', 'partial' => true],
    ],
    'biller_driver' => env('BILLER_DRIVER', 'fake'),

    /*
     * Cards (Phase 6 groundwork). Issued and processed by a licensed issuer
     * partner through the CardIssuer adapter (CARD_ISSUER_DRIVER, `fake` in
     * development). The bank never sees or stores card numbers or CVV: only the
     * issuer's token and the last four digits.
     */
    'cards' => [
        'enabled' => (bool) env('BANK_CARDS_ENABLED', true),
        'issuer_driver' => env('CARD_ISSUER_DRIVER', 'fake'),
        // Signs the issuer's authorization webhooks (shared with the partner).
        'webhook_secret' => env('CARD_ISSUER_WEBHOOK_SECRET'),
        'min_kyc_level' => 2,
        'max_active_per_user' => 2,
        'default_daily_limit_minor' => 50_000_000, // 500,000 SYP
    ],

    // Merchants (Phase 3).
    'merchants' => [
        // Default merchant fee in basis points (100 = 1%), set per merchant on approval.
        'default_fee_bp' => (int) env('BANK_MERCHANT_FEE_BP', 100),
        // Owners need an identity-checked account.
        'min_kyc_level' => 2,
        'categories' => [
            'retail' => 'متجر', 'food' => 'مطعم ومقهى', 'grocery' => 'بقالة وسوبرماركت', 'pharmacy' => 'صيدلية',
            'transport' => 'نقل', 'services' => 'خدمات', 'online' => 'متجر إلكتروني', 'other' => 'أخرى',
        ],
    ],

    // Payment requests (intents) created by merchants.
    'payments' => [
        'default_ttl_minutes' => 30,
        'max_ttl_minutes' => 1440,
        // Asked from the owner's app, with the customer standing there.
        'app_ttl_minutes' => 5,
        // How long a customer has to approve an automatic-payment request.
        'mandate_approval_minutes' => 1440,
        // What the QR code / link carries; the app opens it.
        'link_scheme' => 'teryaqpay://',
    ],

    // Webhooks to merchants: signed, retried after 1m, 5m, 30m, 2h, 6h, 24h.
    'webhooks' => [
        'timeout_seconds' => 5,
        'retry_minutes' => [1, 5, 30, 120, 360, 1440],
        // Plain http only for local development endpoints.
        'allow_http' => (bool) env('BANK_WEBHOOKS_ALLOW_HTTP', false),
    ],

    // Smallest amount for a transfer, cash-in or cash-out (minor units).
    'min_amount_minor' => 10_000, // 100 SYP

    // A cash-out code works this long, then the held money returns to the wallet.
    'cash_out' => [
        'code_ttl_minutes' => 30,
        'max_code_attempts' => 5,
    ],

    // Identity documents for KYC level 2. Private disk, never public URLs.
    'kyc_documents' => [
        'disk' => env('KYC_DISK', 'local'),
        'max_kb' => 8192,
    ],

    /*
     * First anti-money-laundering rules. They raise alerts for compliance to
     * review; they don't block payments (limits do that).
     */
    'aml' => [
        // One movement at or above this.
        'large_minor' => 50_000_000, // 500,000 SYP
        // Many movements just under the large threshold within a day.
        'structuring_floor_bp' => 8000, // 80% of large_minor
        'structuring_count' => 3,
        // Many outgoing movements within an hour.
        'velocity_count' => 10,
        // Accounts younger than this moving at least new_account_minor.
        'new_account_days' => 7,
        'new_account_minor' => 20_000_000, // 200,000 SYP
    ],

    /*
     * Public demo only: fixed server keys for the demo merchants, so that
     * resetting the demo data (migrate:fresh --seed) keeps Teryaq Market and
     * Teryaq Taxi connected. Each key is "{key_id}.{secret}", the same value
     * the partner has in its own TERYAQ_BANK_API_KEY. Unset locally.
     */
    'demo_partners' => [
        'market' => [
            'owner' => '+963999000031',
            'key' => env('BANK_DEMO_MARKET_KEY'),
            'webhook_secret' => env('BANK_DEMO_MARKET_WEBHOOK_SECRET'),
            'webhook_url' => env('BANK_DEMO_MARKET_WEBHOOK_URL'),
        ],
        'taxi' => [
            'owner' => '+963999000033',
            'key' => env('BANK_DEMO_TAXI_KEY'),
            'webhook_secret' => env('BANK_DEMO_TAXI_WEBHOOK_SECRET'),
            'webhook_url' => env('BANK_DEMO_TAXI_WEBHOOK_URL'),
        ],
        // Kasho (a restaurant POS, separate project): its demo restaurant
        // takes payments as the demo corner shop.
        'kasho' => [
            'owner' => '+963999000032',
            'key' => env('BANK_DEMO_KASHO_KEY'),
            'webhook_secret' => env('BANK_DEMO_KASHO_WEBHOOK_SECRET'),
            'webhook_url' => env('BANK_DEMO_KASHO_WEBHOOK_URL'),
        ],
        // Gym Pro (separate project): subscriptions and automatic renewals.
        'gym' => [
            'owner' => '+963999000034',
            'key' => env('BANK_DEMO_GYM_KEY'),
            'webhook_secret' => env('BANK_DEMO_GYM_WEBHOOK_SECRET'),
            'webhook_url' => env('BANK_DEMO_GYM_WEBHOOK_URL'),
        ],
    ],
];
