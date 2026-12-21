"""The ledger: the only way money moves (was Modules/Ledger, ADR-2).

Every movement is one balanced journal entry; balances are updated in the same transaction,
under row locks taken in id order. An idempotency key makes retries safe. The database
re-checks what matters (balanced entries, no overdraft, append-only).
"""
import hashlib
import json
import re
import secrets
from dataclasses import dataclass

from django.core.cache import cache
from django.db import IntegrityError, connection, transaction
from django.db.models import Q, Sum

from .conf import cfg
from .models import (ACCOUNT_STATUS_LABELS, ACCOUNT_TYPE_LABELS, ENTRY_TYPE_LABELS, JournalEntry, JournalLine,
                     LedgerAccount, LedgerRequest, RoleUser, User)
from .shared import audit, crypto, phone
from .shared.clock import iso, now, start_of_day_in
from .shared.errors import DomainError, NotFound, ValidationFailed
from .shared.http import endpoint, get_or_404, inputs, int_id
from .shared.responses import Page, created, ok, paginated
from .shared.validation import validate

REFERENCE_ALPHABET = "23456789ABCDEFGHJKLMNPQRSTUVWXYZ"
ENTRY_TYPES = list(ENTRY_TYPE_LABELS)


@dataclass(frozen=True)
class Posting:
    account: LedgerAccount
    side: str  # "debit" | "credit"
    amount: int


def debit(account, amount):
    return Posting(account, "debit", int(amount))


def credit(account, amount):
    return Posting(account, "credit", int(amount))


def opposite(side):
    return "credit" if side == "debit" else "debit"


# ---------------------------------------------------------------- posting

def post(type, description, postings, idempotency_key=None, by=None, metadata=None, reverses=None):
    _assert_balanced(postings)
    h = _request_hash(type, postings)
    if idempotency_key is not None:
        existing = _replay(idempotency_key, h)
        if existing:
            return existing

    with transaction.atomic():
        ids = sorted({p.account.id for p in postings})
        accounts = {a.id: a for a in LedgerAccount.objects.select_for_update().filter(id__in=ids).order_by("id")}

        # A concurrent request with the same key may have won while we waited.
        if idempotency_key is not None:
            existing = _replay(idempotency_key, h)
            if existing:
                return existing

        balances = {}
        for account in accounts.values():
            if account.status != "active":
                frozen = account.status == "frozen"
                raise DomainError("account_frozen" if frozen else "account_closed",
                                  "الحساب مجمّد ولا يقبل عمليات." if frozen else "الحساب مغلق.", 409,
                                  {"account": account.number})
            balances[account.id] = account.balance_minor

        lines = []
        for p in postings:
            account = accounts[p.account.id]
            balances[account.id] += account.delta(p.side, p.amount)
            lines.append((account, p, balances[account.id]))
        for account in accounts.values():
            if balances[account.id] < 0 and not account.allow_negative:
                raise DomainError("insufficient_funds", "الرصيد غير كافٍ.", 422, {"account": account.number})

        entry = _insert_entry(dict(
            reference=_new_reference(), type=type, description=description[:255], idempotency_key=idempotency_key,
            request_hash=h, reverses_id=reverses.id if reverses else None, created_by_id=by.id if by else None,
            metadata=metadata or None, posted_at=now(),
        ))
        if entry is None:
            # Lost an idempotency race on accounts we didn't share a lock on.
            return _replay(idempotency_key, h)

        t = now()
        JournalLine.objects.bulk_create([
            JournalLine(entry_id=entry.id, account_id=a.id, currency=a.currency, direction=p.side,
                        amount_minor=p.amount, balance_after_minor=after, created_at=t)
            for a, p, after in lines
        ])
        for account in accounts.values():
            if balances[account.id] != account.balance_minor:
                LedgerAccount.objects.filter(pk=account.id).update(balance_minor=balances[account.id], updated_at=t)

        # Run the database's balance check now rather than at commit.
        with connection.cursor() as c:
            c.execute("SET CONSTRAINTS journal_lines_balanced IMMEDIATE")
            c.execute("SET CONSTRAINTS journal_lines_balanced DEFERRED")
        return _load(entry)


