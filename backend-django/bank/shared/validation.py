"""Request validation with Laravel's rules and messages, so clients see the same errors.

    data = validate(request, {"phone": "required|string|max:30", "per_page": "nullable|integer|min:1|max:100"},
                    messages={"phone.regex": "..."})

Rules run in order; the first failing rule gives the field its message (Laravel's bail-less
default would list several; the apps only ever show the first). Returns only the fields
that have rules and were sent, like $request->validated().
"""
import re
import uuid as _uuid

from .clock import parse_date
from .errors import ValidationFailed

DEFAULTS = {
    "required": "The {attr} field is required.",
    "string": "The {attr} field must be a string.",
    "integer": "The {attr} field must be an integer.",
    "numeric": "The {attr} field must be a number.",
    "boolean": "The {attr} field must be true or false.",
    "array": "The {attr} field must be an array.",
    "min.string": "The {attr} field must be at least {0} characters.",
    "min.numeric": "The {attr} field must be at least {0}.",
    "min.array": "The {attr} field must have at least {0} items.",
    "max.string": "The {attr} field must not be greater than {0} characters.",
    "max.numeric": "The {attr} field must not be greater than {0}.",
    "max.array": "The {attr} field must not have more than {0} items.",
    "max.file": "The {attr} field must not be greater than {0} kilobytes.",
    "digits": "The {attr} field must be {0} digits.",
    "digits_between": "The {attr} field must be between {0} and {1} digits.",
    "between.numeric": "The {attr} field must be between {0} and {1}.",
    "in": "The selected {attr} is invalid.",
    "regex": "The {attr} field format is invalid.",
    "email": "The {attr} field must be a valid email address.",
    "uuid": "The {attr} field must be a valid UUID.",
    "date": "The {attr} field must be a valid date.",
    "date_format": "The {attr} field must match the format {0}.",
    "confirmed": "The {attr} field confirmation does not match.",
    "different": "The {attr} field and {other} must be different.",
    "url": "The {attr} field must be a valid URL.",
    "after_or_equal": "The {attr} field must be a date after or equal to {other}.",
    "before": "The {attr} field must be a date before {other}.",
    "unique": "The {attr} has already been taken.",
    "file": "The {attr} field must be a file.",
    "letters": "The {attr} field must contain at least one letter.",
    "numbers": "The {attr} field must contain at least one number.",
    "size.string": "The {attr} field must be {0} characters.",
    "required_if": "The {attr} field is required when {other} is {1}.",
    "prohibited": "The {attr} field is prohibited.",
}

PASSWORD = "required|string|min:8|letters|numbers|max:72"
PASSWORD_MESSAGES = {
    "password.min": "كلمة المرور 8 أحرف على الأقل.",
    "password.letters": "كلمة المرور يجب أن تحتوي حرفاً.",
    "password.numbers": "كلمة المرور يجب أن تحتوي رقماً.",
}

_INT = re.compile(r"^[+-]?\d+$")
_NUM = re.compile(r"^[+-]?(\d+(\.\d*)?|\.\d+)$")
_EMAIL = re.compile(r"^[^@\s]+@[^@\s]+\.[^@\s]+$")
_URL = re.compile(r"^https?://[^\s/$.?#][^\s]*$", re.I)


def _is_int(v):
    return isinstance(v, int) and not isinstance(v, bool) or isinstance(v, str) and bool(_INT.match(v))


def _is_num(v):
    return isinstance(v, (int, float)) and not isinstance(v, bool) or isinstance(v, str) and bool(_NUM.match(v))


def _is_file(v):
    return hasattr(v, "read") and hasattr(v, "size")


def _kind(v, rules):
    if _is_file(v):
        return "file"
    if isinstance(v, (list, dict)):
        return "array"
    if any(r in ("integer", "numeric") for r in rules) and _is_num(v):
        return "numeric"
    return "string"


def _size(v, kind):
    if kind == "file":
        return v.size / 1024
    if kind == "array":
        return len(v)
    if kind == "numeric" and _is_num(v):
        return float(v)
    return len(str(v))


def _split(spec):
    if isinstance(spec, (list, tuple)):
        return list(spec)
    out = []
    for part in spec.split("|"):
        out.append(part)
    return out


