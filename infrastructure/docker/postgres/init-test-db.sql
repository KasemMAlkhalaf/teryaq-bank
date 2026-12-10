-- Runs once, when the Postgres volume is first created: a separate database
-- for the automated tests, so `php artisan test` never touches dev data.
CREATE DATABASE teryaq_bank_test OWNER teryaq_bank;
