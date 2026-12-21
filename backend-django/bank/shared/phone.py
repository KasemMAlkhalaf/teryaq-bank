"""Syrian mobile numbers, stored as +9639XXXXXXXX."""
import re

PATTERN = r"^\+9639\d{8}$"
_DIGITS = str.maketrans("٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹", "01234567890123456789")


def western_digits(value):
    return str(value).translate(_DIGITS)


def normalize(value):
    if value is None:
        return None
    digits = re.sub(r"[\s\-().]", "", western_digits(value))
    m = re.match(r"^(?:\+|00)?963(9\d{8})$", digits) or re.match(r"^0?(9\d{8})$", digits)
    return "+963" + m.group(1) if m else None


def format_local(e164):
    m = re.match(r"^\+963(9\d{2})(\d{3})(\d{3})$", e164 or "")
    return f"0{m.group(1)} {m.group(2)} {m.group(3)}" if m else (e164 or "")
