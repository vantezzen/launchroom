-- Deterministic test data of the Portainer stack's database (stack "inventory", service db, user inventory):
-- warehouses 4, items 50.
CREATE TABLE warehouses (id serial PRIMARY KEY, name text NOT NULL UNIQUE);
CREATE TABLE items (id serial PRIMARY KEY, warehouse_id integer NOT NULL REFERENCES warehouses(id), sku text NOT NULL UNIQUE, quantity integer NOT NULL);
INSERT INTO warehouses (name) SELECT 'warehouse-' || i FROM generate_series(1, 4) AS i;
INSERT INTO items (warehouse_id, sku, quantity) SELECT 1 + (i % 4), 'SKU-' || lpad(i::text, 4, '0'), i * 3 FROM generate_series(1, 50) AS i;
