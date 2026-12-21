"""Seed data (was database/seeders). essentials(): every environment. demo(): fictional data."""
from django.db import transaction

from . import identity as idn
from .ledger import ensure_system_accounts
from .models import Permission, PermissionRole, Role


def roles_and_permissions():
    """Syncs roles and permissions to identity.PERMISSIONS. Safe to run any time."""
    for name, label in idn.PERMISSIONS.items():
        p = Permission.objects.filter(name=name).first() or Permission(name=name)
        p.label_ar = label
        p.save()
    Permission.objects.exclude(name__in=list(idn.PERMISSIONS)).delete()
    ids = dict(Permission.objects.values_list("name", "id"))
    for role_name, perms in idn.ROLE_PERMISSIONS.items():
        ar, en = idn.ROLE_LABELS[role_name]
        role = Role.objects.filter(name=role_name).first() or Role(name=role_name)
        role.label_ar, role.label_en = ar, en
        role.save()
        want = {ids[p] for p in perms}
        have = set(PermissionRole.objects.filter(role_id=role.id).values_list("permission_id", flat=True))
        PermissionRole.objects.filter(role_id=role.id, permission_id__in=have - want).delete()
        PermissionRole.objects.bulk_create([PermissionRole(role_id=role.id, permission_id=i) for i in want - have])


def essentials():
    with transaction.atomic():
        roles_and_permissions()
        ensure_system_accounts()


# ---------------------------------------------------------------- demo (DemoBankSeeder)

DEMO_PASSWORD = "Demo12345"


def demo():
    """Fictional demo data (تجريبي): staff for each role, customers with wallets, deposits
    posted through the real ledger. Every password is Demo12345; customer 0999000011 has
    the PIN 246810. Idempotent: running it again changes nothing."""
    from . import ledger
    from .ledger import credit, debit, open_wallet
    from .models import JournalEntry, User

    for phone, name, role in (
        ("+963999000001", "مدير عام تجريبي", "super_admin"),
        ("+963999000002", "موظف امتثال تجريبي", "compliance"),
        ("+963999000003", "موظف مالية تجريبي", "finance"),
        ("+963999000004", "موظف خدمة عملاء تجريبي", "support"),
    ):
        _demo_user(phone, name, True).assign_role(role)

    settlement = ledger.system("SYS-SETTLEMENT")
    for i, (phone, name, amount) in enumerate((
        ("+963999000011", "عميل تجريبي - رامي", 75_000_000),
        ("+963999000012", "عميلة تجريبية - لينا", 120_000_000),
        ("+963999000013", "عميل تجريبي - باسل", 0),
    )):
        user = _demo_user(phone, name, True)
        user.assign_role("customer")
        wallet = open_wallet(user)
        if amount > 0:
            ledger.post("deposit", "إيداع نقدي تجريبي لدى وكيل", [debit(settlement, amount), credit(wallet, amount)],
                        idempotency_key=f"demo-deposit-{i}", metadata={"channel": "agent", "demo": True})

    # A deposit entered twice by mistake, and its reversal: the ledger corrects without editing history.
    rami = User.objects.get(phone="+963999000011")
    twice = ledger.post("deposit", "إيداع تجريبي مكرر بالخطأ", [debit(settlement, 5_000_000), credit(rami.wallet, 5_000_000)],
                        idempotency_key="demo-deposit-duplicate", metadata={"channel": "agent", "demo": True})
    if not JournalEntry.objects.filter(reverses_id=twice.id).exists():
        ledger.reverse(twice, "إدخال مكرر (تجريبي)", idempotency_key="demo-reversal-duplicate")
    _demo_pin(rami, "246810")

    # Registered but never completed a sign-in: no confirmed number, no wallet.
    _demo_user("+963999000014", "عميل تجريبي غير مؤكَّد", False).assign_role("customer")

    _demo_agent()
    _demo_transfer()
    _demo_kyc()
    _demo_merchants()
    _demo_partner_keys()
    _demo_bill()


