"""Container start (was laravel-entrypoint.sh): migrate, and load demo data into an empty database.

A database the Laravel app made already has every table: its schema migration is marked
done (--fake) so the live data stays as it is.
"""
import os
import subprocess

from django.core.management import call_command
from django.core.management.base import BaseCommand
from django.db import connection
from django.db.migrations.recorder import MigrationRecorder


class Command(BaseCommand):
    help = "Migrate (adopting a Laravel-made database) and seed demo data into an empty one."

    def handle(self, *args, **opts):
        tables = connection.introspection.table_names()
        applied = MigrationRecorder(connection).applied_migrations() if "django_migrations" in tables else {}
        if "users" in tables and ("bank", "0001_schema") not in applied:
            self.stdout.write("Laravel-made database: adopting its schema as is.")
            call_command("migrate", "bank", "0001", fake=True, verbosity=0)
        call_command("migrate", interactive=False, verbosity=1)

        from bank.models import User
        seed_cmd = os.environ.get("DEMO_SEED_CMD", "")
        if not User.objects.exists() and seed_cmd:
            self.stdout.write(f"Empty database: loading the demo data ({seed_cmd})")
            if subprocess.call(seed_cmd, shell=True) != 0:
                self.stderr.write("Demo data failed; see the log above")