def reverse(entry, reason, by=None, idempotency_key=None):
    if entry.type == "reversal":
        raise DomainError("cannot_reverse_reversal", "لا يمكن عكس عملية عكس؛ أنشئ قيد تصحيح.", 409)
    if JournalEntry.objects.filter(reverses_id=entry.id).exists():
        raise DomainError("already_reversed", "عُكست هذه العملية مسبقاً.", 409)
    postings = [Posting(line.account, opposite(line.direction), line.amount_minor)
                for line in entry.lines.select_related("account").order_by("id")]
    with transaction.atomic():
        reversal = post("reversal", f"عكس العملية {entry.reference}: {reason}", postings, idempotency_key, by,
                        {"reason": reason}, entry)
        audit.record("ledger.entry_reversed", entry, {"reversal": reversal.reference, "reason": reason}, by)
        return reversal


def _assert_balanced(postings):
    if len(postings) < 2:
        raise ValueError("A journal entry needs at least two postings.")
    totals, sides = {}, {}
    for p in postings:
        if not isinstance(p, Posting) or p.amount <= 0:
            raise ValueError("Postings must be Posting objects with a positive amount.")
        cur = p.account.currency
        totals[cur] = totals.get(cur, 0) + (p.amount if p.side == "debit" else -p.amount)
        sides.setdefault(p.account.id, set()).add(p.side)
    for cur, total in totals.items():
        if total != 0:
            raise ValueError(f"Postings in {cur} don't balance (difference {total}).")
    for account_id, s in sides.items():
        if len(s) > 1:
            raise ValueError(f"Account {account_id} is both debited and credited in one entry.")


def _request_hash(type, postings):
    """Same bytes as PHP's hash('sha256', json_encode([type, sorted parts]))."""
    parts = sorted([p.account.id, p.side, p.amount] for p in postings)
    return hashlib.sha256(json.dumps([type, parts], separators=(",", ":")).encode()).hexdigest()


def _replay(key, h):
    existing = JournalEntry.objects.filter(idempotency_key=key).first()
    if existing is None:
        return None
    if not crypto.equals((existing.request_hash or "").strip(), h):
        raise DomainError("idempotency_conflict", "استُخدم مفتاح العملية نفسه لعملية مختلفة.", 409)
    return _load(existing)


def _insert_entry(attrs):
    try:
        with transaction.atomic():
            return JournalEntry.objects.create(**attrs)
    except IntegrityError as e:
        if attrs["idempotency_key"] is not None and "idempotency_key" in str(e):
            return None
        raise


def _load(entry):
    entry._lines = list(entry.lines.select_related("account", "account__owner").order_by("id"))
    return entry


def _new_reference():
    chars = "".join(secrets.choice(REFERENCE_ALPHABET) for _ in range(8))
    return "TB" + now().strftime("%y%m%d") + chars


# ---------------------------------------------------------------- accounts

def open_wallet(user):
    currency = cfg("currency")
    with transaction.atomic():
        # Serialize on the user row so two requests can't both open one.
        User.objects.select_for_update().filter(pk=user.id).first()
        existing = LedgerAccount.objects.filter(owner_id=user.id, type="customer_wallet", currency=currency).first()
        if existing:
            return existing
        account = LedgerAccount.objects.create(
            number=next_wallet_number(), type="customer_wallet", owner_id=user.id, currency=currency,
            normal_side="credit", status="active", allow_negative=False, balance_minor=0,
        )
        audit.record("account.opened", account, {"type": "customer_wallet"}, user)
        return account


def system(number):
    account = LedgerAccount.objects.filter(number=number, type="system").first()
    if account is None:
        raise NotFound()
    return account


def ensure_system_accounts():
    for number, d in cfg("system_accounts").items():
        account = LedgerAccount.objects.filter(number=number).first() or LedgerAccount(number=number, balance_minor=0)
        account.type = "system"
        account.name_ar = d["name_ar"]
        account.currency = account.currency or cfg("currency")
        account.normal_side = account.normal_side or d["normal"]
        account.allow_negative = bool(d.get("allow_negative", False))
        account.status = account.status or "active"
        account.save()