def _demo_user(phone, name, verified):
    from .identity import mark_phone_verified
    from .models import User
    from .shared.clock import now
    user = User.objects.filter(phone=phone).first()
    if user is None:
        user = User(phone=phone, name=name, locale="ar", status="active", kyc_level=0, created_at=now(), updated_at=now())
        user.set_password(DEMO_PASSWORD)
        user.save()
    if verified and user.phone_verified_at is None:
        mark_phone_verified(user)  # the same path as a real first sign-in
    return user


def _demo_pin(user, pin):
    from .shared import crypto
    from .shared.clock import now
    if not user.has_pin():
        user.pin_hash, user.pin_set_at = crypto.hash_password(pin), now()
        user.save()


def _demo_agent():
    """An agent whose float was bought the proper way: finance asked, a second person approved."""
    from . import agents, ledger
    from .ledger import open_wallet
    from .models import LedgerRequest, User
    agent = _demo_user("+963999000021", "وكيل تجريبي - محل الأمانة", True)
    agent.assign_role("customer")
    open_wallet(agent)
    super_admin = User.objects.get(phone="+963999000001")
    finance = User.objects.get(phone="+963999000003")
    fl = agent.agent_wallet or agents.register(agent, "محل الأمانة للخدمات (تجريبي)", super_admin)
    _demo_pin(agent, "135792")
    if not LedgerRequest.objects.filter(type="agent_float").exists():
        req = ledger.create_request(finance, "agent_float", {"account": fl.number, "amount_minor": 500_000_000, "bank_receipt": "DEMO-0001"},
                                    "تمويل أولي لرصيد وكيل تجريبي")
        ledger.approve_request(super_admin, req, "تمت مطابقة الإيصال (تجريبي)")


def _demo_transfer():
    """Lina sends Rami 25,000 SYP, so both statements show a transfer."""
    from . import ledger
    from .ledger import credit, debit
    from .models import User
    from .wallets import mask_name
    lina, rami = User.objects.get(phone="+963999000012"), User.objects.get(phone="+963999000011")
    lw, rw = lina.wallet, rami.wallet
    ledger.post("transfer", "تحويل", [debit(lw, 2_500_000), credit(rw, 2_500_000)], idempotency_key="demo-transfer-1", by=lina,
                metadata={"fee_minor": 0, "note": "حصة العشاء (تجريبي)", "counterparty": {
                    "from": {"name": mask_name(lina.name), "wallet": lw.number},
                    "to": {"name": mask_name(rami.name), "wallet": rw.number}}})


def _demo_kyc():
    """Basel has sent his ID for level 2: one item in the compliance queue."""
    from django.core.files.uploadedfile import SimpleUploadedFile

    from . import kyc
    from .models import KycSubmission, User
    basel = User.objects.get(phone="+963999000013")
    if KycSubmission.objects.filter(user_id=basel.id).exists():
        return
    files = {kind: SimpleUploadedFile(f"{kind}.png", demo_png(f"DEMO - {label}"))
             for kind, label in (("front", "ID FRONT"), ("back", "ID BACK"), ("selfie", "SELFIE"))}
    kyc.submit(basel, {"id_type": "national_id", "id_number": "00000000013", "full_name": "باسل تجريبي", "birth_date": "1995-05-05"}, files)


def _demo_merchants():
    """Four approved merchants (Market, a corner shop, Taxi, a gym). Owners' PIN: 135792."""
    from . import merchants
    from .ledger import open_wallet
    from .models import Merchant, User
    compliance = User.objects.get(phone="+963999000002")
    for phone, owner_name, shop, category in (
        ("+963999000031", "مالك تجريبي - ترياق ماركت", "ترياق ماركت (تجريبي)", "online"),
        ("+963999000032", "مالك تجريبي - بقالة الحي", "بقالة الحي (تجريبي)", "grocery"),
        ("+963999000033", "مالك تجريبي - ترياق تاكسي", "ترياق تاكسي (تجريبي)", "transport"),
        ("+963999000034", "مالك تجريبي - جيم برو", "جيم برو (تجريبي)", "services"),
    ):
        owner = _demo_user(phone, owner_name, True)
        owner.assign_role("customer")
        open_wallet(owner)
        owner.kyc_level = 2
        owner.save()
        _demo_pin(owner, "135792")
        if not Merchant.objects.filter(owner_id=owner.id).exists():
            merchants.approve(compliance, merchants.apply(owner, shop, category), None)


