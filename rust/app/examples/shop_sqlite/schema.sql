-- The database of the shop, for the Rust program and for the PHP application.
PRAGMA journal_mode = WAL;
BEGIN;
CREATE TABLE products (
    id INTEGER PRIMARY KEY,
    name TEXT NOT NULL,
    amount INTEGER NOT NULL,
    currency TEXT NOT NULL,
    created_at TEXT NOT NULL,
    active INTEGER NOT NULL
) STRICT;
CREATE INDEX products_name ON products (name);
CREATE INDEX products_amount ON products (amount);
CREATE TABLE tags (
    product_id INTEGER NOT NULL REFERENCES products (id),
    position INTEGER NOT NULL,
    name TEXT NOT NULL,
    PRIMARY KEY (product_id, position)
) STRICT, WITHOUT ROWID;
CREATE TABLE orders (
    id INTEGER PRIMARY KEY,
    email TEXT NOT NULL,
    note TEXT
) STRICT;
CREATE TABLE order_lines (
    order_id INTEGER NOT NULL REFERENCES orders (id),
    position INTEGER NOT NULL,
    sku TEXT NOT NULL,
    quantity INTEGER NOT NULL,
    PRIMARY KEY (order_id, position)
) STRICT, WITHOUT ROWID;
INSERT INTO products
WITH RECURSIVE numbers (id) AS (SELECT 1 UNION ALL SELECT id + 1 FROM numbers WHERE id < 1000)
SELECT id, 'Produit ' || id, id * 100, 'EUR', '2026-01-01T00:00:00+00:00', 1 FROM numbers;
INSERT INTO tags SELECT id, 0, 'neuf' FROM products;
INSERT INTO tags SELECT id, 1, 'promo' FROM products;
COMMIT;
