"""SMS adapters. log: development only. array: tests keep the messages to read codes back."""
import logging
import re

from django.conf import settings

log = logging.getLogger("bank.sms")


class LogSms:
    delivers_to_phones = False

    def send(self, phone, message):
        if settings.APP_ENV == "production":
            raise RuntimeError("SMS_DRIVER=log cannot be used in production. Configure a real SMS provider.")
        log.info("[sms:log] رسالة لم تُرسل فعلياً (وضع التطوير) to=%s message=%s", phone, message)


class ArraySms:
    delivers_to_phones = False

    def __init__(self):
        self.messages = []

    def send(self, phone, message):
        self.messages.append({"to": phone, "message": message})

    def last_code_for(self, phone):
        for sms in reversed(self.messages):
            if sms["to"] == phone:
                m = re.search(r"\b(\d{6})\b", sms["message"])
                if m:
                    return m.group(1)
        return None


_sender = None


def sender():
    global _sender
    if _sender is None:
        driver = settings.SMS_DRIVER
        if driver == "log":
            _sender = LogSms()
        elif driver == "array":
            _sender = ArraySms()
        else:
            raise ValueError(f"Unknown SMS_DRIVER [{driver}].")
    return _sender
