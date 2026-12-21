"""Fixed-window rate limits in the cache, named like Laravel's limiters (auth, money, pin...)."""
import hashlib
import time

from django.core.cache import cache

from .errors import TooManyRequests


def hit(key, max_attempts, decay_seconds=60):
    """Count one attempt; raise TooManyRequests when the window is full."""
    window = int(time.time() // decay_seconds)
    k = "rl:" + hashlib.sha1(key.encode()).hexdigest() + f":{window}"
    added = cache.add(k, 0, decay_seconds + 5)
    try:
        n = cache.incr(k)
    except ValueError:
        cache.set(k, 1, decay_seconds + 5)
        n = 1
    if n > max_attempts:
        retry = decay_seconds - int(time.time() % decay_seconds)
        raise TooManyRequests(max(1, retry))
    return added


def clear():
    cache.clear()
