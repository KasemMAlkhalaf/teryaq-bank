# Teryaq Bank: Laravel → Django port

The user asked (2026-12-20) to move every Laravel backend to Django: bank first, then market, then maps (teryaq_api).
Rules for the port:
- Same API: paths under /api/v1, JSON shapes, error codes and Arabic messages, status codes. Clients (Flutter app,
  staff dashboard, market, taxi, kasho, gym) must not change.
- Same database: bank/sql/schema.sql is the live schema (pg_dump) minus Laravel's own tables. Models are
  managed=False. Live cutover = point Django at the existing DB and `migrate bank 0001 --fake`.
- Same secrets: APP_KEY keys the HMACs and Laravel-compatible encryption (shared/crypto.py); bcrypt $2y$ hashes and
  Sanctum "id|secret" tokens keep working, so nobody is signed out.
- Naive timestamps in APP_TIMEZONE (live: Asia/Damascus), whole seconds (shared/clock.py).
- The Laravel code stayed in ../backend until the Django tests passed; it now lives under the git tag `laravel-final`.

Layout: bank/<module>.py per Laravel module (services + views), bank/urls.py, bank/models.py, bank/shared/*.
Tests: bank/tests, run against a scratch Postgres on port 5440 (DB_PORT=5440 DB_USERNAME=postgres).