def freeze(account, reason, actor):
    if account.type == "system":
        raise DomainError("system_account", "لا يمكن تجميد حسابات البنك الداخلية.", 409)
    if account.status != "active":
        raise DomainError("not_active", "الحساب ليس فعّالاً.", 409)
    with transaction.atomic():
        account.status, account.frozen_at, account.frozen_reason = "frozen", now(), reason
        account.save()
        audit.record("account.frozen", account, {"reason": reason}, actor)
        return account


def unfreeze(account, actor):
    if account.status != "frozen":
        raise DomainError("not_frozen", "الحساب غير مجمّد.", 409)
    with transaction.atomic():
        was = account.frozen_reason
        account.status, account.frozen_at, account.frozen_reason = "active", None, None
        account.save()
        audit.record("account.unfrozen", account, {"was": was}, actor)
        return account


def next_wallet_number():
    with connection.cursor() as c:
        c.execute("select nextval('wallet_number_seq')")
        seq = int(c.fetchone()[0])
    body = "70" + f"{seq:09d}"
    return body + _luhn_digit(body)


def is_valid_wallet_number(number):
    return bool(re.fullmatch(r"70\d{10}", number)) and _luhn_digit(number[:-1]) == number[-1]


def _luhn_digit(body):
    total, double = 0, True
    for ch in reversed(body):
        d = int(ch)
        if double:
            d *= 2
            if d > 9:
                d -= 9
        total += d
        double = not double
    return str((10 - total % 10) % 10)


# ---------------------------------------------------------------- four-eyes requests

def create_request(actor, type, payload, reason):
    checks = {"agent_float": _check_float, "adjustment": _check_adjustment, "reversal": _check_reversal}
    if type not in checks:
        raise ValidationFailed.one("type", "نوع الطلب غير معروف.")
    amount, clean = checks[type](payload)
    with transaction.atomic():
        row = LedgerRequest.objects.create(type=type, status="pending", payload=clean, amount_minor=amount,
                                           reason=reason, requested_by_id=actor.id)
        audit.record("ledger.request_created", row, {"type": type, "amount_minor": amount}, actor)
        return row


def approve_request(actor, request, note):
    _assert_reviewable(actor, request)
    try:
        with transaction.atomic():
            row = LedgerRequest.objects.select_for_update().get(pk=request.id)
            if row.status != "pending":
                raise DomainError("request_closed", "هذا الطلب لم يعد بانتظار الاعتماد.", 409)
            entry = _execute(row, actor)
            row.status, row.reviewed_by_id, row.reviewed_at = "approved", actor.id, now()
            row.review_note, row.entry_id = note, entry.id
            row.save()
            audit.record("ledger.request_approved", row, {"entry": entry.reference}, actor)
            return row
    except DomainError as e:
        if e.code == "request_closed":
            raise
        # The posting itself was refused: record why, so the request doesn't sit pending.
        request.status, request.reviewed_by_id, request.reviewed_at = "failed", actor.id, now()
        request.review_note = e.message[:500]
        request.save()
        audit.record("ledger.request_failed", request, {"error": e.code}, actor)
        raise


def reject_request(actor, request, note):
    _assert_reviewable(actor, request)
    request.status, request.reviewed_by_id, request.reviewed_at, request.review_note = "rejected", actor.id, now(), note
    request.save()
    audit.record("ledger.request_rejected", request, {"note": note}, actor)
    return request


def _assert_reviewable(actor, request):
    if request.requested_by_id == actor.id:
        raise DomainError("four_eyes", "لا يمكنك اعتماد طلب قدّمته بنفسك؛ يلزم موظف آخر.", 403)
    if request.status != "pending":
        raise DomainError("request_closed", "هذا الطلب لم يعد بانتظار الاعتماد.", 409)


