-- Deterministic test data of Portainer's standalone Postgres container (ledger-db, user ledger):
-- accounts 10, entries 80.
CREATE TABLE accounts (id serial PRIMARY KEY, name text NOT NULL UNIQUE);
CREATE TABLE entries (id serial PRIMARY KEY, account_id integer NOT NULL REFERENCES accounts(id), amount_cents integer NOT NULL, booked_on date NOT NULL);
INSERT INTO accounts (name) SELECT 'account-' || i FROM generate_series(1, 10) AS i;
INSERT INTO entries (account_id, amount_cents, booked_on) SELECT 1 + (i % 10), i * 125, '2026-01-01'::date + i FROM generate_series(1, 80) AS i;
