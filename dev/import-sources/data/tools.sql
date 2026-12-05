-- Deterministic test data of the tools database (Dokploy tools-stack, compose service db):
-- checks 6, events 30.
CREATE TABLE checks (id serial PRIMARY KEY, name text NOT NULL, url text NOT NULL);
CREATE TABLE events (id serial PRIMARY KEY, check_id integer NOT NULL REFERENCES checks(id), status text NOT NULL, at timestamptz NOT NULL);
INSERT INTO checks (name, url) SELECT 'check-' || i, 'https://service' || i || '.example.com/health' FROM generate_series(1, 6) AS i;
INSERT INTO events (check_id, status, at) SELECT 1 + (i % 6), CASE WHEN i % 7 = 0 THEN 'down' ELSE 'up' END, '2026-11-01T00:00:00Z'::timestamptz + i * interval '5 minutes' FROM generate_series(1, 30) AS i;
