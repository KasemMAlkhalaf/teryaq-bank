from django.conf import settings
from django.core.management.base import BaseCommand

from bank import seed


class Command(BaseCommand):
    help = "Roles, permissions and system accounts; fictional demo data outside production (db:seed)."

    def add_arguments(self, parser):
        parser.add_argument("--essentials", action="store_true", help="Only what every environment needs.")
        parser.add_argument("--demo", action="store_true", help="Demo data even in production (the public demo; db:seed --class=DemoBankSeeder).")

    def handle(self, *args, **opts):
        seed.essentials()
        if opts["demo"] or (not opts["essentials"] and settings.APP_ENV != "production"):
            seed.demo()
        self.stdout.write("seeded")
