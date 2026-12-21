"""The bank's business settings (was config/bank.php). Money is in integer minor units."""
import os

env = os.environ.get


def _bool(name, default):
    return str(env(name, default)).lower() in ("1", "true", "yes", "on")


BANK = {
    "currency": env("BANK_CURRENCY", "SYP"),
    "currency_minor_units": 2,
    "verification": {"ttl_minutes": 5, "max_attempts": 5, "resend_seconds": 60, "max_per_hour": 5},
    "login_challenge_minutes": 5,
    "pin": {"max_attempts": 5, "lock_minutes": 30},
    "security_hold_hours": 24,
    "kyc": {
        "levels": {
            0: {"label_ar": "غير موثّق", "max_balance_minor": 0, "daily_out_minor": 0, "monthly_out_minor": 0},
            1: {"label_ar": "أساسي", "max_balance_minor": 200_000_000, "daily_out_minor": 50_000_000, "monthly_out_minor": 500_000_000},
            2: {"label_ar": "موثّق بالهوية", "max_balance_minor": 2_000_000_000, "daily_out_minor": 500_000_000, "monthly_out_minor": 5_000_000_000},
            3: {"label_ar": "موثّق بالكامل", "max_balance_minor": 20_000_000_000, "daily_out_minor": 5_000_000_000, "monthly_out_minor": 50_000_000_000},
        },
    },
    "system_accounts": {
        "SYS-SETTLEMENT": {"name_ar": "أموال التسوية لدى الشركاء", "normal": "debit"},
        "SYS-FEES": {"name_ar": "إيرادات الرسوم", "normal": "credit"},
        "SYS-SUSPENSE": {"name_ar": "حساب معلّق", "normal": "credit", "allow_negative": True},
        "SYS-CASHOUT-HOLD": {"name_ar": "سحوبات نقدية بانتظار الاستلام", "normal": "credit"},
        "SYS-BILLERS-PAYABLE": {"name_ar": "مستحقات جهات الفواتير", "normal": "credit"},
        "SYS-CARD-SETTLEMENT": {"name_ar": "تسويات البطاقات", "normal": "credit"},
    },
    "timezone": "Asia/Damascus",
    "fees": {
        "transfer": {"bp": 0, "min_minor": 0, "max_minor": 0},
        "cash_in": {"bp": 0, "min_minor": 0, "max_minor": 0},
        "cash_out": {"bp": 100, "min_minor": 50_000, "max_minor": 2_500_000},  # 1%, 500 to 25,000 SYP
        "bill": {"bp": 0, "min_minor": 0, "max_minor": 0},
        "card": {"bp": 0, "min_minor": 0, "max_minor": 0},
    },
    "billers": {
        "demo-electricity": {"name_ar": "الكهرباء (تجريبي)", "category": "electricity", "account_label": "رقم الاشتراك", "pattern": r"^\d{6,12}$", "partial": False},
        "demo-water": {"name_ar": "المياه (تجريبي)", "category": "water", "account_label": "رقم الاشتراك", "pattern": r"^\d{6,12}$", "partial": False},
        "demo-landline": {"name_ar": "الهاتف الأرضي والإنترنت (تجريبي)", "category": "telecom", "account_label": "رقم الهاتف الأرضي", "pattern": r"^0\d{8,9}$", "partial": True},
        "demo-mobile": {"name_ar": "رصيد موبايل (تجريبي)", "category": "mobile_topup", "account_label": "رقم الموبايل", "pattern": r"^09\d{8}$", "partial": True},
    },
    "biller_driver": env("BILLER_DRIVER", "fake"),
    "cards": {
        "enabled": _bool("BANK_CARDS_ENABLED", True),
        "issuer_driver": env("CARD_ISSUER_DRIVER", "fake"),
        "webhook_secret": env("CARD_ISSUER_WEBHOOK_SECRET") or None,
        "min_kyc_level": 2,
        "max_active_per_user": 2,
        "default_daily_limit_minor": 50_000_000,
    },
    "merchants": {
        "default_fee_bp": int(env("BANK_MERCHANT_FEE_BP", "100")),
        "min_kyc_level": 2,
        "categories": {
            "retail": "متجر", "food": "مطعم ومقهى", "grocery": "بقالة وسوبرماركت", "pharmacy": "صيدلية",
            "transport": "نقل", "services": "خدمات", "online": "متجر إلكتروني", "other": "أخرى",
        },
    },
    "payments": {
        "default_ttl_minutes": 30,
        "max_ttl_minutes": 1440,
        "app_ttl_minutes": 5,
        "mandate_approval_minutes": 1440,
        "link_scheme": "teryaqpay://",
    },
    "webhooks": {
        "timeout_seconds": 5,
        "retry_minutes": [1, 5, 30, 120, 360, 1440],
        "allow_http": _bool("BANK_WEBHOOKS_ALLOW_HTTP", False),
    },
    "min_amount_minor": 10_000,
    "cash_out": {"code_ttl_minutes": 30, "max_code_attempts": 5},
    "kyc_documents": {"max_kb": 8192},
    "aml": {
        "large_minor": 50_000_000,
        "structuring_floor_bp": 8000,
        "structuring_count": 3,
        "velocity_count": 10,
        "new_account_days": 7,
        "new_account_minor": 20_000_000,
    },
    "demo_partners": {
        name: {
            "owner": owner,
            "key": env(f"BANK_DEMO_{name.upper()}_KEY") or None,
            "webhook_secret": env(f"BANK_DEMO_{name.upper()}_WEBHOOK_SECRET") or None,
            "webhook_url": env(f"BANK_DEMO_{name.upper()}_WEBHOOK_URL") or None,
        }
        for name, owner in (("market", "+963999000031"), ("taxi", "+963999000033"), ("kasho", "+963999000032"), ("gym", "+963999000034"))
    },
}


def cfg(path, default=None):
    """cfg('pin.max_attempts') reads BANK['pin']['max_attempts']."""
    node = BANK
    for part in path.split("."):
        if isinstance(node, dict) and part.isdigit() and int(part) in node:
            node = node[int(part)]
        elif isinstance(node, dict) and part in node:
            node = node[part]
        else:
            return default
    return node
