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

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Name\Identifier;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

/**
 * Session handler using a PDO connection to read and write data.
 *
 * It works with MySQL, PostgreSQL, Oracle, SQL Server and SQLite and implements
 * different locking strategies to handle concurrent access to the same session.
 * Locking is necessary to prevent loss of data due to race conditions and to keep
 * the session data consistent between read() and write(). With locking, requests
 * for the same session will wait until the other one finished writing. For this
 * reason it's best practice to close a session as early as possible to improve
 * concurrency. PHPs internal files session handler also implements locking.
 *
 * Attention: Since SQLite does not support row level locks but locks the whole database,
 * it means only one session can be accessed at a time. Even different sessions would wait
 * for another to finish. So saving session in SQLite should only be considered for
 * development or prototypes.
 *
 * Session data is a binary string that can contain non-printable characters like the null byte.
 * For this reason it must be saved in a binary column in the database like BLOB in MySQL.
 * Saving it in a character column could corrupt the data. You can use createTable()
 * to initialize a correctly defined table.
 *
 * @see https://php.net/sessionhandlerinterface
 *
 * @author Fabien Potencier <fabien@symfony.com>
 * @author Michael Williams <michael.williams@funsational.com>
 * @author Tobias Schultze <http://tobion.de>
 */
class PdoSessionHandler extends AbstractSessionHandler implements ClearableSessionHandlerInterface
{
    /**
     * No locking is done. This means sessions are prone to loss of data due to
     * race conditions of concurrent requests to the same session. The last session
     * write will win in this case. It might be useful when you implement your own
     * logic to deal with this like an optimistic approach.
     */
    public const LOCK_NONE = 0;

    /**
     * Creates an application-level lock on a session. The disadvantage is that the
     * lock is not enforced by the database and thus other, unaware parts of the
     * application could still concurrently modify the session. The advantage is it
     * does not require a transaction.
     * This mode is not available for SQLite and not yet implemented for oci and sqlsrv.
     */
    public const LOCK_ADVISORY = 1;

    /**
     * Issues a real row lock. Since it uses a transaction between opening and
     * closing a session, you have to be careful when you use same database connection
     * that you also use for your application logic. This mode is the default because
     * it's the only reliable solution across DBMSs.
     */
    public const LOCK_TRANSACTIONAL = 2;

    private \PDO $pdo;

    /**
     * DSN string or null for session.save_path or false when lazy connection disabled.
     */
    private string|false|null $dsn = false;

    private string $driver;
    private string $table = 'sessions';
    private string $idCol = 'sess_id';
    private string $dataCol = 'sess_data';
    private string $lifetimeCol = 'sess_lifetime';
    private string $timeCol = 'sess_time';

    /**
     * Time to live in seconds.
     */
    private int|\Closure|null $ttl;

    /**
     * Username when lazy-connect.
     */
    private ?string $username = null;

    /**
     * Password when lazy-connect.
     */
    private ?string $password = null;

    /**
     * Connection options when lazy-connect.
     */
    private array $connectionOptions = [];

    /**
     * The strategy for locking, see constants.
     */
    private int $lockMode = self::LOCK_TRANSACTIONAL;

    /**
     * It's an array to support multiple reads before closing which is manual, non-standard usage.
     *
     * @var \PDOStatement[] An array of statements to release advisory locks
     */
    private array $unlockStatements = [];

    /**
     * True when the current session exists but expired according to session.gc_maxlifetime.
     */
    private bool $sessionExpired = false;

    /**
     * Whether a transaction is active.
     */
    private bool $inTransaction = false;

    /**
     * Whether gc() has been called.
     */
    private bool $gcCalled = false;

    /**
     * You can either pass an existing database connection as PDO instance or
     * pass a DSN string that will be used to lazy-connect to the database
     * when the session is actually used. Furthermore it's possible to pass null
     * which will then use the session.save_path ini setting as PDO DSN parameter.
     *
     * List of available options:
     *  * db_table: The name of the table [default: sessions]
     *  * db_id_col: The column where to store the session id [default: sess_id]
     *  * db_data_col: The column where to store the session data [default: sess_data]
     *  * db_lifetime_col: The column where to store the lifetime [default: sess_lifetime]
     *  * db_time_col: The column where to store the timestamp [default: sess_time]
     *  * db_username: The username when lazy-connect [default: '']
     *  * db_password: The password when lazy-connect [default: '']
     *  * db_connection_options: An array of driver-specific connection options [default: []]
     *  * lock_mode: The strategy for locking, see constants [default: LOCK_TRANSACTIONAL]
     *  * ttl: The time to live in seconds.
     *
     * @param \PDO|string|null $pdoOrDsn A \PDO instance or DSN string or URL string or null
     *
     * @throws \InvalidArgumentException When PDO error mode is not PDO::ERRMODE_EXCEPTION
     */
    public function __construct(#[\SensitiveParameter] \PDO|string|null $pdoOrDsn = null, #[\SensitiveParameter] array $options = [])
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            static $native = null;
            $state = [&$pdoOrDsn, &$options];
            $modes = [&$native];
            $calls = [
                'pdo' => static function () use (&$pdoOrDsn) { return $pdoOrDsn instanceof \PDO; },
                'mode' => static function () use (&$pdoOrDsn) { return $pdoOrDsn->getAttribute(\PDO::ATTR_ERRMODE); },
                'expected_mode' => static fn () => \PDO::ERRMODE_EXCEPTION,
                'mode_error' => static function () { throw new \InvalidArgumentException(\sprintf('"%s" requires PDO error mode attribute be set to throw Exceptions (i.e. $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION)).', __CLASS__)); },
                'publish_pdo' => function () use (&$pdoOrDsn) { $this->pdo = $pdoOrDsn; },
                'publish_driver' => function () { $this->driver = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME); },
                'contains' => static function () use (&$pdoOrDsn) { return str_contains($pdoOrDsn, '://'); },
                'url' => function () use (&$pdoOrDsn) { $this->dsn = $this->buildDsnFromUrl($pdoOrDsn); },
                'dsn' => function () use (&$pdoOrDsn) { $this->dsn = $pdoOrDsn; },
                'option' => function ($property, $key) use (&$options) { $this->$property = $options[$key]; },
                // Keep the read and write on the same typed property, including on
                // repeated construction and after a property has been unset.
                'default' => function (string $property): void {
                    match ($property) {
                        'table' => $this->table = $this->table,
                        'idCol' => $this->idCol = $this->idCol,
                        'dataCol' => $this->dataCol = $this->dataCol,
                        'lifetimeCol' => $this->lifetimeCol = $this->lifetimeCol,
                        'timeCol' => $this->timeCol = $this->timeCol,
                        'username' => $this->username = $this->username,
                        'password' => $this->password = $this->password,
                        'connectionOptions' => $this->connectionOptions = $this->connectionOptions,
                        'lockMode' => $this->lockMode = $this->lockMode,
                        default => throw new \LogicException(\sprintf('Unknown PDO session property "%s".', $property)),
                    };
                },
                'ttl_default' => function () { $this->ttl = null; },
            ];
            try {
                symfony_rust_pdo_connection_construct([&$calls, &$state, &$modes]);
            } finally {
                $calls = [];
                $state = [];
                $modes = [];
                try {
                    unset($pdoOrDsn);
                } finally {
                    unset($options);
                }
            }

