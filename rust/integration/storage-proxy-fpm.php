<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage\Proxy {
    function session_status()
    {
        storage_proxy_fpm_event('status');

        return ('session_status')();
    }
    function session_create_id()
    {
        storage_proxy_fpm_event('create');

        return ('session_create_id')();
    }
}

namespace {
    use Symfony\Component\HttpFoundation\Session\Storage\Proxy\SessionHandlerProxy;

    $loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
    function storage_proxy_fpm_event(string $name): void
    {
        $GLOBALS['events'][] = $name;
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_handler_proxy_')) {
                $GLOBALS['observed'] = true;
            }
        }
    }
    class StorageProxyFpmHandler extends SessionHandler
    {
        public function open(string $path, string $name): bool
        {
            storage_proxy_fpm_event('open');

            return parent::open($path, $name);
        }

        public function close(): bool
        {
            storage_proxy_fpm_event('close');

            return parent::close();
        }

        public function read(string $id): string|false
        {
            storage_proxy_fpm_event('read');

            return parent::read($id);
        }

        public function write(string $id, string $data): bool
        {
            storage_proxy_fpm_event('write');

            return parent::write($id, $data);
        }

        public function destroy(string $id): bool
        {
            storage_proxy_fpm_event('destroy');

            return parent::destroy($id);
        }
    }
    class StorageProxyFpmUpdater extends StorageProxyFpmHandler implements SessionUpdateTimestampHandlerInterface
    {
        public function validateId(string $id): bool
        {
            storage_proxy_fpm_event('validate');

            return is_file(session_save_path().'/sess_'.$id);
        }

        public function updateTimestamp(string $id, string $data): bool
        {
            storage_proxy_fpm_event('update');
            if ('failure' === $GLOBALS['mode']) {
                parent::close();
                throw new RuntimeException('Timestamp refused.');
            }

            return touch(session_save_path().'/sess_'.$id);
        }
    }
    class StorageProxyFpmProxy extends SessionHandlerProxy
    {
        public function write(#[SensitiveParameter] string $id, string $data): bool
        {
            storage_proxy_fpm_event('virtual-write');

            return parent::write($id, $data);
        }
    }
    $mode = $_SERVER['HTTP_X_CASE'];
    $events = [];
    $observed = false;
    $error = null;
    $guards = [];
    ini_set('session.save_path', $_SERVER['SYMFONY_STORAGE_PROXY_PATH']);
    ini_set('session.gc_probability', '0');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.lazy_write', '1');
    session_set_cookie_params(['path' => '/proxy']);
    $proxy = new StorageProxyFpmProxy('fallback' === $mode ? new StorageProxyFpmHandler() : new StorageProxyFpmUpdater());
    $proxy->setName('PROXYID');
    if (isset($_COOKIE['PROXYID'])) {
        $proxy->setId($_COOKIE['PROXYID']);
    }
    session_set_save_handler($proxy, true);
    session_start();
    $initial = $_SESSION['count'] ?? 0;
    if (!in_array($mode, ['unchanged', 'fallback', 'failure'], true)) {
        $_SESSION['count'] = $initial + 1;
    }
    foreach (['setId', 'setName'] as $method) {
        try {
            $proxy->$method('blocked');
        } catch (LogicException $exception) {
            $guards[] = $exception->getMessage();
        }
    }
    if ('regenerate' === $mode) {
        session_regenerate_id(true);
    }
    $id = $proxy->getId();
    $count = $_SESSION['count'];
    try {
        session_write_close();
    } catch (RuntimeException $exception) {
        $error = $exception->getMessage();
    }
    header('Content-Type: application/json');
    echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'authoritative' => $loader->isClassMapAuthoritative(), 'id' => $id, 'initial' => $initial, 'count' => $count, 'events' => $events, 'guards' => $guards, 'error' => $error, 'closed' => \PHP_SESSION_NONE === session_status()], \JSON_THROW_ON_ERROR);
}
