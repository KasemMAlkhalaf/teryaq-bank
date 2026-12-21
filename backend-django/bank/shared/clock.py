"""Time, the way the Laravel app stored it: naive timestamps in APP_TIMEZONE, whole seconds."""
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo

from django.conf import settings

_frozen = None  # tests travel in time with travel()


def app_tz():
    return ZoneInfo(settings.APP_TIMEZONE)


def now():
    if _frozen is not None:
        return _frozen
    return datetime.now(app_tz()).replace(tzinfo=None, microsecond=0)


def travel(seconds=0, *, to=None):
    """Move the clock (tests). travel(61) or travel(to=datetime). travel_back() resets."""
    global _frozen
    _frozen = to if to is not None else now() + timedelta(seconds=seconds)
    return _frozen


def travel_back():
    global _frozen
    _frozen = None


def iso(dt):
    """Laravel's toIso8601String(): 2026-12-20T10:00:00+03:00."""
    if dt is None:
        return None
    if dt.tzinfo is None:
        dt = dt.replace(tzinfo=app_tz())
    return dt.replace(microsecond=0).isoformat()


def local(dt, tz):
    """A naive app-time datetime seen in another timezone (still naive)."""
    return dt.replace(tzinfo=app_tz()).astimezone(ZoneInfo(tz)).replace(tzinfo=None)


def start_of_day_in(tz, months=False):
    """Midnight today (or the 1st of the month) in tz, as naive app time."""
    t = datetime.now(app_tz()) if _frozen is None else _frozen.replace(tzinfo=app_tz())
    t = t.astimezone(ZoneInfo(tz))
    t = t.replace(hour=0, minute=0, second=0, microsecond=0)
    if months:
        t = t.replace(day=1)
    return t.astimezone(app_tz()).replace(tzinfo=None)


def parse_date(value):
    """A date or datetime string as naive app time, or None if it is not one."""
    if value is None:
        return None
    s = str(value).strip()
    for fmt in ("%Y-%m-%d", "%Y-%m-%d %H:%M:%S", "%Y-%m-%dT%H:%M:%S", "%Y-%m-%d %H:%M"):
        try:
            return datetime.strptime(s, fmt)
        except ValueError:
            pass
    try:
        d = datetime.fromisoformat(s.replace("Z", "+00:00"))
    except ValueError:
        return None
    if d.tzinfo is not None:
        d = d.astimezone(app_tz()).replace(tzinfo=None)
    return d