            return;
        }

        if ($pdoOrDsn instanceof \PDO) {
            if (\PDO::ERRMODE_EXCEPTION !== $pdoOrDsn->getAttribute(\PDO::ATTR_ERRMODE)) {
                throw new \InvalidArgumentException(\sprintf('"%s" requires PDO error mode attribute be set to throw Exceptions (i.e. $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION)).', __CLASS__));
            }

            $this->pdo = $pdoOrDsn;
            $this->driver = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        } elseif (\is_string($pdoOrDsn) && str_contains($pdoOrDsn, '://')) {
            $this->dsn = $this->buildDsnFromUrl($pdoOrDsn);
        } else {
            $this->dsn = $pdoOrDsn;
        }

        $this->table = $options['db_table'] ?? $this->table;
        $this->idCol = $options['db_id_col'] ?? $this->idCol;
        $this->dataCol = $options['db_data_col'] ?? $this->dataCol;
        $this->lifetimeCol = $options['db_lifetime_col'] ?? $this->lifetimeCol;
        $this->timeCol = $options['db_time_col'] ?? $this->timeCol;
        $this->username = $options['db_username'] ?? $this->username;
        $this->password = $options['db_password'] ?? $this->password;
        $this->connectionOptions = $options['db_connection_options'] ?? $this->connectionOptions;
        $this->lockMode = $options['lock_mode'] ?? $this->lockMode;
        $this->ttl = $options['ttl'] ?? null;
    }

    /**
     * Adds the Table to the Schema if it doesn't exist.
     *
     * @param-immediately-invoked-callable $isSameDatabase
     */
    public function configureSchema(Schema $schema, ?\Closure $isSameDatabase = null): Schema
    {
        // Both dispatchers use the same DBAL API detection and legacy table creation.
        $editable = static function () use (&$schema) { return method_exists($schema, 'edit'); };
        $legacy = function () use (&$schema) { $this->configureSchemaTable($schema->createTable($this->table)); };
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $calls = [
                'exists' => function () use (&$schema) { return $schema->hasTable($this->table); },
                'callback' => static function () use (&$isSameDatabase) { return $isSameDatabase; },
                'same' => function () use (&$isSameDatabase) { return $isSameDatabase($this->getConnection()->exec(...)); },
                'schema' => static function () use (&$schema) { return $schema; },
                'editable' => $editable,
                'modern' => function () use (&$schema) { return $schema->edit()->addTable($this->buildSchemaTable())->create(); },
                'legacy' => $legacy,
            ];
            unset($editable, $legacy);
            try {
                return symfony_rust_pdo_schema_configure([&$calls]);
            } finally {
                $calls = [];
                try {
                    unset($schema);
                } finally {
                    unset($isSameDatabase);
                }
            }
        }

        if ($schema->hasTable($this->table) || ($isSameDatabase && !$isSameDatabase($this->getConnection()->exec(...)))) {
            return $schema;
        }

        if ($editable()) {
            return $schema->edit()->addTable($this->buildSchemaTable())->create();
        }

        $legacy();

        return $schema;
    }

    private function buildSchemaTable(): Table
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $editor = null;
            $calls = [
                'initialize' => function () use (&$editor) { $editor = Table::editor()->setUnquotedName($this->table); },
                'driver' => fn () => $this->driver,
                'unsupported' => function () { throw new \DomainException(\sprintf('Creating the session table is currently not implemented for PDO driver "%s".', $this->driver)); },
                'binary_id' => function ($property) use (&$editor) { $editor->addColumn(Column::editor()->setUnquotedName($this->$property)->setTypeName(Types::BINARY)->setLength(128)->setNotNull(true)->create()); },
                'string_id' => function ($property) use (&$editor) { $editor->addColumn(Column::editor()->setUnquotedName($this->$property)->setTypeName(Types::STRING)->setLength(128)->setNotNull(true)->create()); },
                'text' => function ($property) use (&$editor) { $editor->addColumn(Column::editor()->setUnquotedName($this->$property)->setTypeName(Types::TEXT)->setNotNull(true)->create()); },
                'blob' => function ($property) use (&$editor) { $editor->addColumn(Column::editor()->setUnquotedName($this->$property)->setTypeName(Types::BLOB)->setNotNull(true)->create()); },
                'binary' => function ($property) use (&$editor) { $editor->addColumn(Column::editor()->setUnquotedName($this->$property)->setTypeName(Types::BINARY)->setNotNull(true)->create()); },
                'unsigned_bigint' => function ($property) use (&$editor) { $editor->addColumn(Column::editor()->setUnquotedName($this->$property)->setTypeName(Types::BIGINT)->setUnsigned(true)->setNotNull(true)->create()); },
                'bigint' => function ($property) use (&$editor) { $editor->addColumn(Column::editor()->setUnquotedName($this->$property)->setTypeName(Types::BIGINT)->setNotNull(true)->create()); },
                'integer' => function ($property) use (&$editor) { $editor->addColumn(Column::editor()->setUnquotedName($this->$property)->setTypeName(Types::INTEGER)->setNotNull(true)->create()); },
                'options' => static function () use (&$editor) { $editor->setOptions(['engine' => 'InnoDB']); },
                'finish' => function () use (&$editor) { return $editor->addPrimaryKeyConstraint(new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted($this->idCol))], true))->addIndex(Index::editor()->setUnquotedName($this->lifetimeCol.'_idx')->setUnquotedColumnNames($this->lifetimeCol)->create())->create(); },
            ];
            try {
                return symfony_rust_pdo_schema_build([&$calls]);
            } finally {
                $calls = [];
                unset($editor);
            }
        }

        $editor = Table::editor()->setUnquotedName($this->table);

        switch ($this->driver) {
            case 'mysql':
                $editor
                    ->addColumn(Column::editor()->setUnquotedName($this->idCol)->setTypeName(Types::BINARY)->setLength(128)->setNotNull(true)->create())
                    ->addColumn(Column::editor()->setUnquotedName($this->dataCol)->setTypeName(Types::BLOB)->setNotNull(true)->create())
                    ->addColumn(Column::editor()->setUnquotedName($this->lifetimeCol)->setTypeName(Types::BIGINT)->setUnsigned(true)->setNotNull(true)->create())
                    ->addColumn(Column::editor()->setUnquotedName($this->timeCol)->setTypeName(Types::BIGINT)->setUnsigned(true)->setNotNull(true)->create())
                    ->setOptions(['engine' => 'InnoDB']);
                break;
            case 'sqlite':
                $editor
                    ->addColumn(Column::editor()->setUnquotedName($this->idCol)->setTypeName(Types::TEXT)->setNotNull(true)->create())
                    ->addColumn(Column::editor()->setUnquotedName($this->dataCol)->setTypeName(Types::BLOB)->setNotNull(true)->create())
                    ->addColumn(Column::editor()->setUnquotedName($this->lifetimeCol)->setTypeName(Types::INTEGER)->setNotNull(true)->create())
                    ->addColumn(Column::editor()->setUnquotedName($this->timeCol)->setTypeName(Types::INTEGER)->setNotNull(true)->create());
                break;
            case 'pgsql':
                $editor
                    ->addColumn(Column::editor()->setUnquotedName($this->idCol)->setTypeName(Types::STRING)->setLength(128)->setNotNull(true)->create())
                    ->addColumn(Column::editor()->setUnquotedName($this->dataCol)->setTypeName(Types::BINARY)->setNotNull(true)->create())
                    ->addColumn(Column::editor()->setUnquotedName($this->lifetimeCol)->setTypeName(Types::BIGINT)->setNotNull(true)->create())
                    ->addColumn(Column::editor()->setUnquotedName($this->timeCol)->setTypeName(Types::BIGINT)->setNotNull(true)->create());
                break;
            case 'oci':
                $editor
                    ->addColumn(Column::editor()->setUnquotedName($this->idCol)->setTypeName(Types::STRING)->setLength(128)->setNotNull(true)->create())
                    ->addColumn(Column::editor()->setUnquotedName($this->dataCol)->setTypeName(Types::BLOB)->setNotNull(true)->create())
                    ->addColumn(Column::editor()->setUnquotedName($this->lifetimeCol)->setTypeName(Types::INTEGER)->setNotNull(true)->create())
                    ->addColumn(Column::editor()->setUnquotedName($this->timeCol)->setTypeName(Types::INTEGER)->setNotNull(true)->create());
                break;
            case 'sqlsrv':
                $editor
                    ->addColumn(Column::editor()->setUnquotedName($this->idCol)->setTypeName(Types::STRING)->setLength(128)->setNotNull(true)->create())
                    ->addColumn(Column::editor()->setUnquotedName($this->dataCol)->setTypeName(Types::BLOB)->setNotNull(true)->create())
                    ->addColumn(Column::editor()->setUnquotedName($this->lifetimeCol)->setTypeName(Types::BIGINT)->setUnsigned(true)->setNotNull(true)->create())
                    ->addColumn(Column::editor()->setUnquotedName($this->timeCol)->setTypeName(Types::BIGINT)->setUnsigned(true)->setNotNull(true)->create());
                break;
            default:
                throw new \DomainException(\sprintf('Creating the session table is currently not implemented for PDO driver "%s".', $this->driver));
        }

        return $editor
            ->addPrimaryKeyConstraint(new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted($this->idCol))], true))
            ->addIndex(Index::editor()->setUnquotedName($this->lifetimeCol.'_idx')->setUnquotedColumnNames($this->lifetimeCol)->create())
            ->create();
    }

    /**
     * To be removed when doctrine/dbal minimum is bumped to ^4.5.
     */
    private function configureSchemaTable(Table $table): void
    {
        // Keep legacy DBAL calls in one place. Rust selects the column operations
        // in native mode and the PHP switch below makes the same choices.
        $calls = [
            'driver' => fn () => $this->driver,
            'unsupported' => function () { throw new \DomainException(\sprintf('Creating the session table is currently not implemented for PDO driver "%s".', $this->driver)); },
            'binary_id' => function ($property) use (&$table) { $table->addColumn($this->$property, Types::BINARY, ['length' => 128, 'notnull' => true]); },
            'string_id' => function ($property) use (&$table) { $table->addColumn($this->$property, Types::STRING, ['length' => 128, 'notnull' => true]); },
            'text' => function ($property) use (&$table) { $table->addColumn($this->$property, Types::TEXT, ['notnull' => true]); },
            'blob' => function ($property) use (&$table) { $table->addColumn($this->$property, Types::BLOB, ['notnull' => true]); },
            'binary' => function ($property) use (&$table) { $table->addColumn($this->$property, Types::BINARY, ['notnull' => true]); },
            'unsigned_bigint' => function ($property) use (&$table) { $table->addColumn($this->$property, Types::BIGINT, ['unsigned' => true, 'notnull' => true]); },
            'bigint' => function ($property) use (&$table) { $table->addColumn($this->$property, Types::BIGINT, ['notnull' => true]); },
            'integer' => function ($property) use (&$table) { $table->addColumn($this->$property, Types::INTEGER, ['notnull' => true]); },
            'options' => static function () use (&$table) { $table->addOption('engine', 'InnoDB'); },
            'primary' => function () use (&$table) { $table->addPrimaryKeyConstraint(new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted($this->idCol))], true)); },
            'index' => function () use (&$table) { $table->addIndex([$this->lifetimeCol], $this->lifetimeCol.'_idx'); },
        ];
        if (\defined('SYMFONY_RUST_ABI_1')) {
            try {
                symfony_rust_pdo_schema_legacy([&$calls]);
            } finally {
                $calls = [];
                unset($table);
            }

            return;
        }

        switch ($this->driver) {
            case 'mysql':
                $calls['binary_id']('idCol');
                $calls['blob']('dataCol');
                $calls['unsigned_bigint']('lifetimeCol');
                $calls['unsigned_bigint']('timeCol');
                $calls['options']();
                break;
            case 'sqlite':
                $calls['text']('idCol');
                $calls['blob']('dataCol');
                $calls['integer']('lifetimeCol');
                $calls['integer']('timeCol');
                break;
            case 'pgsql':
                $calls['string_id']('idCol');
                $calls['binary']('dataCol');
                $calls['bigint']('lifetimeCol');
                $calls['bigint']('timeCol');
                break;
            case 'oci':
                $calls['string_id']('idCol');
                $calls['blob']('dataCol');
                $calls['integer']('lifetimeCol');
                $calls['integer']('timeCol');
                break;
            case 'sqlsrv':
                $calls['string_id']('idCol');
                $calls['blob']('dataCol');
                $calls['unsigned_bigint']('lifetimeCol');
                $calls['unsigned_bigint']('timeCol');
                break;
            default:
                throw new \DomainException(\sprintf('Creating the session table is currently not implemented for PDO driver "%s".', $this->driver));
        }

        $calls['primary']();
        $calls['index']();
    }

    /**
     * Creates the table to store sessions which can be called once for setup.
     *
     * Session ID is saved in a column of maximum length 128 because that is enough even
     * for a 512 bit configured session.hash_function like Whirlpool. Session data is
     * saved in a BLOB. One could also use a shorter inlined varbinary column
     * if one was sure the data fits into it.
     *
     * @throws \PDOException    When the table already exists
     * @throws \DomainException When an unsupported PDO driver is used
     */
    public function createTable(): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            /** @var string|null $sql */
            $sql = null;
            $state = [&$sql];
            $fields = ['field' => fn ($property) => "{$this->$property}"];
            $calls = [
                'connection' => function () { $this->getConnection(); },
                'driver' => fn () => $this->driver,
                'unsupported' => function () { throw new \DomainException(\sprintf('Creating the session table is currently not implemented for PDO driver "%s".', $this->driver)); },
                'field' => $fields['field'],
                'execute' => function () use (&$sql, &$fields) {
                    try {
                        $this->pdo->exec($sql);
                        $this->pdo->exec(symfony_rust_pdo_schema_index([&$fields]));
                    } catch (\PDOException $e) {
                        $this->rollback();

                        throw $e;
                    }
                },
            ];
            try {
                symfony_rust_pdo_schema_create([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                $fields = [];
                unset($sql);
            }

            return;
        }

        // connect if we are not yet
        $this->getConnection();

        $sql = match ($this->driver) {
            // We use varbinary for the ID column because it prevents unwanted conversions:
            // - character set conversions between server and client
            // - trailing space removal
            // - case-insensitivity
            // - language processing like é == e
            'mysql' => "CREATE TABLE $this->table ($this->idCol VARBINARY(128) NOT NULL PRIMARY KEY, $this->dataCol BLOB NOT NULL, $this->lifetimeCol BIGINT UNSIGNED NOT NULL, $this->timeCol BIGINT UNSIGNED NOT NULL) ENGINE = InnoDB",
            'sqlite' => "CREATE TABLE $this->table ($this->idCol TEXT NOT NULL PRIMARY KEY, $this->dataCol BLOB NOT NULL, $this->lifetimeCol INTEGER NOT NULL, $this->timeCol INTEGER NOT NULL)",
            'pgsql' => "CREATE TABLE $this->table ($this->idCol VARCHAR(128) NOT NULL PRIMARY KEY, $this->dataCol BYTEA NOT NULL, $this->lifetimeCol BIGINT NOT NULL, $this->timeCol BIGINT NOT NULL)",
            'oci' => "CREATE TABLE $this->table ($this->idCol VARCHAR2(128) NOT NULL PRIMARY KEY, $this->dataCol BLOB NOT NULL, $this->lifetimeCol INTEGER NOT NULL, $this->timeCol INTEGER NOT NULL)",
            'sqlsrv' => "CREATE TABLE $this->table ($this->idCol VARCHAR(128) NOT NULL PRIMARY KEY, $this->dataCol VARBINARY(MAX) NOT NULL, $this->lifetimeCol BIGINT NOT NULL, $this->timeCol BIGINT NOT NULL)",
            default => throw new \DomainException(\sprintf('Creating the session table is currently not implemented for PDO driver "%s".', $this->driver)),
        };

        try {
            $this->pdo->exec($sql);
            $this->pdo->exec("CREATE INDEX {$this->lifetimeCol}_idx ON $this->table ($this->lifetimeCol)");
        } catch (\PDOException $e) {
            $this->rollback();

            throw $e;
        }
    }

    /**
     * Returns true when the current session exists but expired according to session.gc_maxlifetime.
     *
     * Can be used to distinguish between a new session and one that expired due to inactivity.
     */
    public function isSessionExpired(): bool
    {
        return $this->sessionExpired;
    }

    public function open(string $savePath, string $sessionName): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $calls = [
                'reset' => function () { $this->sessionExpired = false; },
                'connected' => fn () => isset($this->pdo),
                'connect' => function () use (&$savePath) { $this->connect($this->dsn ?: $savePath); },
                'parent' => function () use (&$savePath, &$sessionName) { return parent::open($savePath, $sessionName); },
            ];
            try {
                return symfony_rust_pdo_connection_open([&$calls]);
            } finally {
                $calls = [];
                try {
                    unset($savePath);
                } finally {
                    unset($sessionName);
                }
            }
        }

        $this->sessionExpired = false;

        if (!isset($this->pdo)) {
            $this->connect($this->dsn ?: $savePath);
        }

        return parent::open($savePath, $sessionName);
    }

    public function read(#[\SensitiveParameter] string $sessionId): string|false
    {
        try {
            return parent::read($sessionId);
        } catch (\PDOException $e) {
            $this->rollback();

            throw $e;
        }
    }

    public function gc(int $maxlifetime): int|false
    {
        // We delay gc() to close() so that it is executed outside the transactional and blocking read-write process.
        // This way, pruning expired sessions does not block them from being started while the current session is used.
        $this->gcCalled = true;

        return 0;
    }

    protected function doDestroy(#[\SensitiveParameter] string $sessionId): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            /** @var string|null $sql */
            $sql = null;
            $stmt = null;
            $e = null;
            $fields = ['field' => fn ($name) => "{$this->$name}"];
            $calls = [
                'prepare' => function () use (&$sql, &$stmt) { $stmt = $this->pdo->prepare($sql); },
                'bind' => static function () use (&$stmt, &$sessionId) { $stmt->bindParam(':id', $sessionId, \PDO::PARAM_STR); },
                'execute' => static function () use (&$stmt) { $stmt->execute(); },
            ];
            try {
                $sql = symfony_rust_pdo_mutation_sql(0, [&$fields]);
                try {
                    return symfony_rust_pdo_mutation_execute(false, [&$calls]);
                } catch (\PDOException $e) {
                    $this->rollback();

                    throw $e;
                }
            } finally {
                $calls = [];
                $fields = [];
                try {
                    unset($sessionId);
                } finally {
                    try {
                        unset($sql);
                    } finally {
                        try {
                            unset($stmt);
                        } finally {
                            unset($e);
                        }
                    }
                }
            }
        }

        // delete the record associated with this id
        $sql = "DELETE FROM $this->table WHERE $this->idCol = :id";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindParam(':id', $sessionId, \PDO::PARAM_STR);
            $stmt->execute();
        } catch (\PDOException $e) {
            $this->rollback();

            throw $e;
        }

        return true;
    }

    protected function doWrite(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            static $duplicatePrefix;
            /** @var int|null $maxlifetime */
            $maxlifetime = null;
            $mergeStmt = null;
            /** @var \PDOStatement|null $updateStmt */
            $updateStmt = null;
            $insertStmt = null;
            /** @var \PDOException|null $e */
            $e = null;
            $state = [&$mergeStmt];
            $modes = [&$duplicatePrefix];
            $ttl = [
                'closure' => fn () => $this->ttl instanceof \Closure,
                'invoke' => fn () => ($this->ttl)(),
                'current' => fn () => $this->ttl,
                'ini' => static fn () => \ini_get('session.gc_maxlifetime'),
            ];
            $retry = [
                'code' => static function () use (&$e) { return $e->getCode(); },
                'prefix' => static function () use (&$e) { return str_starts_with($e->getCode(), '23'); },
                'prefix_global' => static fn ($code) => ('str_starts_with')($code, '23'),
                'throw' => static function () use (&$e) {
                    /** @var \PDOException $caught The native retry path has caught this exception. */
                    $caught = $e;
                    throw $caught;
                },
                'update' => static function () use (&$updateStmt) { $updateStmt->execute(); },
            ];
            $calls = [
                'merge' => function () use (&$sessionId, &$data, &$maxlifetime, &$mergeStmt) { $mergeStmt = $this->getMergeStatement($sessionId, $data, $maxlifetime); },
                'merge_execute' => static function () use (&$mergeStmt) { $mergeStmt->execute(); },
                'update' => function () use (&$sessionId, &$data, &$maxlifetime, &$updateStmt) { $updateStmt = $this->getUpdateStatement($sessionId, $data, $maxlifetime); },
                'update_execute' => static function () use (&$updateStmt) { $updateStmt->execute(); },
                'count' => static function () use (&$updateStmt) { return $updateStmt->rowCount(); },
                'insert' => function () use (&$sessionId, &$data, &$maxlifetime, &$insertStmt, &$e, &$retry, &$modes) {
                    try {
                        $insertStmt = $this->getInsertStatement($sessionId, $data, $maxlifetime);
                        $insertStmt->execute();
                    } catch (\PDOException $e) {
                        symfony_rust_pdo_io_retry(false, [&$retry, &$modes]);
                    }
                },
            ];
            try {
                $maxlifetime = (int) symfony_rust_pdo_io_ttl([&$ttl]);
                try {
                    return symfony_rust_pdo_io_write([&$calls, &$state]);
                } catch (\PDOException $e) {
                    $this->rollback();

                    throw $e;
                }
            } finally {
                $calls = [];
                $state = [];
                $ttl = [];
                $retry = [];
                $modes = [];
                try {
                    unset($sessionId);
                } finally {
                    try {
                        unset($data);
                    } finally {
                        try {
                            unset($maxlifetime);
                        } finally {
                            try {
                                unset($mergeStmt);
                            } finally {
                                try {
                                    unset($updateStmt);
                                } finally {
                                    try {
                                        unset($insertStmt);
                                    } finally {
                                        unset($e);
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        $maxlifetime = (int) (($this->ttl instanceof \Closure ? ($this->ttl)() : $this->ttl) ?? \ini_get('session.gc_maxlifetime'));

        try {
            // We use a single MERGE SQL query when supported by the database.
            $mergeStmt = $this->getMergeStatement($sessionId, $data, $maxlifetime);
            if (null !== $mergeStmt) {
                $mergeStmt->execute();

                return true;
            }

            $updateStmt = $this->getUpdateStatement($sessionId, $data, $maxlifetime);
            $updateStmt->execute();

            // When MERGE is not supported, like in Postgres < 9.5, we have to use this approach that can result in
            // duplicate key errors when the same session is written simultaneously (given the LOCK_NONE behavior).
            // We can just catch such an error and re-execute the update. This is similar to a serializable
            // transaction with retry logic on serialization failures but without the overhead and without possible
            // false positives due to longer gap locking.
            if (!$updateStmt->rowCount()) {
                try {
                    $insertStmt = $this->getInsertStatement($sessionId, $data, $maxlifetime);
                    $insertStmt->execute();
                } catch (\PDOException $e) {
                    // Handle integrity violation SQLSTATE 23000 (or a subclass like 23505 in Postgres) for duplicate keys
                    if (str_starts_with($e->getCode(), '23')) {
                        $updateStmt->execute();
                    } else {
                        throw $e;
                    }
                }
            }
        } catch (\PDOException $e) {
            $this->rollback();

            throw $e;
        }

        return true;
    }

    public function updateTimestamp(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            static $nativeClock;
            $modes = [&$nativeClock];
            $expiry = $updateStmt = $e = null;
            $state = [&$data];
            $fields = ['field' => fn ($name) => "{$this->$name}"];
            $ttl = [
                'closure' => fn () => $this->ttl instanceof \Closure,
                'invoke' => fn () => ($this->ttl)(),
                'current' => fn () => $this->ttl,
                'ini' => static fn () => \ini_get('session.gc_maxlifetime'),
            ];
            $execute = [
                'prepare' => function () use (&$updateStmt, &$fields) { $updateStmt = $this->pdo->prepare(symfony_rust_pdo_mutation_sql(1, [&$fields])); },
                'id' => static function () use (&$updateStmt, &$sessionId) { $updateStmt->bindValue(':id', $sessionId, \PDO::PARAM_STR); },
                'expiry' => static function () use (&$updateStmt, &$expiry) { $updateStmt->bindValue(':expiry', $expiry, \PDO::PARAM_INT); },
                'time' => static function () use (&$updateStmt) { $updateStmt->bindValue(':time', time(), \PDO::PARAM_INT); },
                'execute' => static function () use (&$updateStmt) { $updateStmt->execute(); },
            ];
            $calls = [
                'codec' => static fn () => \function_exists('igbinary_serialize'),
                'encoded' => static fn () => igbinary_serialize([]),
                'destroy' => function () use (&$sessionId) { return $this->destroy($sessionId); },
                'expiry' => static function () use (&$expiry, &$ttl, &$modes) {
                    $clock = $duration = null;
                    $operands = [&$clock, &$duration];
                    $calculate = [
                        'clock' => static function () use (&$clock) { $clock = ('time')(); },
                        'duration' => static function () use (&$duration, &$ttl) { $duration = (int) symfony_rust_pdo_io_ttl([&$ttl]); },
                        'expression' => static function () use (&$ttl) { return time() + (int) symfony_rust_pdo_io_ttl([&$ttl]); },
                    ];
                    try {
                        $expiry = symfony_rust_pdo_mutation_expiry([&$calculate, &$operands, &$modes]);
                    } finally {
                        $calculate = [];
                        $operands = [];
                        try {
                            unset($clock);
                        } finally {
                            unset($duration);
                        }
                    }
                },
                'update' => function () use (&$execute, &$e) {
                    try {
                        return symfony_rust_pdo_mutation_execute(true, [&$execute]);
                    } catch (\PDOException $e) {
                        $this->rollback();

                        throw $e;
                    }
                },
            ];
            try {
                return symfony_rust_pdo_mutation_timestamp([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                $fields = [];
                $ttl = [];
                $execute = [];
                $modes = [];
                try {
                    unset($sessionId);
                } finally {
                    try {
                        unset($data);
                    } finally {
                        try {
                            unset($expiry);
                        } finally {
                            try {
                                unset($updateStmt);
                            } finally {
                                unset($e);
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

        $expiry = time() + (int) (($this->ttl instanceof \Closure ? ($this->ttl)() : $this->ttl) ?? \ini_get('session.gc_maxlifetime'));

        try {
            $updateStmt = $this->pdo->prepare(
                "UPDATE $this->table SET $this->lifetimeCol = :expiry, $this->timeCol = :time WHERE $this->idCol = :id"
            );
            $updateStmt->bindValue(':id', $sessionId, \PDO::PARAM_STR);
            $updateStmt->bindValue(':expiry', $expiry, \PDO::PARAM_INT);
            $updateStmt->bindValue(':time', time(), \PDO::PARAM_INT);
            $updateStmt->execute();
        } catch (\PDOException $e) {
            $this->rollback();

            throw $e;
        }

        return true;
    }

    public function close(): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $unlockStmt = $sql = $stmt = null;
            $state = [&$unlockStmt];
            $fields = ['field' => fn ($name) => "{$this->$name}"];
            $calls = [
                'commit' => function () { $this->commit(); },
                'shift' => function () use (&$unlockStmt) { $unlockStmt = array_shift($this->unlockStatements); },
                'unlock' => static function () use (&$unlockStmt) { $unlockStmt->execute(); },
                'gc' => fn () => $this->gcCalled,
                'gc_reset' => function () { $this->gcCalled = false; },
                'sql' => static function () use (&$sql, &$fields) { $sql = symfony_rust_pdo_mutation_sql(3, [&$fields]); },
                'prepare' => function () use (&$stmt, &$sql) { $stmt = $this->pdo->prepare($sql); },
                'bind' => static function () use (&$stmt) { $stmt->bindValue(':time', time(), \PDO::PARAM_INT); },
                'execute' => static function () use (&$stmt) { $stmt->execute(); },
                'dsn' => fn () => $this->dsn,
                'disconnect' => function () { unset($this->pdo, $this->driver); },
            ];
            try {
                return symfony_rust_pdo_transaction_close([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                $fields = [];
                try {
                    unset($unlockStmt);
                } finally {
                    try {
                        unset($sql);
                    } finally {
                        unset($stmt);
                    }
                }
            }
        }

        $this->commit();

        while ($unlockStmt = array_shift($this->unlockStatements)) {
            $unlockStmt->execute();
        }

        if ($this->gcCalled) {
            $this->gcCalled = false;

            // delete the session records that have expired
            $sql = "DELETE FROM $this->table WHERE $this->lifetimeCol < :time";
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':time', time(), \PDO::PARAM_INT);
            $stmt->execute();
        }

        if (false !== $this->dsn) {
            unset($this->pdo, $this->driver); // only close lazy-connection
        }

        return true;
    }

    /**
     * Lazy-connects to the database.
     */
    private function connect(#[\SensitiveParameter] string $dsn): void
    {
        $this->pdo = new \PDO($dsn, $this->username, $this->password, $this->connectionOptions);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->driver = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
    }

    /**
     * Builds a PDO DSN from a URL-like connection string.
     *
     * @todo implement missing support for oci DSN (which look totally different from other PDO ones)
     */
    private function buildDsnFromUrl(#[\SensitiveParameter] string $dsnOrUrl): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            static $native = [null, null, null, null, null, null, null];
            $url = $params = $driverAliasMap = $driver = $dsn = $queryParams = $dbName = null;
            $state = [&$dsnOrUrl, &$url, &$params, &$driverAliasMap, &$driver, &$dsn, &$queryParams, &$dbName];
            $modes = [&$native[0], &$native[1], &$native[2], &$native[3], &$native[4], &$native[5], &$native[6]];
            $calls = [
                'rewrite' => static function () use (&$url, &$dsnOrUrl) { $url = preg_replace('#^((?:pdo_)?sqlite3?):///#', '$1://localhost/', $dsnOrUrl); },
                'parse' => static function () use (&$url, &$params) { $params = parse_url($url); },
                'decode' => static function () use (&$params) { $params = array_map('rawurldecode', $params); },
                'username' => function () use (&$params) { $this->username = $params['user']; },
                'password' => function () use (&$params) { $this->password = $params['pass']; },
                'scheme_error' => static function () { throw new \InvalidArgumentException('URLs without scheme are not supported to configure the PdoSessionHandler.'); },
                'aliases' => static function () use (&$driverAliasMap) { $driverAliasMap = ['mssql' => 'sqlsrv', 'mysql2' => 'mysql', 'postgres' => 'pgsql', 'postgresql' => 'pgsql', 'sqlite3' => 'sqlite']; },
                'alias' => static function () use (&$driverAliasMap, &$params, &$driver) { $driver = $driverAliasMap[$params['scheme']] ?? $params['scheme']; },
                'driver_case' => static function () use (&$driver) {
                    switch ($driver) {
                        case 'mysql': return 'mysql';
                        case 'pgsql': return 'pgsql';
                        case 'sqlite': return 'sqlite';
                        case 'sqlsrv': return 'sqlsrv';
                        default: return '';
                    }
                },
                'query' => static function () use (&$queryParams, &$params) {
                    $queryParams = [];
                    parse_str($params['query'], $queryParams);
                },
                'unsupported' => static function () use (&$params) { throw new \InvalidArgumentException(\sprintf('The scheme "%s" is not supported by the PdoSessionHandler URL configuration. Pass a PDO DSN directly.', $params['scheme'])); },
                'has_user' => static function () use (&$params) { return isset($params['user']); },
                'has_pass' => static function () use (&$params) { return isset($params['pass']); },
                'has_scheme' => static function () use (&$params) { return isset($params['scheme']); },
                'has_path' => static function () use (&$params) { return isset($params['path']); },
                'has_host' => static function () use (&$params) { return isset($params['host']); },
                'nonempty_query' => static function () use (&$params) { return '' !== ($params['query'] ?? ''); },
                'nonempty_host' => static function () use (&$params) { return isset($params['host']) && '' !== $params['host']; },
                'nonempty_port' => static function () use (&$params) { return isset($params['port']) && '' !== $params['port']; },
                'nonempty_charset' => static function () use (&$queryParams) { return '' !== ($queryParams['charset'] ?? ''); },
                'nonempty_unix_socket' => static function () use (&$queryParams) { return '' !== ($queryParams['unix_socket'] ?? ''); },
                'underscore' => static function () use (&$driver) { return str_starts_with($driver, 'pdo_'); },
                'underscore_global' => static function () use (&$driver) { return ('str_starts_with')($driver, 'pdo_'); },
                'dash' => static function () use (&$driver) { return str_starts_with($driver, 'pdo-'); },
                'dash_global' => static function () use (&$driver) { return ('str_starts_with')($driver, 'pdo-'); },
                'driver_slice' => static function () use (&$driver) { $driver = substr($driver, 4); },
                'socket_slice' => static function () use (&$params, &$dbName) { $dbName = substr($params['path'], 1); },
                'network_slice' => static function () use (&$params, &$dbName) { $dbName = substr($params['path'], 1); },
                'sqlsrv_slice' => static function () use (&$params, &$dbName) { $dbName = substr($params['path'], 1); },
                'sqlite' => static function () use (&$params) { return 'sqlite:'.substr($params['path'], 1); },
                'driver_slice_global' => static function () use (&$driver) { $driver = ('substr')($driver, 4); },
                'socket_slice_global' => static function () use (&$params, &$dbName) { $dbName = ('substr')($params['path'], 1); },
                'network_slice_global' => static function () use (&$params, &$dbName) { $dbName = ('substr')($params['path'], 1); },
                'sqlsrv_slice_global' => static function () use (&$params, &$dbName) { $dbName = ('substr')($params['path'], 1); },
                'sqlite_global' => static function () use (&$params) { return 'sqlite:'.('substr')($params['path'], 1); },
                'append_charset' => static function () use (&$dsn, &$queryParams) { $dsn .= 'charset='.$queryParams['charset'].';'; },
                'append_socket' => static function () use (&$dsn, &$queryParams) { $dsn .= 'unix_socket='.$queryParams['unix_socket'].';'; },
                'append_host' => static function () use (&$dsn, &$params) { $dsn .= 'host='.$params['host'].';'; },
                'append_port' => static function () use (&$dsn, &$params) { $dsn .= 'port='.$params['port'].';'; },
                'append_sqlsrv_host' => static function () use (&$dsn, &$params) { $dsn .= ''.$params['host'].''; },
                'append_sqlsrv_port' => static function () use (&$dsn, &$params) { $dsn .= ','.$params['port'].''; },
                'append_database' => static function () use (&$dsn, &$dbName) { $dsn .= 'dbname='.$dbName.';'; },
                'append_sqlsrv_database' => static function () use (&$dsn, &$dbName) { $dsn .= ';Database='.$dbName.''; },
            ];
            try {
                return symfony_rust_pdo_connection_dsn([&$calls, &$state, &$modes]);
            } finally {
                $calls = [];
                $state = [];
                $modes = [];
                try {
                    unset($dsnOrUrl);
                } finally {
                    try {
                        unset($url);
                    } finally {
                        try {
                            unset($params);
                        } finally {
                            try {
                                unset($driverAliasMap);
                            } finally {
                                try {
                                    unset($driver);
                                } finally {
                                    try {
                                        unset($dsn);
                                    } finally {
                                        try {
                                            unset($queryParams);
                                        } finally {
                                            unset($dbName);
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        // (pdo_)?sqlite3?:///... => (pdo_)?sqlite3?://localhost/... or else the URL will be invalid
        $url = preg_replace('#^((?:pdo_)?sqlite3?):///#', '$1://localhost/', $dsnOrUrl);

        $params = parse_url($url);

        if (false === $params) {
            return $dsnOrUrl; // If the URL is not valid, let's assume it might be a DSN already.
        }

        $params = array_map('rawurldecode', $params);

        // Override the default username and password. Values passed through options will still win over these in the constructor.
        if (isset($params['user'])) {
            $this->username = $params['user'];
        }

        if (isset($params['pass'])) {
            $this->password = $params['pass'];
        }

        if (!isset($params['scheme'])) {
            throw new \InvalidArgumentException('URLs without scheme are not supported to configure the PdoSessionHandler.');
        }

        $driverAliasMap = [
            'mssql' => 'sqlsrv',
            'mysql2' => 'mysql', // Amazon RDS, for some weird reason
            'postgres' => 'pgsql',
            'postgresql' => 'pgsql',
            'sqlite3' => 'sqlite',
        ];

        $driver = $driverAliasMap[$params['scheme']] ?? $params['scheme'];

        // Doctrine DBAL supports passing its internal pdo_* driver names directly too (allowing both dashes and underscores). This allows supporting the same here.
        if (str_starts_with($driver, 'pdo_') || str_starts_with($driver, 'pdo-')) {
            $driver = substr($driver, 4);
        }

        $dsn = null;
        switch ($driver) {
            case 'mysql':
                $dsn = 'mysql:';
                if ('' !== ($params['query'] ?? '')) {
                    $queryParams = [];
                    parse_str($params['query'], $queryParams);
                    if ('' !== ($queryParams['charset'] ?? '')) {
                        $dsn .= 'charset='.$queryParams['charset'].';';
                    }

                    if ('' !== ($queryParams['unix_socket'] ?? '')) {
                        $dsn .= 'unix_socket='.$queryParams['unix_socket'].';';

                        if (isset($params['path'])) {
                            $dbName = substr($params['path'], 1); // Remove the leading slash
                            $dsn .= 'dbname='.$dbName.';';
                        }

                        return $dsn;
                    }
                }
                // If "unix_socket" is not in the query, we continue with the same process as pgsql
                // no break
            case 'pgsql':
                $dsn ??= 'pgsql:';

                if (isset($params['host']) && '' !== $params['host']) {
                    $dsn .= 'host='.$params['host'].';';
                }

                if (isset($params['port']) && '' !== $params['port']) {
                    $dsn .= 'port='.$params['port'].';';
                }

                if (isset($params['path'])) {
                    $dbName = substr($params['path'], 1); // Remove the leading slash
                    $dsn .= 'dbname='.$dbName.';';
                }

                return $dsn;

            case 'sqlite':
                return 'sqlite:'.substr($params['path'], 1);

            case 'sqlsrv':
                $dsn = 'sqlsrv:server=';

                if (isset($params['host'])) {
                    $dsn .= $params['host'];
                }

                if (isset($params['port']) && '' !== $params['port']) {
                    $dsn .= ','.$params['port'];
                }

                if (isset($params['path'])) {
                    $dbName = substr($params['path'], 1); // Remove the leading slash
                    $dsn .= ';Database='.$dbName;
                }

                return $dsn;

            default:
                throw new \InvalidArgumentException(\sprintf('The scheme "%s" is not supported by the PdoSessionHandler URL configuration. Pass a PDO DSN directly.', $params['scheme']));
        }
    }

    /**
     * Helper method to begin a transaction.
     *
     * Since SQLite does not support row level locks, we have to acquire a reserved lock
     * on the database immediately. Because of https://bugs.php.net/42766 we have to create
     * such a transaction manually which also means we cannot use PDO::commit or
     * PDO::rollback or PDO::inTransaction for SQLite.
     *
     * Also MySQLs default isolation, REPEATABLE READ, causes deadlock for different sessions
     * due to https://percona.com/blog/2013/12/12/one-more-innodb-gap-lock-to-avoid/ .
     * So we change it to READ COMMITTED.
     */
    private function beginTransaction(): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $calls = [
                'active' => fn () => $this->inTransaction,
                'driver' => fn () => $this->driver,
                'sqlite' => function () { $this->pdo->exec('BEGIN IMMEDIATE TRANSACTION'); },
                'isolation' => function () { $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED'); },
                'begin' => function () { $this->pdo->beginTransaction(); },
                'publish' => function () { $this->inTransaction = true; },
            ];
            try {
                symfony_rust_pdo_transaction_begin([&$calls]);
            } finally {
                $calls = [];
            }

            return;
        }

        if (!$this->inTransaction) {
            if ('sqlite' === $this->driver) {
                $this->pdo->exec('BEGIN IMMEDIATE TRANSACTION');
            } else {
                if ('mysql' === $this->driver) {
                    $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                }
                $this->pdo->beginTransaction();
            }
            $this->inTransaction = true;
        }
    }

    /**
     * Helper method to commit a transaction.
     */
    private function commit(): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $finish = [
                'driver' => fn () => $this->driver,
                'sqlite' => function () { $this->pdo->exec('COMMIT'); },
                'pdo' => function () { $this->pdo->commit(); },
                'reset' => function () { $this->inTransaction = false; },
            ];
            $calls = [
                'active' => fn () => $this->inTransaction,
                'finish' => function () use (&$finish) {
                    try {
                        symfony_rust_pdo_transaction_finish([&$finish]);
                    } catch (\PDOException $e) {
                        $this->rollback();

                        throw $e;
                    }
                },
            ];
            try {
                symfony_rust_pdo_transaction_commit([&$calls]);
            } finally {
                $calls = [];
                $finish = [];
            }

            return;
        }

        if ($this->inTransaction) {
            try {
                // commit read-write transaction which also releases the lock
                if ('sqlite' === $this->driver) {
                    $this->pdo->exec('COMMIT');
                } else {
                    $this->pdo->commit();
                }
                $this->inTransaction = false;
            } catch (\PDOException $e) {
                $this->rollback();

                throw $e;
            }
        }
    }

    /**
     * Helper method to rollback a transaction.
     */
    private function rollback(): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $calls = [
                'active' => fn () => $this->inTransaction,
                'driver' => fn () => $this->driver,
                'sqlite' => function () { $this->pdo->exec('ROLLBACK'); },
                'pdo' => function () { $this->pdo->rollBack(); },
                'reset' => function () { $this->inTransaction = false; },
            ];
            try {
                symfony_rust_pdo_transaction_rollback([&$calls]);
            } finally {
                $calls = [];
            }

            return;
        }

        // We only need to rollback if we are in a transaction. Otherwise the resulting
        // error would hide the real problem why rollback was called. We might not be
        // in a transaction when not using the transactional locking behavior or when
        // two callbacks (e.g. destroy and write) are invoked that both fail.
        if ($this->inTransaction) {
            if ('sqlite' === $this->driver) {
                $this->pdo->exec('ROLLBACK');
            } else {
                $this->pdo->rollBack();
            }
            $this->inTransaction = false;
        }
    }

    /**
     * Reads the session data in respect to the different locking strategies.
     *
     * We need to make sure we do not return session data that is already considered garbage according
     * to the session.gc_maxlifetime setting because gc() is called after read() and only sometimes.
     */
    protected function doRead(#[\SensitiveParameter] string $sessionId): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            static $duplicatePrefix;
            $selectSql = null;
            $selectStmt = null;
            $insertStmt = null;
            $sessionRows = null;
            $expiry = null;
            /** @var \PDOException|null $e */
            $e = null;
            $state = [&$insertStmt, &$sessionRows, &$expiry];
            $modes = [&$duplicatePrefix];
            $retry = [
                'code' => static function () use (&$e) { return $e->getCode(); },
                'prefix' => static function () use (&$e) { return str_starts_with($e->getCode(), '23'); },
                'prefix_global' => static fn ($code) => ('str_starts_with')($code, '23'),
                'throw' => static function () use (&$e) {
                    /** @var \PDOException $caught The native retry path has caught this exception. */
                    $caught = $e;
                    throw $caught;
                },
                'rollback' => function () { $this->rollback(); },
                'begin' => function () { $this->beginTransaction(); },
            ];
            $calls = [
                'mode' => fn () => $this->lockMode,
                'driver' => fn () => $this->driver,
                'advisory' => function () use (&$sessionId) { $this->unlockStatements[] = $this->doAdvisoryLock($sessionId); },
                'sql' => function () use (&$selectSql) { $selectSql = $this->getSelectSql(); },
                'prepare' => function () use (&$selectSql, &$selectStmt) { $selectStmt = $this->pdo->prepare($selectSql); },
                'bind' => static function () use (&$selectStmt, &$sessionId) { $selectStmt->bindParam(':id', $sessionId, \PDO::PARAM_STR); },
                'reset' => static function () use (&$insertStmt) { $insertStmt = null; },
                'execute' => static function () use (&$selectStmt) { $selectStmt->execute(); },
                'fetch' => static function () use (&$selectStmt, &$sessionRows) { $sessionRows = $selectStmt->fetchAll(\PDO::FETCH_NUM); },
                'expiry' => static function () use (&$sessionRows, &$expiry) { $expiry = (int) $sessionRows[0][1]; },
                'time' => static fn () => time(),
                'expired' => static function ($clock) use (&$expiry) { return $expiry < $clock; },
                'mark_expired' => function () { $this->sessionExpired = true; },
                'data' => static function () use (&$sessionRows) { return $sessionRows[0][0]; },
                'stream' => static function () use (&$sessionRows) { return stream_get_contents($sessionRows[0][0]); },
                'rollback' => function () { $this->rollback(); },
                'missing' => static function () { throw new \RuntimeException('Failed to read session: INSERT reported a duplicate id but next SELECT did not return any data.'); },
                'strict' => static fn () => filter_var(\ini_get('session.use_strict_mode'), \FILTER_VALIDATE_BOOL),
                'insert' => function () use (&$sessionId, &$insertStmt, &$e, &$retry, &$modes) {
                    try {
                        $insertStmt = $this->getInsertStatement($sessionId, '', 0);
                        $insertStmt->execute();
                    } catch (\PDOException $e) {
                        return symfony_rust_pdo_io_retry(true, [&$retry, &$modes]);
                    }

                    return false;
                },
            ];
            try {
                return symfony_rust_pdo_io_read([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                $retry = [];
                $modes = [];
                try {
                    unset($sessionId);
                } finally {
                    try {
                        unset($selectSql);
                    } finally {
                        try {
                            unset($selectStmt);
                        } finally {
                            try {
                                unset($insertStmt);
                            } finally {
                                try {
                                    unset($sessionRows);
                                } finally {
                                    try {
                                        unset($expiry);
                                    } finally {
                                        unset($e);
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        if (self::LOCK_ADVISORY === $this->lockMode) {
            $this->unlockStatements[] = $this->doAdvisoryLock($sessionId);
        }

        $selectSql = $this->getSelectSql();
        $selectStmt = $this->pdo->prepare($selectSql);
        $selectStmt->bindParam(':id', $sessionId, \PDO::PARAM_STR);
        $insertStmt = null;

        while (true) {
            $selectStmt->execute();
            $sessionRows = $selectStmt->fetchAll(\PDO::FETCH_NUM);

            if ($sessionRows) {
                $expiry = (int) $sessionRows[0][1];

                if ($expiry < time()) {
                    $this->sessionExpired = true;

                    return '';
                }

                return \is_resource($sessionRows[0][0]) ? stream_get_contents($sessionRows[0][0]) : $sessionRows[0][0];
            }

            if (null !== $insertStmt) {
                $this->rollback();
                throw new \RuntimeException('Failed to read session: INSERT reported a duplicate id but next SELECT did not return any data.');
            }

            if (!filter_var(\ini_get('session.use_strict_mode'), \FILTER_VALIDATE_BOOL) && self::LOCK_TRANSACTIONAL === $this->lockMode && 'sqlite' !== $this->driver) {
                // In strict mode, session fixation is not possible: new sessions always start with a unique
                // random id, so that concurrency is not possible and this code path can be skipped.
                // Exclusive-reading of non-existent rows does not block, so we need to do an insert to block
                // until other connections to the session are committed.
                try {
                    $insertStmt = $this->getInsertStatement($sessionId, '', 0);
                    $insertStmt->execute();
                } catch (\PDOException $e) {
                    // Catch duplicate key error because other connection created the session already.
                    // It would only not be the case when the other connection destroyed the session.
                    if (str_starts_with($e->getCode(), '23')) {
                        // Retrieve finished session data written by concurrent connection by restarting the loop.
                        // We have to start a new transaction as a failed query will mark the current transaction as
                        // aborted in PostgreSQL and disallow further queries within it.
                        $this->rollback();
                        $this->beginTransaction();
                        continue;
                    }

                    throw $e;
                }
            }

            return '';
        }
    }

    /**
     * Executes an application-level lock on the database.
     *
     * @return \PDOStatement The statement that needs to be executed later to release the lock
     *
     * @throws \DomainException When an unsupported PDO driver is used
     *
     * @todo implement missing advisory locks
     *       - for oci using DBMS_LOCK.REQUEST
     *       - for sqlsrv using sp_getapplock with LockOwner = Session
     */
    private function doAdvisoryLock(#[\SensitiveParameter] string $sessionId): \PDOStatement
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            static $mysqlSlice;
            $lockId = $stmt = $releaseStmt = $sessionInt1 = $sessionInt2 = $sessionBigInt = null;
            $state = [&$sessionId, &$lockId];
            $modes = [&$mysqlSlice];
            $calls = [
                'driver' => fn () => $this->driver,
                'mysql_key' => static function () use (&$sessionId, &$lockId) { $lockId = substr($sessionId, 0, 64); },
                'pg_key1' => function () use (&$sessionId, &$sessionInt1) { $sessionInt1 = $this->convertStringToInt($sessionId); },
                'pg_key2' => function () use (&$sessionId, &$sessionInt2) { $sessionInt2 = $this->convertStringToInt(substr($sessionId, 4, 4)); },
                'pg_key' => function () use (&$sessionId, &$sessionBigInt) { $sessionBigInt = $this->convertStringToInt($sessionId); },
                'acquire' => function ($sql) use (&$stmt) { $stmt = $this->pdo->prepare($sql); },
                'bind' => static function ($parameter, $name, $type) use (&$stmt, &$lockId, &$sessionInt1, &$sessionInt2, &$sessionBigInt) { $stmt->bindValue($parameter, $$name, $type); },
                'execute' => static function () use (&$stmt) { $stmt->execute(); },
                'release' => function ($sql) use (&$releaseStmt) { $releaseStmt = $this->pdo->prepare($sql); },
                'release_bind' => static function ($parameter, $name, $type) use (&$releaseStmt, &$lockId, &$sessionInt1, &$sessionInt2, &$sessionBigInt) { $releaseStmt->bindValue($parameter, $$name, $type); },
                'result' => static function () use (&$releaseStmt) { return $releaseStmt; },
                'sqlite' => static function () { throw new \DomainException('SQLite does not support advisory locks.'); },
                'unsupported' => function () { throw new \DomainException(\sprintf('Advisory locks are currently not implemented for PDO driver "%s".', $this->driver)); },
            ];
            try {
                return symfony_rust_pdo_lock_advisory([&$calls, &$state, &$modes]);
            } finally {
                $calls = [];
                $state = [];
                $modes = [];
                try {
                    unset($sessionId);
                } finally {
                    try {
                        unset($lockId);
                    } finally {
                        try {
                            unset($stmt);
                        } finally {
                            try {
                                unset($releaseStmt);
                            } finally {
                                try {
                                    unset($sessionInt1);
                                } finally {
                                    try {
                                        unset($sessionInt2);
                                    } finally {
                                        unset($sessionBigInt);
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        switch ($this->driver) {
            case 'mysql':
                // MySQL 5.7.5 and later enforces a maximum length on lock names of 64 characters. Previously, no limit was enforced.
                $lockId = substr($sessionId, 0, 64);
                // should we handle the return value? 0 on timeout, null on error
                // we use a timeout of 50 seconds which is also the default for innodb_lock_wait_timeout
                $stmt = $this->pdo->prepare('SELECT GET_LOCK(:key, 50)');
                $stmt->bindValue(':key', $lockId, \PDO::PARAM_STR);
                $stmt->execute();

                $releaseStmt = $this->pdo->prepare('DO RELEASE_LOCK(:key)');
                $releaseStmt->bindValue(':key', $lockId, \PDO::PARAM_STR);

                return $releaseStmt;
            case 'pgsql':
                // Obtaining an exclusive session level advisory lock requires an integer key.
                // When session.sid_bits_per_character > 4, the session id can contain non-hex-characters.
                // So we cannot just use hexdec().
                if (4 === \PHP_INT_SIZE) {
                    $sessionInt1 = $this->convertStringToInt($sessionId);
                    $sessionInt2 = $this->convertStringToInt(substr($sessionId, 4, 4));

                    $stmt = $this->pdo->prepare('SELECT pg_advisory_lock(:key1, :key2)');
                    $stmt->bindValue(':key1', $sessionInt1, \PDO::PARAM_INT);
                    $stmt->bindValue(':key2', $sessionInt2, \PDO::PARAM_INT);
                    $stmt->execute();

                    $releaseStmt = $this->pdo->prepare('SELECT pg_advisory_unlock(:key1, :key2)');
                    $releaseStmt->bindValue(':key1', $sessionInt1, \PDO::PARAM_INT);
                    $releaseStmt->bindValue(':key2', $sessionInt2, \PDO::PARAM_INT);
                } else {
                    $sessionBigInt = $this->convertStringToInt($sessionId);

                    $stmt = $this->pdo->prepare('SELECT pg_advisory_lock(:key)');
                    $stmt->bindValue(':key', $sessionBigInt, \PDO::PARAM_INT);
                    $stmt->execute();

                    $releaseStmt = $this->pdo->prepare('SELECT pg_advisory_unlock(:key)');
                    $releaseStmt->bindValue(':key', $sessionBigInt, \PDO::PARAM_INT);
                }

                return $releaseStmt;
            case 'sqlite':
                throw new \DomainException('SQLite does not support advisory locks.');
            default:
                throw new \DomainException(\sprintf('Advisory locks are currently not implemented for PDO driver "%s".', $this->driver));
        }
    }

    /**
     * Encodes the first 4 (when PHP_INT_SIZE == 4) or 8 characters of the string as an integer.
     *
     * Keep in mind, PHP integers are signed.
     */
    private function convertStringToInt(string $string): int
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_pdo_lock_integer($string, static function () use (&$string) {
                if (4 === \PHP_INT_SIZE) {
                    return (\ord($string[3]) << 24) + (\ord($string[2]) << 16) + (\ord($string[1]) << 8) + \ord($string[0]);
                }

                $int1 = (\ord($string[7]) << 24) + (\ord($string[6]) << 16) + (\ord($string[5]) << 8) + \ord($string[4]);
                $int2 = (\ord($string[3]) << 24) + (\ord($string[2]) << 16) + (\ord($string[1]) << 8) + \ord($string[0]);

                return $int2 + ($int1 << 32);
            });
        }

        if (4 === \PHP_INT_SIZE) {
            return (\ord($string[3]) << 24) + (\ord($string[2]) << 16) + (\ord($string[1]) << 8) + \ord($string[0]);
        }

        $int1 = (\ord($string[7]) << 24) + (\ord($string[6]) << 16) + (\ord($string[5]) << 8) + \ord($string[4]);
        $int2 = (\ord($string[3]) << 24) + (\ord($string[2]) << 16) + (\ord($string[1]) << 8) + \ord($string[0]);

        return $int2 + ($int1 << 32);
    }

    /**
     * Return a locking or nonlocking SQL query to read session information.
     *
     * @throws \DomainException When an unsupported PDO driver is used
     */
    private function getSelectSql(): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $calls = [
                'mode' => fn () => $this->lockMode,
                'begin' => function () { $this->beginTransaction(); },
                'driver' => fn () => $this->driver,
                'field' => fn ($name) => "{$this->$name}",
                'unsupported' => function () { throw new \DomainException(\sprintf('Transactional locks are currently not implemented for PDO driver "%s".', $this->driver)); },
            ];
            try {
                return symfony_rust_pdo_lock_select([&$calls]);
            } finally {
                $calls = [];
            }
        }

        if (self::LOCK_TRANSACTIONAL === $this->lockMode) {
            $this->beginTransaction();

            switch ($this->driver) {
                case 'mysql':
                case 'oci':
                case 'pgsql':
                    return "SELECT $this->dataCol, $this->lifetimeCol FROM $this->table WHERE $this->idCol = :id FOR UPDATE";
                case 'sqlsrv':
                    return "SELECT $this->dataCol, $this->lifetimeCol FROM $this->table WITH (UPDLOCK, ROWLOCK) WHERE $this->idCol = :id";
                case 'sqlite':
                    // we already locked when starting transaction
                    break;
                default:
                    throw new \DomainException(\sprintf('Transactional locks are currently not implemented for PDO driver "%s".', $this->driver));
            }
        }

        return "SELECT $this->dataCol, $this->lifetimeCol FROM $this->table WHERE $this->idCol = :id";
    }

    /**
     * Returns an insert statement supported by the database for writing session data.
     */
    private function getInsertStatement(#[\SensitiveParameter] string $sessionId, string $sessionData, int $maxlifetime): \PDOStatement
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $data = null;
            /** @var string|null $sql */
            $sql = null;
            $stmt = null;
            $state = [&$sql];
            $calls = [
                'driver' => fn () => $this->driver,
                'field' => fn ($name) => "{$this->$name}",
                'stream_open' => static function () use (&$data) { $data = fopen('php://memory', 'r+'); },
                'stream_write' => static function () use (&$data, &$sessionData) { fwrite($data, $sessionData); },
                'stream_rewind' => static function () use (&$data) { rewind($data); },
                'prepare' => function () use (&$stmt, &$sql) { $stmt = $this->pdo->prepare($sql); },
                'id' => static function ($parameter) use (&$stmt, &$sessionId) { $stmt->bindParam($parameter, $sessionId, \PDO::PARAM_STR); },
                'data' => static function ($parameter) use (&$stmt, &$data) { $stmt->bindParam($parameter, $data, \PDO::PARAM_LOB); },
                'expiry' => static function ($parameter) use (&$stmt, &$maxlifetime) { $stmt->bindValue($parameter, time() + $maxlifetime, \PDO::PARAM_INT); },
                'time' => static function ($parameter) use (&$stmt) { $stmt->bindValue($parameter, time(), \PDO::PARAM_INT); },
                'result' => static function () use (&$stmt) { return $stmt; },
                'raw' => static function () use (&$data, &$sessionData) { $data = $sessionData; },
            ];
            try {
                return symfony_rust_pdo_statement_insert([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($sessionId);
                } finally {
                    try {
                        unset($sessionData);
                    } finally {
                        try {
                            unset($maxlifetime);
                        } finally {
                            try {
                                unset($data);
                            } finally {
                                try {
                                    unset($sql);
                                } finally {
                                    unset($stmt);
                                }
                            }
                        }
                    }
                }
            }
        }

        switch ($this->driver) {
            case 'oci':
                $data = fopen('php://memory', 'r+');
                fwrite($data, $sessionData);
                rewind($data);
                $sql = "INSERT INTO $this->table ($this->idCol, $this->dataCol, $this->lifetimeCol, $this->timeCol) VALUES (:id, EMPTY_BLOB(), :expiry, :time) RETURNING $this->dataCol into :data";
                break;
            case 'sqlsrv':
                $data = fopen('php://memory', 'r+');
                fwrite($data, $sessionData);
                rewind($data);
                $sql = "INSERT INTO $this->table ($this->idCol, $this->dataCol, $this->lifetimeCol, $this->timeCol) VALUES (:id, :data, :expiry, :time)";
                break;
            default:
                $data = $sessionData;
                $sql = "INSERT INTO $this->table ($this->idCol, $this->dataCol, $this->lifetimeCol, $this->timeCol) VALUES (:id, :data, :expiry, :time)";
                break;
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindParam(':id', $sessionId, \PDO::PARAM_STR);
        $stmt->bindParam(':data', $data, \PDO::PARAM_LOB);
        $stmt->bindValue(':expiry', time() + $maxlifetime, \PDO::PARAM_INT);
        $stmt->bindValue(':time', time(), \PDO::PARAM_INT);

        return $stmt;
    }

    /**
     * Returns an update statement supported by the database for writing session data.
     */
    private function getUpdateStatement(#[\SensitiveParameter] string $sessionId, string $sessionData, int $maxlifetime): \PDOStatement
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $data = null;
            /** @var string|null $sql */
            $sql = null;
            $stmt = null;
            $state = [&$sql];
            $calls = [
                'driver' => fn () => $this->driver,
                'field' => fn ($name) => "{$this->$name}",
                'stream_open' => static function () use (&$data) { $data = fopen('php://memory', 'r+'); },
                'stream_write' => static function () use (&$data, &$sessionData) { fwrite($data, $sessionData); },
                'stream_rewind' => static function () use (&$data) { rewind($data); },
                'prepare' => function () use (&$stmt, &$sql) { $stmt = $this->pdo->prepare($sql); },
                'id' => static function ($parameter) use (&$stmt, &$sessionId) { $stmt->bindParam($parameter, $sessionId, \PDO::PARAM_STR); },
                'data' => static function ($parameter) use (&$stmt, &$data) { $stmt->bindParam($parameter, $data, \PDO::PARAM_LOB); },
                'expiry' => static function ($parameter) use (&$stmt, &$maxlifetime) { $stmt->bindValue($parameter, time() + $maxlifetime, \PDO::PARAM_INT); },
                'time' => static function ($parameter) use (&$stmt) { $stmt->bindValue($parameter, time(), \PDO::PARAM_INT); },
                'result' => static function () use (&$stmt) { return $stmt; },
                'raw' => static function () use (&$data, &$sessionData) { $data = $sessionData; },
            ];
            try {
                return symfony_rust_pdo_statement_update([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($sessionId);
                } finally {
                    try {
                        unset($sessionData);
                    } finally {
                        try {
                            unset($maxlifetime);
                        } finally {
                            try {
                                unset($data);
                            } finally {
                                try {
                                    unset($sql);
                                } finally {
                                    unset($stmt);
                                }
                            }
                        }
                    }
                }
            }
        }

        switch ($this->driver) {
            case 'oci':
                $data = fopen('php://memory', 'r+');
                fwrite($data, $sessionData);
                rewind($data);
                $sql = "UPDATE $this->table SET $this->dataCol = EMPTY_BLOB(), $this->lifetimeCol = :expiry, $this->timeCol = :time WHERE $this->idCol = :id RETURNING $this->dataCol into :data";
                break;
            case 'sqlsrv':
                $data = fopen('php://memory', 'r+');
                fwrite($data, $sessionData);
                rewind($data);
                $sql = "UPDATE $this->table SET $this->dataCol = :data, $this->lifetimeCol = :expiry, $this->timeCol = :time WHERE $this->idCol = :id";
                break;
            default:
                $data = $sessionData;
                $sql = "UPDATE $this->table SET $this->dataCol = :data, $this->lifetimeCol = :expiry, $this->timeCol = :time WHERE $this->idCol = :id";
                break;
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindParam(':id', $sessionId, \PDO::PARAM_STR);
        $stmt->bindParam(':data', $data, \PDO::PARAM_LOB);
        $stmt->bindValue(':expiry', time() + $maxlifetime, \PDO::PARAM_INT);
        $stmt->bindValue(':time', time(), \PDO::PARAM_INT);

        return $stmt;
    }

    /**
     * Returns a merge/upsert (i.e. insert or update) statement when supported by the database for writing session data.
     */
    private function getMergeStatement(#[\SensitiveParameter] string $sessionId, string $data, int $maxlifetime): ?\PDOStatement
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            /** @var string|null $mergeSql */
            $mergeSql = null;
            $mergeStmt = null;
            $dataStream = null;
            $state = [&$mergeSql];
            $calls = [
                'driver' => fn () => $this->driver,
                'field' => fn ($name) => "{$this->$name}",
                'stream_open' => static function () use (&$dataStream) { $dataStream = fopen('php://memory', 'r+'); },
                'stream_write' => static function () use (&$dataStream, &$data) { fwrite($dataStream, $data); },
                'stream_rewind' => static function () use (&$dataStream) { rewind($dataStream); },
                'prepare' => function () use (&$mergeStmt, &$mergeSql) { $mergeStmt = $this->pdo->prepare($mergeSql); },
                'id' => static function ($parameter) use (&$mergeStmt, &$sessionId) { $mergeStmt->bindParam($parameter, $sessionId, \PDO::PARAM_STR); },
                'data' => static function ($parameter) use (&$mergeStmt, &$data) { $mergeStmt->bindParam($parameter, $data, \PDO::PARAM_LOB); },
                'expiry' => static function ($parameter) use (&$mergeStmt, &$maxlifetime) { $mergeStmt->bindValue($parameter, time() + $maxlifetime, \PDO::PARAM_INT); },
                'time' => static function ($parameter) use (&$mergeStmt) { $mergeStmt->bindValue($parameter, time(), \PDO::PARAM_INT); },
                'result' => static function () use (&$mergeStmt) { return $mergeStmt; },
                'sqlsrv_version' => fn () => version_compare($this->pdo->getAttribute(\PDO::ATTR_SERVER_VERSION), '10', '>='),
                'pgsql_version' => fn () => version_compare($this->pdo->getAttribute(\PDO::ATTR_SERVER_VERSION), '9.5', '>='),
                'stream' => static function ($parameter) use (&$mergeStmt, &$dataStream) { $mergeStmt->bindParam($parameter, $dataStream, \PDO::PARAM_LOB); },
            ];
            try {
                return symfony_rust_pdo_statement_merge([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($sessionId);
                } finally {
                    try {
                        unset($data);
                    } finally {
                        try {
                            unset($maxlifetime);
                        } finally {
                            try {
                                unset($mergeSql);
                            } finally {
                                try {
                                    unset($mergeStmt);
                                } finally {
                                    unset($dataStream);
                                }
                            }
                        }
                    }
                }
            }
        }

        switch (true) {
            case 'mysql' === $this->driver:
                $mergeSql = "INSERT INTO $this->table ($this->idCol, $this->dataCol, $this->lifetimeCol, $this->timeCol) VALUES (:id, :data, :expiry, :time) ".
                    "ON DUPLICATE KEY UPDATE $this->dataCol = VALUES($this->dataCol), $this->lifetimeCol = VALUES($this->lifetimeCol), $this->timeCol = VALUES($this->timeCol)";
                break;
            case 'sqlsrv' === $this->driver && version_compare($this->pdo->getAttribute(\PDO::ATTR_SERVER_VERSION), '10', '>='):
                // MERGE is only available since SQL Server 2008 and must be terminated by semicolon
                // It also requires HOLDLOCK according to https://weblogs.sqlteam.com/dang/2009/01/31/upsert-race-condition-with-merge/
                $mergeSql = "MERGE INTO $this->table WITH (HOLDLOCK) USING (SELECT 1 AS dummy) AS src ON ($this->idCol = ?) ".
                    "WHEN NOT MATCHED THEN INSERT ($this->idCol, $this->dataCol, $this->lifetimeCol, $this->timeCol) VALUES (?, ?, ?, ?) ".
                    "WHEN MATCHED THEN UPDATE SET $this->dataCol = ?, $this->lifetimeCol = ?, $this->timeCol = ?;";
                break;
            case 'sqlite' === $this->driver:
                $mergeSql = "INSERT OR REPLACE INTO $this->table ($this->idCol, $this->dataCol, $this->lifetimeCol, $this->timeCol) VALUES (:id, :data, :expiry, :time)";
                break;
            case 'pgsql' === $this->driver && version_compare($this->pdo->getAttribute(\PDO::ATTR_SERVER_VERSION), '9.5', '>='):
                $mergeSql = "INSERT INTO $this->table ($this->idCol, $this->dataCol, $this->lifetimeCol, $this->timeCol) VALUES (:id, :data, :expiry, :time) ".
                    "ON CONFLICT ($this->idCol) DO UPDATE SET ($this->dataCol, $this->lifetimeCol, $this->timeCol) = (EXCLUDED.$this->dataCol, EXCLUDED.$this->lifetimeCol, EXCLUDED.$this->timeCol)";
                break;
            default:
                // MERGE is not supported with LOBs: https://oracle.com/technetwork/articles/fuecks-lobs-095315.html
                return null;
        }

        $mergeStmt = $this->pdo->prepare($mergeSql);

        if ('sqlsrv' === $this->driver) {
            $dataStream = fopen('php://memory', 'r+');
            fwrite($dataStream, $data);
            rewind($dataStream);

            $mergeStmt->bindParam(1, $sessionId, \PDO::PARAM_STR);
            $mergeStmt->bindParam(2, $sessionId, \PDO::PARAM_STR);
            $mergeStmt->bindParam(3, $dataStream, \PDO::PARAM_LOB);
            $mergeStmt->bindValue(4, time() + $maxlifetime, \PDO::PARAM_INT);
            $mergeStmt->bindValue(5, time(), \PDO::PARAM_INT);
            $mergeStmt->bindParam(6, $dataStream, \PDO::PARAM_LOB);
            $mergeStmt->bindValue(7, time() + $maxlifetime, \PDO::PARAM_INT);
            $mergeStmt->bindValue(8, time(), \PDO::PARAM_INT);
        } else {
            $mergeStmt->bindParam(':id', $sessionId, \PDO::PARAM_STR);
            $mergeStmt->bindParam(':data', $data, \PDO::PARAM_LOB);
            $mergeStmt->bindValue(':expiry', time() + $maxlifetime, \PDO::PARAM_INT);
            $mergeStmt->bindValue(':time', time(), \PDO::PARAM_INT);
        }

        return $mergeStmt;
    }

    /**
     * Return a PDO instance.
     */
    public function clear(): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $fields = ['field' => fn ($name) => "{$this->$name}"];
            try {
                $this->getConnection()->exec(symfony_rust_pdo_mutation_sql(2, [&$fields]));
            } finally {
                $fields = [];
            }

            return;
        }

        $this->getConnection()->exec("DELETE FROM $this->table");
    }

    protected function getConnection(): \PDO
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $calls = [
                'connected' => fn () => isset($this->pdo),
                'connect' => function () { $this->connect($this->dsn ?: \ini_get('session.save_path')); },
                'value' => fn () => $this->pdo,
            ];
            try {
                return symfony_rust_pdo_connection_connection([&$calls]);
            } finally {
                $calls = [];
            }
        }

        if (!isset($this->pdo)) {
            $this->connect($this->dsn ?: \ini_get('session.save_path'));
        }

        return $this->pdo;
    }
}
