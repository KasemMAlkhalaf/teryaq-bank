-- Runs once, when the Postgres volume is first created: a separate database
-- for the automated tests, so the tests never touch dev data.
CREATE DATABASE teryaq_bank_test OWNER teryaq_bank;