def _execute(row, approver):
    p = row.payload
    key = f"ledger-request:{row.id}"
    meta = {"ledger_request_id": row.id, "requested_by": row.requested_by_id, "approved_by": approver.id}
    if row.type == "agent_float":
        return post("deposit", "تمويل رصيد وكيل نقداً لدى البنك",
                    [debit(system("SYS-SETTLEMENT"), row.amount_minor), credit(_account(p["account"]), row.amount_minor)],
                    key, approver, {**meta, "bank_receipt": p["bank_receipt"]})
    if row.type == "adjustment":
        return post("adjustment", "قيد تصحيح: " + row.reason,
                    [debit(_account(p["debit_account"]), row.amount_minor), credit(_account(p["credit_account"]), row.amount_minor)],
                    key, approver, meta)
    entry = JournalEntry.objects.filter(reference=p["reference"]).first()
    if entry is None:
        raise NotFound()
    return reverse(entry, row.reason, approver, key)


def _check_float(p):
    account = _account(str(p.get("account") or ""), "account")
    if account.type != "agent_wallet":
        raise ValidationFailed.one("account", "الحساب ليس رصيد وكيل.")
    amount = _amount(p)
    receipt = p.get("bank_receipt")
    if receipt is None or str(receipt).strip() == "":
        raise ValidationFailed.one("bank_receipt", "أدخل رقم إيصال الإيداع النقدي.")
    return amount, {"account": account.number, "bank_receipt": str(receipt)[:60]}


def _check_adjustment(p):
    d = _account(str(p.get("debit_account") or ""), "debit_account")
    c = _account(str(p.get("credit_account") or ""), "credit_account")
    if d.id == c.id:
        raise ValidationFailed.one("credit_account", "اختر حسابين مختلفين.")
    if d.currency != c.currency:
        raise ValidationFailed.one("credit_account", "الحسابان بعملتين مختلفتين.")
    return _amount(p), {"debit_account": d.number, "credit_account": c.number}


def _check_reversal(p):
    entry = JournalEntry.objects.filter(reference=str(p.get("reference") or "").upper()).first()
    if entry is None:
        raise ValidationFailed.one("reference", "لا توجد عملية بهذا المرجع.")
    if entry.type == "reversal" or JournalEntry.objects.filter(reverses_id=entry.id).exists():
        raise ValidationFailed.one("reference", "هذه العملية عكس، أو عُكست مسبقاً.")
    amount = entry.lines.filter(direction="debit").aggregate(s=Sum("amount_minor"))["s"] or 0
    return int(amount), {"reference": entry.reference}


def _amount(p):
    v = p.get("amount_minor")
    if isinstance(v, bool):
        v = int(v)
    if isinstance(v, int):
        amount = v
    elif isinstance(v, str) and re.fullmatch(r"\s*[+-]?\d+\s*", v):
        amount = int(v)
    else:
        amount = None
    if amount is None or amount <= 0:
        raise ValidationFailed.one("amount_minor", "أدخل مبلغاً صحيحاً.")
    return amount


def _account(number, field="account"):
    account = LedgerAccount.objects.filter(number=re.sub(r"\s+", "", number)).first()
    if account is None:
        raise ValidationFailed.one(field, "لا يوجد حساب بهذا الرقم.")
    return account


# ---------------------------------------------------------------- verifier

