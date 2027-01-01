<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Shop;

/**
 * The products and the orders in SQLite, for the Symfony application of the
 * measurements: the same SQL and settings as examples/shop_sqlite/store.rs.
 *
 * The connection and its prepared statements stay open between two requests, as
 * the service stays in a worker.
 */
class Products
{
    private const PRODUCTS = "SELECT id, name, amount, currency, created_at, active, (SELECT group_concat(name, ',' ORDER BY position) FROM tags WHERE product_id = products.id) FROM products ";
    protected const ONE = self::PRODUCTS.'WHERE id = :id';
    private const BY_NAME = self::PRODUCTS.'ORDER BY name, id LIMIT :limit OFFSET (:page - 1) * :limit';
    private const BY_PRICE = self::PRODUCTS.'ORDER BY amount, id LIMIT :limit OFFSET (:page - 1) * :limit';
    private const ORDER = 'INSERT INTO orders (email, note) VALUES (:email, :note)';
    private const LINE = 'INSERT INTO order_lines (order_id, position, sku, quantity) VALUES (:order, :position, :sku, :quantity)';

    private \PDO $connection;
    /** @var array<string, \PDOStatement> */
    private array $statements = [];
    private static ?\DateTimeZone $utc = null;

    public function get(int $id): ?Product
    {
        $rows = $this->run(static::ONE, ['id' => $id])->fetchAll(\PDO::FETCH_NUM);

        return $rows ? self::read($rows[0]) : null;
    }

    /** @return Product[] */
    public function page(Filter $filter): array
    {
        return array_map(self::read(...), $this->rows($filter)->fetchAll(\PDO::FETCH_NUM));
    }

    public function save(Order $order): int
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $this->run(self::ORDER, ['email' => $order->email, 'note' => $order->note]);
            $id = (int) $connection->lastInsertId();
            foreach (array_values($order->lines) as $position => $line) {
                $this->run(self::LINE, ['order' => $id, 'position' => $position, 'sku' => $line->sku, 'quantity' => $line->quantity]);
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->inTransaction() && $connection->rollBack();
            throw $e;
        }

        return $id;
    }

    protected function rows(Filter $filter): \PDOStatement
    {
        return $this->run('price' === $filter->sort ? self::BY_PRICE : self::BY_NAME, ['limit' => $filter->limit, 'page' => $filter->page]);
    }

    protected function connect(): \PDO
    {
        $connection = new \PDO('sqlite:'.getenv('SHOP_DATABASE'), options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $connection->exec('PRAGMA synchronous = NORMAL; PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000;');

        return $connection;
    }

    private function connection(): \PDO
    {
        return $this->connection ??= $this->connect();
    }

    protected function run(string $sql, array $parameters): \PDOStatement
    {
        $statement = $this->statements[$sql] ??= $this->connection()->prepare($sql);
        foreach ($parameters as $name => $value) {
            $statement->bindValue($name, $value, match (true) {
                \is_int($value) => \PDO::PARAM_INT,
                null === $value => \PDO::PARAM_NULL,
                default => \PDO::PARAM_STR,
            });
        }
        $statement->execute();

        return $statement;
    }

    private static function read(array $row): Product
    {
        [$id, $name, $amount, $currency, $createdAt, $active, $tags] = $row;

        return new Product($id, $name, new Money($amount, $currency), new \DateTimeImmutable($createdAt, self::$utc ??= new \DateTimeZone('UTC')), null === $tags ? [] : explode(',', $tags), (bool) $active);
    }
}
