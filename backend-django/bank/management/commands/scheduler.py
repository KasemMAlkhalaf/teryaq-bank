"""The worker container's loop (was `php artisan schedule:work`)."""
import logging
import time
from datetime import datetime

from django.core.management import call_command
from django.core.management.base import BaseCommand
from django.db import close_old_connections

from bank.shared.clock import now

log = logging.getLogger("bank")


class Command(BaseCommand):
    help = "Run the scheduled jobs forever: expiries and webhooks every minute, bills every 5, ledger check at 02:30."

    def handle(self, *args, **opts):
        last = None
        while True:
            t = now().replace(second=0)
            if t != last:
                last = t
                jobs = ["cashouts_expire", "payments_expire", "webhooks_deliver"]
                if t.minute % 5 == 0:
                    jobs.append("bills_reconcile")
                if t.hour == 2 and t.minute == 30:
                    jobs.append("ledger_verify")
                for job in jobs:
                    try:
                        close_old_connections()
                        call_command(job)
                    except SystemExit:
                        log.error("%s reported a problem", job)
                    except Exception:  # noqa: BLE001 - one failing job never stops the others
                        log.exception("%s failed", job)
            time.sleep(5)
