-- Deterministic test data of the analytics database (Coolify service analytics, compose service postgres):
-- pageviews 200.
CREATE TABLE pageviews (id serial PRIMARY KEY, path text NOT NULL, viewed_at timestamptz NOT NULL);
INSERT INTO pageviews (path, viewed_at) SELECT '/page/' || (i % 10), '2026-11-01T00:00:00Z'::timestamptz + i * interval '1 minute' FROM generate_series(1, 200) AS i;
