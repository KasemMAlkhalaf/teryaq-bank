import json

from django.core.management.base import BaseCommand

from bank.ledger import verify


class Command(BaseCommand):
    help = "Re-derive the books from the journal and compare (daily at 02:30). Exit 1 on any mismatch."

    def handle(self, *args, **opts):
        report = verify()
        self.stdout.write(json.dumps(report, ensure_ascii=False, indent=2))
        if report["ok"]:
            self.stdout.write(f"Ledger OK: {report['accounts']} accounts, {report['entries']} entries.")
            return
        self.stderr.write("Ledger check FAILED. Investigate before any further posting.")
        raise SystemExit(1)