def verify():
    with connection.cursor() as c:
        c.execute("""
            SELECT e.reference FROM journal_entries e LEFT JOIN journal_lines l ON l.entry_id = e.id
            GROUP BY e.id, e.reference
            HAVING count(l.id) < 2
                OR sum(CASE WHEN l.direction = 'debit' THEN l.amount_minor ELSE -l.amount_minor END) <> 0
            ORDER BY e.id LIMIT 100""")
        unbalanced = [r[0] for r in c.fetchall()]
        c.execute("""
            SELECT a.number, a.balance_minor AS stored, COALESCE(s.computed, 0) AS computed,
                   last_line.balance_after_minor AS last_line
            FROM ledger_accounts a
            LEFT JOIN (
                SELECT l.account_id,
                       sum(CASE WHEN l.direction = a2.normal_side THEN l.amount_minor ELSE -l.amount_minor END) AS computed
                FROM journal_lines l JOIN ledger_accounts a2 ON a2.id = l.account_id
                GROUP BY l.account_id
            ) s ON s.account_id = a.id
            LEFT JOIN LATERAL (
                SELECT balance_after_minor FROM journal_lines WHERE account_id = a.id ORDER BY id DESC LIMIT 1
            ) last_line ON true
            WHERE a.balance_minor <> COALESCE(s.computed, 0)
               OR (last_line.balance_after_minor IS NOT NULL AND last_line.balance_after_minor <> a.balance_minor)
            ORDER BY a.id LIMIT 100""")
        mismatched = [{"number": r[0], "stored_minor": int(r[1]), "computed_minor": int(r[2]),
                       "last_line_minor": None if r[3] is None else int(r[3])} for r in c.fetchall()]
        c.execute("""
            SELECT currency,
                   sum(CASE WHEN normal_side = 'debit' THEN balance_minor ELSE 0 END),
                   sum(CASE WHEN normal_side = 'credit' THEN balance_minor ELSE 0 END)
            FROM ledger_accounts GROUP BY currency ORDER BY currency""")
        trial = [{"currency": r[0], "debit_normal_minor": int(r[1]), "credit_normal_minor": int(r[2]),
                  "balanced": int(r[1]) == int(r[2])} for r in c.fetchall()]
    return {
        "ok": not unbalanced and not mismatched and all(t["balanced"] for t in trial),
        "checked_at": iso(now()),
        "accounts": LedgerAccount.objects.count(),
        "entries": JournalEntry.objects.count(),
        "unbalanced_entries": unbalanced,
        "mismatched_accounts": mismatched,
        "trial_balance": trial,
    }


# ---------------------------------------------------------------- presenters

def present_account(a, with_owner=True):
    data = {
        "id": a.id,
        "number": a.number,
        "number_display": a.formatted_number(),
        "type": a.type,
        "type_label": ACCOUNT_TYPE_LABELS[a.type],
        "name": a.name_ar if a.name_ar is not None else (a.owner.name if a.owner_id else None),
    }
    if with_owner:
        o = a.owner if a.owner_id else None
        data["owner"] = {"id": o.id, "name": o.name, "phone": o.phone, "kyc_level": int(o.kyc_level)} if o else None
    data.update({
        "currency": a.currency,
        "normal_side": a.normal_side,
        "balance_minor": a.balance_minor,
        "status": a.status,
        "status_label": ACCOUNT_STATUS_LABELS[a.status],
        "frozen_at": iso(a.frozen_at),
        "frozen_reason": a.frozen_reason,
        "opened_at": iso(a.created_at),
    })
    return data


def present_entry(e):
    creator = e.created_by if e.created_by_id else None
    reversed_by = e.reversal()
    return {
        "reference": e.reference,
        "type": e.type,
        "type_label": ENTRY_TYPE_LABELS[e.type],
        "description": e.description,
        "posted_at": iso(e.posted_at),
        "created_by": {"id": creator.id, "name": creator.name} if creator else None,
        "reverses": e.reverses.reference if e.reverses_id else None,
        "reversed_by": reversed_by.reference if reversed_by else None,
        "metadata": e.metadata,
        "lines": [{
            "account": l.account.number,
            "account_name": l.account.name_ar if l.account.name_ar is not None else (l.account.owner.name if l.account.owner_id else None),
            "direction": l.direction,
            "amount_minor": l.amount_minor,
            "currency": l.currency,
            "balance_after_minor": l.balance_after_minor,
        } for l in e.lines_list()],
    }


def present_line(l):
    """One statement line; `flow` is from the holder's point of view."""
    e = l.entry
    inflow = l.direction == l.account.normal_side
    meta = e.metadata or {}
    counterparty = meta.get("counterparty") if isinstance(meta.get("counterparty"), dict) else {}
    return {
        "id": l.id,
        "reference": e.reference,
        "type": e.type,
        "type_label": ENTRY_TYPE_LABELS[e.type],
        "description": e.description,
        "flow": "in" if inflow else "out",
        "amount_minor": l.amount_minor,
        "signed_amount_minor": l.amount_minor if inflow else -l.amount_minor,
        "balance_after_minor": l.balance_after_minor,
        "counterparty": counterparty.get("from" if inflow else "to"),
        "fee_minor": 0 if inflow else int(meta.get("fee_minor") or 0),
        "note": meta.get("note"),
        "currency": l.currency,
        "posted_at": iso(e.posted_at),
    }


