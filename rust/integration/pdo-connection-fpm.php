<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage\Handler {
    function preg_replace($pattern, $replacement, $subject)
    {
        pdo_connection_fpm_event('url');

        return ('preg_replace')($pattern, $replacement, $subject);
    }
}

namespace {
    use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

    $loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
    function pdo_connection_fpm_event(string $name): void
    {
        $GLOBALS['events'][] = $name;
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_pdo_connection_')) {
                $GLOBALS['observed'][$frame['function']] = true;
            }
        }
    }
    class PdoConnectionFpmClient extends PDO
    {
        public function getAttribute(int $attribute): mixed
        {
            pdo_connection_fpm_event('attribute');

            return parent::getAttribute($attribute);
        }
    }
    class PdoConnectionFpmHandler extends PdoSessionHandler
    {
        public function connection(): PDO
        {
            return $this->getConnection();
        }

        public function __isset(string $name): bool
        {
            pdo_connection_fpm_event('isset');

            return false;
        }
    }
    $mode = $_SERVER['HTTP_X_CASE'];
    $directory = $_SERVER['SYMFONY_PDO_CONNECTION_DIR'];
    $dsn = 'sqlite:'.$directory.'/sessions.db';
    $url = 'sqlite://localhost/'.$directory.'/sessions.db';
    $reader = new PDO($dsn);
    if ('seed' === $mode) {
        (new PdoSessionHandler($reader, ['db_table' => 'tenant_sessions']))->createTable();
    }
    $events = $observed = [];
    $error = null;
    if ('bad-url' === $mode) {
        try {
            new PdoConnectionFpmHandler('oracle://user:secret@localhost/db');
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        }
    }
    if ('failure' === $mode) {
        $failed = new PdoConnectionFpmHandler();
        try {
            $failed->open('unknown-driver:missing', 'PDOID');
        } catch (PDOException $exception) {
            $error = $exception->getMessage();
        }
    }
    $connection = 'existing' === $mode ? new PdoConnectionFpmClient($dsn) : ('save-path' === $mode ? null : $url);
    $handler = new PdoConnectionFpmHandler($connection, ['db_table' => 'tenant_sessions', 'ttl' => 180]);
    if ('existing' !== $mode) {
        Closure::bind(static function ($handler) { unset($handler->pdo); }, null, PdoSessionHandler::class)($handler);
    }
    $same = null;
    if ('probe' === $mode) {
        $same = $handler->connection() === $handler->connection();
    }
    ini_set('session.save_path', $dsn);
    ini_set('session.cache_limiter', '0');
    ini_set('session.gc_probability', '0');
    ini_set('session.use_strict_mode', '1');
    session_name('PDOCONNECTIONID');
    session_set_cookie_params(['path' => '/pdo', 'httponly' => true]);
    session_set_save_handler($handler, true);
    session_start();
    $initial = $_SESSION['count'] ?? 0;
    if ('regenerate' === $mode) {
        session_regenerate_id(true);
    }
    if (!in_array($mode, ['warm', 'destroy'], true)) {
        $_SESSION['count'] = $initial + 1;
    }
    $count = $_SESSION['count'];
    $id = session_id();
    if ('destroy' === $mode) {
        session_destroy();
    } else {
        session_write_close();
    }
    $connected = new ReflectionProperty(PdoSessionHandler::class, 'pdo')->isInitialized($handler);
    $rows = $reader->query('SELECT sess_id, sess_data FROM tenant_sessions ORDER BY sess_id')->fetchAll(PDO::FETCH_KEY_PAIR);
    $native = array_keys($observed);
    sort($native);
    echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'observed' => $native, 'authoritative' => $loader->isClassMapAuthoritative(),
        'id' => $id, 'initial' => $initial, 'count' => $count, 'same' => $same, 'connected' => $connected,
        'closed' => \PHP_SESSION_ACTIVE !== session_status(), 'events' => $events, 'rows' => (object) $rows, 'error' => $error], \JSON_THROW_ON_ERROR);
}
