-- Deterministic test data of the notes database (CapRover notes-db, user notes):
-- notebooks 6, notes 30, tags 8.
CREATE TABLE notebooks (id serial PRIMARY KEY, name text NOT NULL UNIQUE);
CREATE TABLE notes (id serial PRIMARY KEY, notebook_id integer NOT NULL REFERENCES notebooks(id), title text NOT NULL, body text NOT NULL, created_at timestamptz NOT NULL);
CREATE TABLE tags (id serial PRIMARY KEY, name text NOT NULL UNIQUE);
INSERT INTO notebooks (name) SELECT 'notebook-' || i FROM generate_series(1, 6) AS i;
INSERT INTO notes (notebook_id, title, body, created_at) SELECT 1 + (i % 6), 'Note ' || i, repeat('Remember ', 10), '2026-06-01T00:00:00Z'::timestamptz + i * interval '1 day' FROM generate_series(1, 30) AS i;
INSERT INTO tags (name) SELECT 'tag-' || i FROM generate_series(1, 8) AS i;
