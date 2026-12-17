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

use MongoDB\BSON\Binary;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Client;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;

/**
 * Session handler using the MongoDB driver extension.
 *
 * @author Markus Bachmann <markus.bachmann@bachi.biz>
 * @author Jérôme Tamarelle <jerome@tamarelle.net>
 *
 * @see https://php.net/mongodb
 */
class MongoDbSessionHandler extends AbstractSessionHandler implements ClearableSessionHandlerInterface
{
    private Manager $manager;
    private string $namespace;
    private array $options;
    private int|\Closure|null $ttl;

    /**
     * Constructor.
     *
     * List of available options:
     *  * database: The name of the database [required]
     *  * collection: The name of the collection [required]
     *  * id_field: The field name for storing the session id [default: _id]
     *  * data_field: The field name for storing the session data [default: data]
     *  * time_field: The field name for storing the timestamp [default: time]
     *  * expiry_field: The field name for storing the expiry-timestamp [default: expires_at]
     *  * ttl: The time to live in seconds.
     *
     * It is strongly recommended to put an index on the `expiry_field` for
     * garbage-collection. Alternatively it's possible to automatically expire
     * the sessions in the database as described below:
     *
     * A TTL collections can be used on MongoDB 2.2+ to cleanup expired sessions
     * automatically. Such an index can for example look like this:
     *
     *     db.<session-collection>.createIndex(
     *         { "<expiry-field>": 1 },
     *         { "expireAfterSeconds": 0 }
     *     )
     *
     * More details on: https://docs.mongodb.org/manual/tutorial/expire-data/
     *
     * If you use such an index, you can drop `gc_probability` to 0 since
     * no garbage-collection is required.
     *
     * @throws \InvalidArgumentException When "database" or "collection" not provided
     */
    public function __construct(Client|Manager $mongo, array $options)
    {
        if (\extension_loaded('symfony_rust')) {
            static $mergeMode;
            $state = [&$options];
            $modes = [&$mergeMode];
            $calls = [
                'invalid' => static fn () => throw new \InvalidArgumentException('You must provide the "database" and "collection" option for MongoDBSessionHandler.'),
                'client' => static function () use (&$mongo) { return $mongo instanceof Client; },
                'resolve' => static function () use (&$mongo) { $mongo = $mongo->getManager(); },
                'manager' => function () use (&$mongo) { $this->manager = $mongo; },
                'namespace' => function () use (&$options) { $this->namespace = $options['database'].'.'.$options['collection']; },
                'options' => function (array $defaults) use (&$options) { $this->options = ('array_merge')($defaults, $options); },
                'merge' => function () use (&$options) {
                    $this->options = array_merge([
                        'id_field' => '_id',
                        'data_field' => 'data',
                        'time_field' => 'time',
                        'expiry_field' => 'expires_at',
                    ], $options);
                },
                'ttl' => function () { $this->ttl = $this->options['ttl'] ?? null; },
            ];
            try {
                symfony_rust_mongodb_construct([&$calls, &$state, &$modes]);
            } finally {
                $calls = [];
                $state = [];
                $modes = [];
                try {
                    unset($mongo);
                } finally {
                    unset($options);
                }
            }

            return;
        }

        if (!isset($options['database']) || !isset($options['collection'])) {
            throw new \InvalidArgumentException('You must provide the "database" and "collection" option for MongoDBSessionHandler.');
        }

        if ($mongo instanceof Client) {
            $mongo = $mongo->getManager();
        }

        $this->manager = $mongo;
        $this->namespace = $options['database'].'.'.$options['collection'];

        $this->options = array_merge([
            'id_field' => '_id',
            'data_field' => 'data',
            'time_field' => 'time',
            'expiry_field' => 'expires_at',
        ], $options);
        $this->ttl = $this->options['ttl'] ?? null;
    }

    public function close(): bool
    {
        return true;
    }

    protected function doDestroy(#[\SensitiveParameter] string $sessionId): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $write = null;
            $documents = [
                'id' => function () use (&$sessionId) { return [$this->options['id_field'] => $sessionId]; },
            ];
            $operations = [
                'prepare' => static function () use (&$write) { $write = new BulkWrite(); },
                'delete' => static function () use (&$write, &$documents) { $write->delete(symfony_rust_mongodb_document(0, [&$documents]), symfony_rust_mongodb_document(9, [&$documents])); },
                'execute' => function () use (&$write) { $this->manager->executeBulkWrite($this->namespace, $write); },
            ];
            try {
                return symfony_rust_mongodb_execute(0, [&$operations]);
            } finally {
                $operations = [];
                $documents = [];
                try {
                    unset($sessionId);
                } finally {
                    unset($write);
                }
            }
        }

        $write = new BulkWrite();
        $write->delete(
            [$this->options['id_field'] => $sessionId],
            ['limit' => 1]
        );

        $this->manager->executeBulkWrite($this->namespace, $write);

