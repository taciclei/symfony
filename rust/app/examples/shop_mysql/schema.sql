-- The database of the shop in MariaDB, for the Rust program and for the PHP application:
-- mariadb shop < schema.sql
CREATE TABLE products (
    id BIGINT NOT NULL PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    amount BIGINT NOT NULL,
    currency CHAR(3) NOT NULL,
    created_at DATETIME NOT NULL,
    active BOOLEAN NOT NULL,
    KEY products_name (name),
    KEY products_amount (amount)
) ENGINE = InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;
CREATE TABLE tags (
    product_id BIGINT NOT NULL REFERENCES products (id),
    position INT NOT NULL,
    name VARCHAR(50) NOT NULL,
    PRIMARY KEY (product_id, position)
) ENGINE = InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;
CREATE TABLE orders (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(320) NOT NULL,
    note VARCHAR(200)
) ENGINE = InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;
CREATE TABLE order_lines (
    order_id BIGINT NOT NULL REFERENCES orders (id),
    position INT NOT NULL,
    sku VARCHAR(20) NOT NULL,
    quantity BIGINT NOT NULL,
    PRIMARY KEY (order_id, position)
) ENGINE = InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;
INSERT INTO products
WITH RECURSIVE numbers (id) AS (SELECT 1 UNION ALL SELECT id + 1 FROM numbers WHERE id < 1000)
SELECT id, concat('Produit ', id), id * 100, 'EUR', '2026-01-01 00:00:00', TRUE FROM numbers;
INSERT INTO tags SELECT id, 0, 'neuf' FROM products;
INSERT INTO tags SELECT id, 1, 'promo' FROM products;
ANALYZE TABLE products, tags;
