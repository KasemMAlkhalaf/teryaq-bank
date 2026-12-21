from django.core.management.base import BaseCommand

from bank.webhooks import deliver_due


class Command(BaseCommand):
    help = "Retry merchant webhooks that are due (every minute)."

    def handle(self, *args, **opts):
        self.stdout.write(f"Attempted: {deliver_due()}")