def validate(data, rules, messages=None, attributes=None):
    """data: a dict (use inputs(request)). rules: {field: "a|b:c" or [rule, callable]}."""
    messages = messages or {}
    errors = {}
    clean = {}
    for field, spec in rules.items():
        rule_list = _split(spec)
        names = [r.split(":", 1)[0] for r in rule_list if isinstance(r, str)]
        present = field in data
        value = data.get(field)
        attr = (attributes or {}).get(field, field.replace("_", " "))

        def fail(rule, *args, other=None):
            key = f"{field}.{rule.split('.')[0]}"
            msg = messages.get(f"{field}.{rule}") or messages.get(key) or messages.get(rule.split(".")[0]) or DEFAULTS.get(rule) or DEFAULTS.get(rule.split(".")[0])
            other_attr = (other or "").replace("_", " ")
            errors.setdefault(field, []).append(msg.format(*args, attr=attr, other=other_attr))

        if "sometimes" in names and not present:
            continue
        empty = value is None or value == "" or value == [] and "array" not in names
        if empty:
            if "required" in names:
                fail("required")
            elif "required_if" in names:
                spec_r = next(r for r in rule_list if isinstance(r, str) and r.startswith("required_if:"))
                other, *vals = spec_r.split(":", 1)[1].split(",")
                if str(data.get(other)) in vals:
                    fail("required_if", other, vals[0], other=other)
            if present and "nullable" in names or present and not ("required" in names):
                clean[field] = None if value == "" else value
            continue
        if "prohibited" in names:
            fail("prohibited")
            continue
        kind = _kind(value, names)
        stop = "bail" in names  # Laravel checks every rule of a field unless it says bail
        for rule in rule_list:
            if callable(rule):
                msg = rule(value, data)
                if msg:
                    errors.setdefault(field, []).append(msg)
                    if stop:
                        break
                continue
            name, _, arg = rule.partition(":")
            args = arg.split(",") if arg else []
            bad = False
            if name in ("required", "nullable", "sometimes", "bail", "required_if", "present"):
                continue
            elif name == "string":
                bad = not isinstance(value, str)
            elif name == "integer":
                bad = not _is_int(value)
            elif name == "numeric":
                bad = not _is_num(value)
            elif name == "boolean":
                bad = value not in (True, False, 0, 1, "0", "1", "true", "false")
            elif name == "array":
                bad = not isinstance(value, (list, dict))
            elif name == "file" or name == "image":
                bad = not _is_file(value)
            elif name in ("min", "max", "size"):
                n = float(args[0])
                s = _size(value, kind)
                bad = s < n if name == "min" else s > n if name == "max" else s != n
                if bad:
                    fail(f"{name}.{kind}", args[0])
                    if stop:
                        break
                continue
            elif name == "between":
                s = _size(value, kind)
                bad = not (float(args[0]) <= s <= float(args[1]))
                if bad:
                    fail(f"between.{kind}", *args)
                    if stop:
                        break
                continue
            elif name == "digits":
                bad = not (isinstance(value, (str, int)) and re.fullmatch(r"\d+", str(value)) and len(str(value)) == int(args[0]))
            elif name == "digits_between":
                bad = not (re.fullmatch(r"\d+", str(value)) and int(args[0]) <= len(str(value)) <= int(args[1]))
            elif name == "in":
                bad = str(value) not in args or isinstance(value, (list, dict))
            elif name == "regex":
                pat = arg
                if len(pat) > 1 and pat[0] == "/":
                    body, _, flags = pat[1:].rpartition("/")
                    pat = ("(?i)" if "i" in flags else "") + body
                bad = not isinstance(value, (str, int)) or not re.search(pat, str(value))
            elif name == "email":
                bad = not isinstance(value, str) or not _EMAIL.match(value)
            elif name == "uuid":
                try:
                    _uuid.UUID(str(value))
                    bad = not re.fullmatch(r"[0-9a-fA-F-]{36}", str(value))
                except ValueError:
                    bad = True
            elif name == "url":
                bad = not isinstance(value, str) or not _URL.match(value)
            elif name == "date":
                bad = parse_date(value) is None
            elif name == "date_format":
                bad = parse_date(value) is None
            elif name == "confirmed":
                bad = data.get(f"{field}_confirmation") != value
            elif name == "different":
                bad = data.get(args[0]) == value
                if bad:
                    fail("different", other=args[0])
                    if stop:
                        break
                continue
            elif name in ("after_or_equal", "before"):
                other = data.get(args[0])
                a, b = parse_date(value), parse_date(other) if other is not None else parse_date(args[0])
                if b is not None and a is not None:
                    bad = a < b if name == "after_or_equal" else a >= b
                if bad:
                    fail(name, other=args[0])
                    if stop:
                        break
                continue
            elif name == "letters":
                bad = not re.search(r"[^\W\d_]", str(value))
            elif name == "numbers":
                bad = not re.search(r"\d", str(value))
            else:
                raise ValueError(f"Unknown rule {name}")
            if bad:
                fail(name, *args)
                if stop:
                    break
        clean[field] = value
    if errors:
        raise ValidationFailed(errors)
    return clean
