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
 * The same products and orders in MariaDB, with the SQL of examples/shop_mysql/store.rs.
 */
final class MysqlProducts extends Products
{
    private const PRODUCTS = "SELECT id, name, amount, currency, created_at, active, (SELECT group_concat(name ORDER BY position SEPARATOR ',') FROM tags WHERE product_id = products.id) FROM products ";
    protected const ONE = self::PRODUCTS.'WHERE id = :id';
    private const BY_NAME = self::PRODUCTS.'ORDER BY name, id LIMIT :limit OFFSET :offset';
    private const BY_PRICE = self::PRODUCTS.'ORDER BY amount, id LIMIT :limit OFFSET :offset';

    protected function rows(Filter $filter): \PDOStatement
    {
        // A float after the last integer, which is an error here.
        if (!\is_int($offset = ($filter->page - 1) * $filter->limit)) {
            throw new \OverflowException('There is no such page.');
        }

        return $this->run('price' === $filter->sort ? self::BY_PRICE : self::BY_NAME, ['limit' => $filter->limit, 'offset' => $offset]);
    }

    protected function connect(): \PDO
    {
        return new \PDO(getenv('SHOP_DATABASE'), getenv('SHOP_USER'), getenv('SHOP_PASSWORD'), [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            // The server prepares the statements, and the numbers stay numbers.
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
}
