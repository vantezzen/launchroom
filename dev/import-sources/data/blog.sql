-- Deterministic test data of the blog database (second database on Dokploy shop-db, role blog):
-- posts 12, comments 48.
CREATE TABLE posts (id serial PRIMARY KEY, slug text NOT NULL UNIQUE, title text NOT NULL, body text NOT NULL, published_at timestamptz NOT NULL);
CREATE TABLE comments (id serial PRIMARY KEY, post_id integer NOT NULL REFERENCES posts(id), author text NOT NULL, body text NOT NULL);
INSERT INTO posts (slug, title, body, published_at) SELECT 'post-' || i, 'Post ' || i, repeat('Lorem ipsum ', 20), '2026-03-01T00:00:00Z'::timestamptz + i * interval '1 week' FROM generate_series(1, 12) AS i;
INSERT INTO comments (post_id, author, body) SELECT 1 + (i % 12), 'reader' || i, 'Comment ' || i FROM generate_series(1, 48) AS i;
