from django.core.management.base import BaseCommand

from bank.merchants import expire_overdue


class Command(BaseCommand):
    help = "Close payment requests nobody paid in time (every minute)."

    def handle(self, *args, **opts):
        self.stdout.write(f"Expired: {expire_overdue()}")
