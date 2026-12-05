-- Deterministic test data of the shop database (Dokploy shop-db):
-- customers 25, products 40, orders 120. Checked after an import.
CREATE TABLE customers (id serial PRIMARY KEY, email text NOT NULL UNIQUE, name text NOT NULL, created_at timestamptz NOT NULL DEFAULT '2026-01-01T00:00:00Z');
CREATE TABLE products (id serial PRIMARY KEY, sku text NOT NULL UNIQUE, title text NOT NULL, price_cents integer NOT NULL);
CREATE TABLE orders (id serial PRIMARY KEY, customer_id integer NOT NULL REFERENCES customers(id), product_id integer NOT NULL REFERENCES products(id), quantity integer NOT NULL, placed_at timestamptz NOT NULL);
INSERT INTO customers (email, name) SELECT 'customer' || i || '@shop.example', 'Customer ' || i FROM generate_series(1, 25) AS i;
INSERT INTO products (sku, title, price_cents) SELECT 'SKU-' || lpad(i::text, 4, '0'), 'Product ' || i, 500 + i * 125 FROM generate_series(1, 40) AS i;
INSERT INTO orders (customer_id, product_id, quantity, placed_at) SELECT 1 + (i % 25), 1 + (i % 40), 1 + (i % 3), '2026-06-01T00:00:00Z'::timestamptz + i * interval '1 hour' FROM generate_series(1, 120) AS i;
