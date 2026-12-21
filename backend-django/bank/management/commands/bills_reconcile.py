from django.core.management.base import BaseCommand

from bank.bills import reconcile


class Command(BaseCommand):
    help = "Ask billers about payments still processing (every 5 minutes)."

    def handle(self, *args, **opts):
        r = reconcile()
        self.stdout.write(f"Paid: {r['paid']}, refunded: {r['refunded']}, still unknown: {r['unknown']}")
