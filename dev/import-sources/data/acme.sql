-- Deterministic test data of the acme databases (Coolify acme-db and acme-db-staging):
-- accounts 15, invoices 60, invoice_lines 180.
CREATE TABLE accounts (id serial PRIMARY KEY, email text NOT NULL UNIQUE, plan text NOT NULL);
CREATE TABLE invoices (id serial PRIMARY KEY, account_id integer NOT NULL REFERENCES accounts(id), total_cents integer NOT NULL, issued_on date NOT NULL);
CREATE TABLE invoice_lines (id serial PRIMARY KEY, invoice_id integer NOT NULL REFERENCES invoices(id), description text NOT NULL, amount_cents integer NOT NULL);
INSERT INTO accounts (email, plan) SELECT 'account' || i || '@acme.example', CASE WHEN i % 3 = 0 THEN 'pro' ELSE 'free' END FROM generate_series(1, 15) AS i;
INSERT INTO invoices (account_id, total_cents, issued_on) SELECT 1 + (i % 15), 1000 * i, DATE '2026-01-01' + i FROM generate_series(1, 60) AS i;
INSERT INTO invoice_lines (invoice_id, description, amount_cents) SELECT 1 + (i % 60), 'Line ' || i, 100 * i FROM generate_series(1, 180) AS i;