def present_request(r):
    req = r.requested_by
    rev = r.reviewed_by if r.reviewed_by_id else None
    return {
        "id": r.id,
        "type": r.type,
        "type_label": LedgerRequest.TYPE_LABELS[r.type],
        "status": r.status,
        "status_label": LedgerRequest.STATUS_LABELS[r.status],
        "payload": r.payload,
        "amount_minor": r.amount_minor,
        "reason": r.reason,
        "requested_by": {"id": req.id, "name": req.name},
        "reviewed_by": {"id": rev.id, "name": rev.name} if rev else None,
        "review_note": r.review_note,
        "entry": r.entry.reference if r.entry_id else None,
        "created_at": iso(r.created_at),
        "reviewed_at": iso(r.reviewed_at),
    }


# ---------------------------------------------------------------- views

LEDGER_VIEW, LEDGER_ADJUST, LEDGER_APPROVE, ACCOUNTS_FREEZE = "ledger.view", "ledger.adjust", "ledger.approve", "accounts.freeze"


def _account_or_404(account_id):
    return get_or_404(LedgerAccount.objects.select_related("owner"), pk=int_id(account_id))


@endpoint("GET", permission=LEDGER_VIEW)
def accounts_view(request):
    f = validate(inputs(request), {
        "type": "nullable|in:" + ",".join(ACCOUNT_TYPE_LABELS),
        "status": "nullable|in:" + ",".join(ACCOUNT_STATUS_LABELS),
        "search": "nullable|string|max:50",
        "per_page": "nullable|integer|min:1|max:100",
    })
    qs = LedgerAccount.objects.select_related("owner")
    if f.get("type"):
        qs = qs.filter(type=f["type"])
    if f.get("status"):
        qs = qs.filter(status=f["status"])
    search = (f.get("search") or "").strip()
    if search:
        digits = re.sub(r"\s+", "", phone.western_digits(search))
        owner_q = Q(name__icontains=search)
        p = phone.normalize(search)
        if p:
            owner_q |= Q(phone=p)
        qs = qs.filter(Q(number__istartswith=digits) | Q(name_ar__icontains=search)
                       | Q(owner_id__in=User.objects.filter(owner_q).values("id")))
    from django.db.models import Case, IntegerField, Value, When
    qs = qs.annotate(_sys=Case(When(type="system", then=Value(0)), default=Value(1), output_field=IntegerField())).order_by("_sys", "id")
    return paginated(Page(qs, request, f.get("per_page") or 25), present_account)


@endpoint("GET", permission=LEDGER_VIEW)
def account_view(request, account):
    a = _account_or_404(account)
    if a.owner_id is not None:
        audit.record("account.viewed", a)
    return ok(present_account(a))


@endpoint("GET", permission=LEDGER_VIEW)
def account_lines_view(request, account):
    a = _account_or_404(account)
    per_page = validate(inputs(request), {"per_page": "nullable|integer|min:1|max:100"}).get("per_page") or 25
    qs = a.lines.select_related("entry", "account").order_by("-id")
    return paginated(Page(qs, request, per_page), present_line)


@endpoint("GET", permission=LEDGER_VIEW)
def entry_view(request, reference):
    e = (JournalEntry.objects.select_related("created_by", "reverses").filter(reference=reference.upper()).first())
    if e is None:
        raise NotFound()
    _load(e)
    return ok(present_entry(e))


@endpoint("GET", permission=LEDGER_VIEW)
def verify_view(request):
    return ok(verify())


@endpoint("POST", permission=ACCOUNTS_FREEZE)
def freeze_view(request, account):
    a = _account_or_404(account)
    reason = validate(inputs(request), {"reason": "required|string|min:5|max:255"})["reason"]
    return ok(present_account(freeze(a, reason, request.user)))


@endpoint("POST", permission=ACCOUNTS_FREEZE)
def unfreeze_view(request, account):
    return ok(present_account(unfreeze(_account_or_404(account), request.user)))


