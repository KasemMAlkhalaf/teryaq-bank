"""The whole schema, as the Laravel migrations left it (triggers and CHECKs included).

On the live database, which already has it: `manage.py migrate bank 0001 --fake`.
"""
from pathlib import Path

from django.db import migrations

SQL = (Path(__file__).resolve().parent.parent / "sql" / "schema.sql").read_text(encoding="utf-8")


class Migration(migrations.Migration):
    initial = True
    dependencies = []
    operations = [migrations.RunSQL(SQL, reverse_sql=migrations.RunSQL.noop)]
