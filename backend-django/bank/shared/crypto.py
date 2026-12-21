"""Laravel-compatible secrets, so rows written by the Laravel version stay valid.

- hmac(): hash_hmac('sha256', value, config('app.key')) - keyed with the APP_KEY string itself.
- encrypt()/decrypt(): Laravel's Crypt::encryptString (AES-256-CBC, HMAC-SHA256), the
  format of the `encrypted` casts (cash-out codes, ID numbers, webhook secrets).
- Passwords and PINs: bcrypt, readable as Laravel's $2y$ hashes.
- API tokens: Sanctum's "id|secret" format, stored as sha256(secret).
"""
import base64
import hashlib
import hmac as _hmac
import json
import os
import secrets
import string
import zlib

import bcrypt
from cryptography.hazmat.primitives import padding
from cryptography.hazmat.primitives.ciphers import Cipher, algorithms, modes
from django.conf import settings


def _key_bytes():
    key = settings.APP_KEY
    return base64.b64decode(key[7:]) if key.startswith("base64:") else key.encode()


def hmac(value):
    return _hmac.new(settings.APP_KEY.encode(), str(value).encode(), hashlib.sha256).hexdigest()


def hmac_with(secret, value):
    return _hmac.new(str(secret).encode(), str(value).encode(), hashlib.sha256).hexdigest()


def equals(a, b):
    return _hmac.compare_digest(str(a or ""), str(b or ""))


def encrypt(plain):
    key = _key_bytes()
    iv = os.urandom(16)
    padder = padding.PKCS7(128).padder()
    data = padder.update(str(plain).encode()) + padder.finalize()
    enc = Cipher(algorithms.AES(key), modes.CBC(iv)).encryptor()
    value = base64.b64encode(enc.update(data) + enc.finalize()).decode()
    iv_b64 = base64.b64encode(iv).decode()
    mac = _hmac.new(key, (iv_b64 + value).encode(), hashlib.sha256).hexdigest()
    payload = json.dumps({"iv": iv_b64, "value": value, "mac": mac, "tag": ""}, separators=(",", ":"))
    return base64.b64encode(payload.encode()).decode()


def decrypt(payload):
    if payload is None:
        return None
    key = _key_bytes()
    data = json.loads(base64.b64decode(payload))
    mac = _hmac.new(key, (data["iv"] + data["value"]).encode(), hashlib.sha256).hexdigest()
    if not _hmac.compare_digest(mac, data["mac"]):
        raise ValueError("The MAC is invalid.")
    dec = Cipher(algorithms.AES(key), modes.CBC(base64.b64decode(data["iv"]))).decryptor()
    raw = dec.update(base64.b64decode(data["value"])) + dec.finalize()
    unpadder = padding.PKCS7(128).unpadder()
    return (unpadder.update(raw) + unpadder.finalize()).decode()


def hash_password(plain):
    rounds = int(os.environ.get("BCRYPT_ROUNDS", "4" if settings.TESTING else "12"))
    return bcrypt.hashpw(str(plain).encode()[:72], bcrypt.gensalt(rounds)).decode().replace("$2b$", "$2y$", 1)


def check_password(plain, hashed):
    if not hashed:
        return False
    h = hashed.replace("$2y$", "$2b$", 1).encode()
    try:
        return bcrypt.checkpw(str(plain).encode()[:72], h)
    except ValueError:
        return False


_ALNUM = string.ascii_letters + string.digits


def random_string(length):
    return "".join(secrets.choice(_ALNUM) for _ in range(length))


def new_token_secret():
    """Sanctum 4: 40 random characters plus their crc32b checksum."""
    body = random_string(40)
    return body + format(zlib.crc32(body.encode()) & 0xFFFFFFFF, "08x")


def sha256(value):
    return hashlib.sha256(str(value).encode()).hexdigest()