        return true;
    }

    public function gc(int $maxlifetime): int|false
    {
        if (\extension_loaded('symfony_rust')) {
            $write = $result = null;
            $documents = [
                'bound' => fn (string $operator) => [$this->options['expiry_field'] => [$operator => $this->getUTCDateTime()]],
            ];
            $operations = [
                'prepare' => static function () use (&$write) { $write = new BulkWrite(); },
                'delete' => static function () use (&$write, &$documents) { $write->delete(symfony_rust_mongodb_document(1, [&$documents])); },
                'execute' => function () use (&$write, &$result) { $result = $this->manager->executeBulkWrite($this->namespace, $write); },
                'count' => static function () use (&$result) { return $result->getDeletedCount(); },
            ];
            try {
                return symfony_rust_mongodb_execute(1, [&$operations]);
            } finally {
                $operations = [];
                $documents = [];
                try {
                    unset($maxlifetime);
                } finally {
                    try {
                        unset($write);
                    } finally {
                        unset($result);
                    }
                }
            }
        }

        $write = new BulkWrite();
        $write->delete(
            [$this->options['expiry_field'] => ['$lt' => $this->getUTCDateTime()]],
        );
        $result = $this->manager->executeBulkWrite($this->namespace, $write);

        return $result->getDeletedCount() ?? false;
    }

    protected function doWrite(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $ttl = $expiry = $fields = $write = null;
            $documents = [
                'time' => fn () => [$this->options['time_field'] => $this->getUTCDateTime()],
                'expiry' => function () use (&$expiry) { return [$this->options['expiry_field'] => $expiry]; },
                'data' => function () use (&$data) { return [$this->options['data_field'] => new Binary($data, Binary::TYPE_GENERIC)]; },
                'id' => function () use (&$sessionId) { return [$this->options['id_field'] => $sessionId]; },
                'fields' => static function () use (&$fields) { return $fields; },
            ];
            $ttlCalls = [
                'closure' => fn () => $this->ttl instanceof \Closure,
                'invoke' => fn () => ($this->ttl)(),
                'current' => fn () => $this->ttl,
                'ini' => static fn () => \ini_get('session.gc_maxlifetime'),
            ];
            $operations = [
                'ttl' => static function () use (&$ttl, &$ttlCalls) { $ttl = symfony_rust_mongodb_ttl([&$ttlCalls]); },
                'expiry' => function () use (&$ttl, &$expiry) { $expiry = $this->getUTCDateTime($ttl); },
                'fields' => static function () use (&$fields, &$documents) { $fields = symfony_rust_mongodb_document(3, [&$documents]); },
                'prepare' => static function () use (&$write) { $write = new BulkWrite(); },
                'update' => static function () use (&$write, &$documents) { $write->update(symfony_rust_mongodb_document(0, [&$documents]), symfony_rust_mongodb_document(10, [&$documents]), symfony_rust_mongodb_document(7, [&$documents])); },
                'execute' => function () use (&$write) { $this->manager->executeBulkWrite($this->namespace, $write); },
            ];
            try {
                return symfony_rust_mongodb_execute(2, [&$operations]);
            } finally {
                $operations = [];
                $documents = [];
                $ttlCalls = [];
                try {
                    unset($sessionId);
                } finally {
                    try {
                        unset($data);
                    } finally {
                        try {
                            unset($ttl);
                        } finally {
                            try {
                                unset($expiry);
                            } finally {
                                try {
                                    unset($fields);
                                } finally {
                                    unset($write);
                                }
                            }
                        }
                    }
                }
            }
        }

        $ttl = ($this->ttl instanceof \Closure ? ($this->ttl)() : $this->ttl) ?? \ini_get('session.gc_maxlifetime');
        $expiry = $this->getUTCDateTime($ttl);

        $fields = [
            $this->options['time_field'] => $this->getUTCDateTime(),
            $this->options['expiry_field'] => $expiry,
            $this->options['data_field'] => new Binary($data, Binary::TYPE_GENERIC),
        ];

        $write = new BulkWrite();
        $write->update(
            [$this->options['id_field'] => $sessionId],
            ['$set' => $fields],
            ['upsert' => true]
        );

        $this->manager->executeBulkWrite($this->namespace, $write);

        return true;
    }

    public function updateTimestamp(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $ttl = $expiry = $write = null;
            $documents = [
                'id' => function () use (&$sessionId) { return [$this->options['id_field'] => $sessionId]; },
                'time' => fn () => [$this->options['time_field'] => $this->getUTCDateTime()],
                'expiry' => function () use (&$expiry) { return [$this->options['expiry_field'] => $expiry]; },
                'fields' => static function () use (&$documents) { return symfony_rust_mongodb_document(4, [&$documents]); },
            ];
            $ttlCalls = [
                'closure' => fn () => $this->ttl instanceof \Closure,
                'invoke' => fn () => ($this->ttl)(),
                'current' => fn () => $this->ttl,
                'ini' => static fn () => \ini_get('session.gc_maxlifetime'),
            ];
            $state = [&$data];
            $operations = [
                'ttl' => static function () use (&$ttl, &$ttlCalls) { $ttl = symfony_rust_mongodb_ttl([&$ttlCalls]); },
                'expiry' => function () use (&$ttl, &$expiry) { $expiry = $this->getUTCDateTime($ttl); },
                'prepare' => static function () use (&$write) { $write = new BulkWrite(); },
                'update' => static function () use (&$write, &$documents) { $write->update(symfony_rust_mongodb_document(0, [&$documents]), symfony_rust_mongodb_document(10, [&$documents]), symfony_rust_mongodb_document(8, [&$documents])); },
                'execute' => function () use (&$write) { $this->manager->executeBulkWrite($this->namespace, $write); },
            ];
            $calls = [
                'codec' => static fn () => \function_exists('igbinary_serialize'),
                'encoded' => static fn () => igbinary_serialize([]),
                'destroy' => function () use (&$sessionId) { return $this->destroy($sessionId); },
                'update' => static function () use (&$operations) { return symfony_rust_mongodb_execute(4, [&$operations]); },
            ];
            try {
                return symfony_rust_mongodb_timestamp([&$calls, &$state]);
            } finally {
                $operations = [];
                $documents = [];
                $ttlCalls = [];
                $calls = [];
                $state = [];
                try {
                    unset($sessionId);
                } finally {
                    try {
                        unset($data);
                    } finally {
                        try {
                            unset($ttl);
                        } finally {
                            try {
                                unset($expiry);
                            } finally {
                                unset($write);
                            }
                        }
                    }
                }
            }
        }

        // PHP 8.6 calls updateTimestamp() instead of write() for a session that is still empty
        if ('' === $data || (\function_exists('igbinary_serialize') && igbinary_serialize([]) === $data)) {
            return $this->destroy($sessionId);
        }

        $ttl = ($this->ttl instanceof \Closure ? ($this->ttl)() : $this->ttl) ?? \ini_get('session.gc_maxlifetime');
        $expiry = $this->getUTCDateTime($ttl);

        $write = new BulkWrite();
        $write->update(
            [$this->options['id_field'] => $sessionId],
            ['$set' => [
                $this->options['time_field'] => $this->getUTCDateTime(),
                $this->options['expiry_field'] => $expiry,
            ]],
            ['multi' => false],
        );

        $this->manager->executeBulkWrite($this->namespace, $write);

        return true;
    }

    protected function doRead(#[\SensitiveParameter] string $sessionId): string
    {
        if (\extension_loaded('symfony_rust')) {
            $cursor = $document = null;
            $state = [&$cursor, &$document];
            $documents = [
                'id' => function () use (&$sessionId) { return [$this->options['id_field'] => $sessionId]; },
                'bound' => fn (string $operator) => [$this->options['expiry_field'] => [$operator => $this->getUTCDateTime()]],
                'projection' => fn () => [$this->options['data_field'] => true],
            ];
            $calls = [
                'query' => function () use (&$cursor, &$documents) { $cursor = $this->manager->executeQuery($this->namespace, new Query(symfony_rust_mongodb_document(2, [&$documents]), symfony_rust_mongodb_document(6, [&$documents]))); },
                'data' => function () use (&$document) { return (string) $document->{$this->options['data_field']} ?? ''; },
            ];
            try {
                return symfony_rust_mongodb_read([&$calls, &$state]);
            } finally {
                $calls = [];
                $documents = [];
                $state = [];
                try {
                    unset($sessionId);
                } finally {
                    try {
                        unset($cursor);
                    } finally {
                        unset($document);
                    }
                }
            }
        }

        $cursor = $this->manager->executeQuery($this->namespace, new Query([
            $this->options['id_field'] => $sessionId,
            $this->options['expiry_field'] => ['$gte' => $this->getUTCDateTime()],
        ], [
            'projection' => [
                '_id' => false,
                $this->options['data_field'] => true,
            ],
            'limit' => 1,
        ]));

        foreach ($cursor as $document) {
            return (string) $document->{$this->options['data_field']} ?? '';
        }

        // Not found
        return '';
    }

    public function clear(): void
    {
        if (\extension_loaded('symfony_rust')) {
            $write = null;
            $documents = [
            ];
            $operations = [
                'prepare' => static function () use (&$write) { $write = new BulkWrite(); },
                'delete' => static function () use (&$write, &$documents) { $write->delete(symfony_rust_mongodb_document(11, [&$documents])); },
                'execute' => function () use (&$write) { $this->manager->executeBulkWrite($this->namespace, $write); },
            ];
            try {
                symfony_rust_mongodb_execute(3, [&$operations]);
            } finally {
                $operations = [];
                $documents = [];
                unset($write);
            }

            return;
        }

        $write = new BulkWrite();
        $write->delete([]);
        $this->manager->executeBulkWrite($this->namespace, $write);
    }

    private function getUTCDateTime(int $additionalSeconds = 0): UTCDateTime
    {
        if (\extension_loaded('symfony_rust')) {
            static $clockMode;
            $modes = [&$clockMode];
            $calls = [
                'clock' => static fn () => ('time')(),
                'expression' => static fn () => (time() + $additionalSeconds) * 1000,
            ];
            try {
                return new UTCDateTime(symfony_rust_mongodb_clock($additionalSeconds, [&$calls, &$modes]));
            } finally {
                $calls = [];
                $modes = [];
            }
        }

        return new UTCDateTime((time() + $additionalSeconds) * 1000);
    }
}
