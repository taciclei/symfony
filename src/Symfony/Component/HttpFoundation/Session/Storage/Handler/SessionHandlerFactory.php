<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage\Handler;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Tools\DsnParser;
use Relay\Relay;
use Symfony\Component\Cache\Adapter\AbstractAdapter;

/**
 * @author Nicolas Grekas <p@tchwork.com>
 */
class SessionHandlerFactory
{
    public static function createHandler(#[\SensitiveParameter] object|string $connection, #[\SensitiveParameter] array $options = []): AbstractSessionHandler
    {
        if (\extension_loaded('symfony_rust')) {
            static $native = [null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null];
            $query = $savePath = $handlerClass = $params = $config = null;
            $state = [&$connection, &$options, &$query, &$savePath, &$handlerClass, &$params, &$config];
            $modes = [&$native[0], &$native[1], &$native[2], &$native[3], &$native[4], &$native[5], &$native[6], &$native[7], &$native[8], &$native[9], &$native[10], &$native[11], &$native[12], &$native[13], &$native[14], &$native[15], &$native[16], &$native[17], &$native[18]];
            $calls = [
                'url' => static function () use (&$query, &$connection) { $query = parse_url($connection); },
                'query' => static function () use (&$query) { parse_str($query['query'] ?? '', $query); },
                'ttl_closure' => static function () use (&$options) { return ($options['ttl'] ?? null) instanceof \Closure; },
                'ttl' => static function () use (&$query, &$options) { $query['ttl'] = $options['ttl']; },
                'merge' => static function () use (&$query, &$options) { $options = ($query ?: []) + $options; },
                'redis' => static function () use (&$connection) { return $connection instanceof \Redis; },
                'relay' => static function () use (&$connection) { return $connection instanceof Relay; },
                'redis_array' => static function () use (&$connection) { return $connection instanceof \RedisArray; },
                'redis_cluster' => static function () use (&$connection) { return $connection instanceof \RedisCluster; },
                'predis' => static function () use (&$connection) { return $connection instanceof \Predis\ClientInterface; },
                'memcached' => static function () use (&$connection) { return $connection instanceof \Memcached; },
                'pdo' => static function () use (&$connection) { return $connection instanceof \PDO; },
                'redis_object' => static function () use (&$connection) { return new RedisSessionHandler($connection); },
                'memcached_object' => static function () use (&$connection) { return new MemcachedSessionHandler($connection); },
                'pdo_object' => static function () use (&$connection) { return new PdoSessionHandler($connection); },
                'object_error' => static function () use (&$connection) { throw new \InvalidArgumentException(\sprintf('Unsupported Connection: "%s".', get_debug_type($connection))); },
                'prefix_0' => static function () use (&$connection) { return str_starts_with($connection, 'file://'); },
                'prefix_0_global' => static function () use (&$connection) { return ('str_starts_with')($connection, 'file://'); },
                'prefix_1' => static function () use (&$connection) { return str_starts_with($connection, 'redis:'); },
                'prefix_1_global' => static function () use (&$connection) { return ('str_starts_with')($connection, 'redis:'); },
                'prefix_2' => static function () use (&$connection) { return str_starts_with($connection, 'rediss:'); },
                'prefix_2_global' => static function () use (&$connection) { return ('str_starts_with')($connection, 'rediss:'); },
                'prefix_3' => static function () use (&$connection) { return str_starts_with($connection, 'valkey:'); },
                'prefix_3_global' => static function () use (&$connection) { return ('str_starts_with')($connection, 'valkey:'); },
                'prefix_4' => static function () use (&$connection) { return str_starts_with($connection, 'valkeys:'); },
                'prefix_4_global' => static function () use (&$connection) { return ('str_starts_with')($connection, 'valkeys:'); },
                'prefix_5' => static function () use (&$connection) { return str_starts_with($connection, 'memcached:'); },
                'prefix_5_global' => static function () use (&$connection) { return ('str_starts_with')($connection, 'memcached:'); },
                'prefix_6' => static function () use (&$connection) { return str_starts_with($connection, 'memcached:'); },
                'prefix_6_global' => static function () use (&$connection) { return ('str_starts_with')($connection, 'memcached:'); },
                'prefix_7' => static function () use (&$connection) { return str_starts_with($connection, 'pdo_oci://'); },
                'prefix_7_global' => static function () use (&$connection) { return ('str_starts_with')($connection, 'pdo_oci://'); },
                'prefix_8' => static function () use (&$connection) { return str_starts_with($connection, 'mssql://'); },
                'prefix_8_global' => static function () use (&$connection) { return ('str_starts_with')($connection, 'mssql://'); },
                'prefix_9' => static function () use (&$connection) { return str_starts_with($connection, 'mysql://'); },
                'prefix_9_global' => static function () use (&$connection) { return ('str_starts_with')($connection, 'mysql://'); },
                'prefix_10' => static function () use (&$connection) { return str_starts_with($connection, 'mysql2://'); },
                'prefix_10_global' => static function () use (&$connection) { return ('str_starts_with')($connection, 'mysql2://'); },
                'prefix_11' => static function () use (&$connection) { return str_starts_with($connection, 'pgsql://'); },
                'prefix_11_global' => static function () use (&$connection) { return ('str_starts_with')($connection, 'pgsql://'); },
                'prefix_12' => static function () use (&$connection) { return str_starts_with($connection, 'postgres://'); },
                'prefix_12_global' => static function () use (&$connection) { return ('str_starts_with')($connection, 'postgres://'); },
                'prefix_13' => static function () use (&$connection) { return str_starts_with($connection, 'postgresql://'); },
                'prefix_13_global' => static function () use (&$connection) { return ('str_starts_with')($connection, 'postgresql://'); },
                'prefix_14' => static function () use (&$connection) { return str_starts_with($connection, 'sqlsrv://'); },
                'prefix_14_global' => static function () use (&$connection) { return ('str_starts_with')($connection, 'sqlsrv://'); },
                'prefix_15' => static function () use (&$connection) { return str_starts_with($connection, 'sqlite://'); },
                'prefix_15_global' => static function () use (&$connection) { return ('str_starts_with')($connection, 'sqlite://'); },
                'prefix_16' => static function () use (&$connection) { return str_starts_with($connection, 'sqlite3://'); },
                'prefix_16_global' => static function () use (&$connection) { return ('str_starts_with')($connection, 'sqlite3://'); },
                'slice' => static function () use (&$savePath, &$connection) { $savePath = substr($connection, 7); },
                'slice_global' => static function () use (&$savePath, &$connection) { $savePath = ('substr')($connection, 7); },
                'file_default' => static fn () => new StrictSessionHandler(new NativeFileSessionHandler(null)),
                'file_path' => static function () use (&$savePath) { return new StrictSessionHandler(new NativeFileSessionHandler($savePath)); },
                'cache_available' => static fn () => class_exists(AbstractAdapter::class),
                'cache_error' => static fn () => throw new \InvalidArgumentException('Unsupported Redis or Memcached DSN. Try running "composer require symfony/cache".'),
                'redis_class' => static function () use (&$handlerClass) { $handlerClass = RedisSessionHandler::class; },
                'memcached_class' => static function () use (&$handlerClass) { $handlerClass = MemcachedSessionHandler::class; },
                'strip_prefix' => static function () use (&$connection) { $connection = preg_replace('/([?&])prefix=[^&]*+&?/', '\1', $connection); },
                'cache_connection' => static function () use (&$connection) { $connection = AbstractAdapter::createConnection($connection, ['lazy' => true]); },
                'options' => static function () use (&$options) { return $options; },
                'filter' => static function () use (&$options) { return array_intersect_key($options, ['prefix' => 1, 'ttl' => 1]); },
                'filter_global' => static function () use (&$options) { return ('array_intersect_key')($options, ['prefix' => 1, 'ttl' => 1]); },
                'cache_construct' => static function () use (&$connection, &$handlerClass, &$calls, &$modes) { return new $handlerClass($connection, symfony_rust_handler_factory_filter([&$calls, &$modes])); },
                'dbal_available' => static fn () => class_exists(DriverManager::class),
                'dbal_error' => static fn () => throw new \InvalidArgumentException('Unsupported PDO OCI DSN. Try running "composer require doctrine/dbal".'),
                'oci' => static function () use (&$connection, &$params, &$config) {
                    $connection[3] = '-';
                    $params = (new DsnParser())->parse($connection);
                    $config = new Configuration();
                    $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
                    $connection = DriverManager::getConnection($params, $config)->getNativeConnection();
                },
                'pdo_construct' => static function () use (&$connection, &$options) { return new PdoSessionHandler($connection, $options); },
                'unsupported' => static fn () => throw new \InvalidArgumentException('No session handler supports the given DSN.'),
            ];
            try {
                return symfony_rust_handler_factory_create([&$calls, &$state, &$modes]);
            } finally {
                $calls = [];
                $state = [];
                $modes = [];
                try {
                    unset($connection);
                } finally {
                    try {
                        unset($options);
                    } finally {
                        try {
                            unset($query);
                        } finally {
                            try {
                                unset($savePath);
                            } finally {
                                try {
                                    unset($handlerClass);
                                } finally {
                                    try {
                                        unset($params);
                                    } finally {
                                        unset($config);
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        if ($query = \is_string($connection) ? parse_url($connection) : false) {
            parse_str($query['query'] ?? '', $query);

            if (($options['ttl'] ?? null) instanceof \Closure) {
                $query['ttl'] = $options['ttl'];
            }
        }
        $options = ($query ?: []) + $options;

        switch (true) {
            case $connection instanceof \Redis:
            case $connection instanceof Relay:
            case $connection instanceof \RedisArray:
            case $connection instanceof \RedisCluster:
            case $connection instanceof \Predis\ClientInterface:
                return new RedisSessionHandler($connection);

            case $connection instanceof \Memcached:
                return new MemcachedSessionHandler($connection);

            case $connection instanceof \PDO:
                return new PdoSessionHandler($connection);

            case !\is_string($connection):
                throw new \InvalidArgumentException(\sprintf('Unsupported Connection: "%s".', get_debug_type($connection)));
            case str_starts_with($connection, 'file://'):
                $savePath = substr($connection, 7);

                return new StrictSessionHandler(new NativeFileSessionHandler('' === $savePath ? null : $savePath));

            case str_starts_with($connection, 'redis:'):
            case str_starts_with($connection, 'rediss:'):
            case str_starts_with($connection, 'valkey:'):
            case str_starts_with($connection, 'valkeys:'):
            case str_starts_with($connection, 'memcached:'):
                if (!class_exists(AbstractAdapter::class)) {
                    throw new \InvalidArgumentException('Unsupported Redis or Memcached DSN. Try running "composer require symfony/cache".');
                }
                $handlerClass = str_starts_with($connection, 'memcached:') ? MemcachedSessionHandler::class : RedisSessionHandler::class;
                $connection = preg_replace('/([?&])prefix=[^&]*+&?/', '\1', $connection);
                $connection = AbstractAdapter::createConnection($connection, ['lazy' => true]);

                return new $handlerClass($connection, array_intersect_key($options, ['prefix' => 1, 'ttl' => 1]));

            case str_starts_with($connection, 'pdo_oci://'):
                if (!class_exists(DriverManager::class)) {
                    throw new \InvalidArgumentException('Unsupported PDO OCI DSN. Try running "composer require doctrine/dbal".');
                }
                $connection[3] = '-';
                $params = (new DsnParser())->parse($connection);
                $config = new Configuration();
                $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());

                $connection = DriverManager::getConnection($params, $config)->getNativeConnection();
                // no break;

            case str_starts_with($connection, 'mssql://'):
            case str_starts_with($connection, 'mysql://'):
            case str_starts_with($connection, 'mysql2://'):
            case str_starts_with($connection, 'pgsql://'):
            case str_starts_with($connection, 'postgres://'):
            case str_starts_with($connection, 'postgresql://'):
            case str_starts_with($connection, 'sqlsrv://'):
            case str_starts_with($connection, 'sqlite://'):
            case str_starts_with($connection, 'sqlite3://'):
                return new PdoSessionHandler($connection, $options);
        }

        throw new \InvalidArgumentException('No session handler supports the given DSN.');
    }
}