def _demo_partner_keys():
    """Public demo: the fixed keys Market, Taxi, Kasho and Gym are configured with. Skipped when unset."""
    from .conf import cfg
    from .models import Merchant, MerchantApiKey, User
    from .shared.clock import now
    for name, p in cfg("demo_partners").items():
        if not p.get("key") or not p.get("webhook_secret") or "." not in str(p["key"]):
            continue
        key_id, secret = str(p["key"]).split(".", 1)
        if MerchantApiKey.objects.filter(key_id=key_id).exists():
            continue
        owner = User.objects.get(phone=p["owner"])
        merchant = Merchant.objects.get(owner_id=owner.id)
        MerchantApiKey.objects.create(
            merchant_id=merchant.id, name=f"demo-{name}", key_id=key_id, secret_hash=MerchantApiKey.hash_secret(secret),
            webhook_url=p.get("webhook_url") or None, webhook_secret=p["webhook_secret"], created_by_id=owner.id,
            created_at=now(), updated_at=now(),
        )


def _demo_bill():
    """Rami paid an electricity bill through the demo biller."""
    from . import bills
    from .models import User
    rami = User.objects.get(phone="+963999000011")
    due = bills.inquire("demo-electricity", "10203042")
    bills.pay(rami, "demo-electricity", "10203042", due.amount_minor, "246810", "demo-bill-1")


_GLYPHS = {  # 5x7, enough for the demo labels
    "A": "01110100011000111111100011000110001", "B": "11110100011000111110100011000111110",
    "C": "01110100011000010000100001000101110", "D": "11110100011000110001100011000111110",
    "E": "11111100001000011110100001000011111", "F": "11111100001000011110100001000010000",
    "I": "01110001000010000100001000010001110", "K": "10001100101010011000101001001010001",
    "L": "10000100001000010000100001000011111", "M": "10001110111010110001100011000110001",
    "N": "10001110011010110011100011000110001", "O": "01110100011000110001100011000101110",
    "R": "11110100011000111110101001001010001", "S": "01111100000111000001000011000111110",
    "T": "11111001000010000100001000010000100", "-": "00000000000000011111000000000000000",
    " ": "0" * 35,
}


def demo_png(label, width=600, height=380, scale=4):
    """A grey card with a label in block letters, clearly not a real document."""
    import struct
    import zlib
    bg, fg = (220, 226, 224), (8, 80, 60)
    rows = [[bg] * width for _ in range(height)]
    text_w = len(label) * 6 * scale
    x0, y0 = max(0, (width - text_w) // 2), (height - 7 * scale) // 2
    for i, ch in enumerate(label.upper()):
        g = _GLYPHS.get(ch, _GLYPHS[" "])
        for gy in range(7):
            for gx in range(5):
                if g[gy * 5 + gx] == "1":
                    for dy in range(scale):
                        for dx in range(scale):
                            x, y = x0 + (i * 6 + gx) * scale + dx, y0 + gy * scale + dy
                            if x < width:
                                rows[y][x] = fg
    raw = b"".join(b"\x00" + bytes(c for px in r for c in px) for r in rows)

    def chunk(kind, data):
        return struct.pack(">I", len(data)) + kind + data + struct.pack(">I", zlib.crc32(kind + data) & 0xFFFFFFFF)

    return (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", width, height, 8, 2, 0, 0, 0))
            + chunk(b"IDAT", zlib.compress(raw, 9)) + chunk(b"IEND", b""))
