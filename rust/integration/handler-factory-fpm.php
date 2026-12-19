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
    function is_dir($path)
    {
        factory_fpm_observe();

        return ('is_dir')($path);
    }
    function unlink($path)
    {
        factory_fpm_observe();

        return ('unlink')($path);
    }
    function parse_url($url, $component = -1)
    {
        factory_fpm_observe();

        return ('parse_url')($url, $component);
    }
}

namespace {
    use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;
    use Symfony\Component\HttpFoundation\Session\Storage\Handler\SessionHandlerFactory;

    $loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
    function factory_fpm_observe(): void
    {
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if ('symfony_rust_handler_factory_create' === $frame['function']) {
                $GLOBALS['factory_native'] = true;
            }
            if ('symfony_rust_native_file_construct' === $frame['function']) {
                $GLOBALS['file_native'] = true;
            }
            if ('symfony_rust_native_file_clear' === $frame['function']) {
                $GLOBALS['clear_native'] = true;
            }
        }
    }
    class FactoryFpmPdo extends PDO
    {
        public function getAttribute(int $attribute): mixed
        {
            factory_fpm_observe();

            return parent::getAttribute($attribute);
        }
    }
    $lane = $_SERVER['HTTP_X_LANE'];
    $mode = $_SERVER['HTTP_X_CASE'];
    $path = $_SERVER['SYMFONY_HANDLER_FACTORY_PATH'];
    $factory_native = $file_native = $clear_native = false;
    $error = null;
    ini_set('session.cache_limiter', '0');
    ini_set('session.gc_probability', '0');
    ini_set('session.use_strict_mode', '1');
    session_name(match ($lane) {
        'files' => 'FACTORYID', 'dsn' => 'DSNID', default => 'OBJECTID',
    });
    session_set_cookie_params(['path' => '/factory', 'httponly' => true]);
    if ('files' === $lane) {
        if ('failure' === $mode) {
            file_put_contents($path.'/blocked', 'keep');
            $previous = ini_get('session.save_path');
            try {
                SessionHandlerFactory::createHandler('file://'.$path.'/blocked/child');
            } catch (RuntimeException $exception) {
                $error = ['class' => $exception::class, 'unchanged' => $previous === ini_get('session.save_path')];
            }
        }
        $handler = SessionHandlerFactory::createHandler('file://0;0600;'.$path);
    } else {
        $pdo = new FactoryFpmPdo('sqlite:'.$path.'/sessions.sqlite');
        $table = 'dsn' === $lane ? 'custom_sessions' : 'sessions';
        $handler = 'dsn' === $lane
            ? SessionHandlerFactory::createHandler('sqlite://localhost/'.$path.'/sessions.sqlite?db_table=custom_sessions&ttl=3600', ['db_table' => 'ignored', 'lock_mode' => PdoSessionHandler::LOCK_NONE])
            : SessionHandlerFactory::createHandler($pdo, ['db_table' => 'ignored', 'ttl' => 17]);
        if (!$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='$table'")->fetchColumn()) {
            $handler->createTable();
        }
    }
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
        if ('clear' === $mode) {
            $handler->clear();
        }
    }
    $rows = null;
    if ('files' !== $lane) {
        $rows = $pdo->query("SELECT sess_id, sess_data FROM $table ORDER BY sess_id")->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'factory' => $factory_native, 'files' => $file_native, 'clear' => $clear_native,
        'authoritative' => $loader->isClassMapAuthoritative(), 'initial' => $initial, 'count' => $count, 'id' => $id,
        'closed' => \PHP_SESSION_ACTIVE !== session_status(), 'rows' => $rows, 'error' => $error], \JSON_THROW_ON_ERROR);
}
