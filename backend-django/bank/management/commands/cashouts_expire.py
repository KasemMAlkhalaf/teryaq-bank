from django.core.management.base import BaseCommand

from bank.agents import expire_overdue


class Command(BaseCommand):
    help = "Release cash withdrawals whose code expired (every minute)."

    def handle(self, *args, **opts):
        self.stdout.write(f"Released: {expire_overdue()}")