def _requests_index(request):
    if not request.user.has_permission(LEDGER_VIEW):
        from .shared.errors import Forbidden
        raise Forbidden()
    status = validate(inputs(request), {"status": "nullable|in:pending,approved,rejected,failed"}).get("status") or "pending"
    qs = LedgerRequest.objects.filter(status=status).select_related("requested_by", "reviewed_by", "entry").order_by("-id")
    return paginated(Page(qs, request, 25), present_request)


def _requests_store(request):
    if not request.user.has_permission(LEDGER_ADJUST):
        from .shared.errors import Forbidden
        raise Forbidden()
    data = validate(inputs(request), {
        "type": "required|in:agent_float,adjustment,reversal",
        "payload": "required|array",
        "reason": "required|string|min:5|max:500",
    })
    payload = data["payload"] if isinstance(data["payload"], dict) else dict(enumerate(data["payload"]))
    row = create_request(request.user, data["type"], payload, data["reason"])
    return created(present_request(row))


@endpoint("GET", "POST")
def requests_view(request):
    return _requests_index(request) if request.method == "GET" else _requests_store(request)


def _request_or_404(request_id):
    return get_or_404(LedgerRequest, pk=int_id(request_id))


@endpoint("POST", permission=LEDGER_APPROVE)
def approve_view(request, ledger_request):
    row = _request_or_404(ledger_request)
    note = validate(inputs(request), {"note": "nullable|string|max:500"}).get("note")
    return ok(present_request(approve_request(request.user, row, note)))


@endpoint("POST", permission=LEDGER_APPROVE)
def reject_view(request, ledger_request):
    row = _request_or_404(ledger_request)
    note = validate(inputs(request), {"note": "required|string|min:5|max:500"})["note"]
    return ok(present_request(reject_request(request.user, row, note)))


@endpoint("GET", permission="users.view")
def overview_view(request):
    from django.db.models import Count
    from .models import AmlAlert, BillPayment, CashOutRequest, KycSubmission, Merchant

    user = request.user
    can = user.has_permission
    queues = {}
    if can("kyc.review"):
        queues["kyc_pending"] = KycSubmission.objects.filter(status="pending").count()
    if can("aml.review"):
        queues["aml_open"] = AmlAlert.objects.filter(status="open").count()
    if can("merchants.review"):
        queues["merchants_pending"] = Merchant.objects.filter(status="pending").count()
    if can(LEDGER_VIEW):
        queues["ledger_requests_pending"] = LedgerRequest.objects.filter(status="pending").count()
        queues["cash_outs_pending"] = CashOutRequest.objects.filter(status="pending").count()
        queues["bills_processing"] = BillPayment.objects.filter(status="processing").count()
    data = {"queues": queues}

    if can(LEDGER_VIEW):
        def summary(t):
            qs = LedgerAccount.objects.filter(type=t)
            return {"count": qs.count(), "balance_minor": int(qs.aggregate(s=Sum("balance_minor"))["s"] or 0)}

        since = start_of_day_in(cfg("timezone"))
        with connection.cursor() as c:
            c.execute("""
                SELECT e.type, count(DISTINCT e.id), sum(l.amount_minor)
                FROM journal_entries e JOIN journal_lines l ON l.entry_id = e.id AND l.direction = 'debit'
                WHERE e.posted_at >= %s GROUP BY e.type""", [since])
            today = [{"type": r[0], "entries": int(r[1]), "volume_minor": int(r[2])} for r in c.fetchall()]
        data["money"] = {
            "customer_wallets": summary("customer_wallet"),
            "merchant_wallets": summary("merchant_wallet"),
            "agent_floats": summary("agent_wallet"),
            "system": [{"id": a.id, "number": a.number, "name": a.name_ar, "balance_minor": a.balance_minor}
                       for a in LedgerAccount.objects.filter(type="system").order_by("id")],
            "today": today,
        }
        # The full check reads every line; once a minute is plenty for a home page.
        report = cache.get("admin-overview-ledger-check")
        if report is None:
            report = verify()
            cache.set("admin-overview-ledger-check", report, 60)
        data["ledger"] = {"ok": report["ok"], "checked_at": report["checked_at"], "entries": report["entries"]}

    data["customers"] = {"count": RoleUser.objects.filter(role__name="customer").values("user_id").distinct().count()}
    return ok(data)
