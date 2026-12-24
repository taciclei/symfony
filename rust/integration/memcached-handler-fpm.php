<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Session\Storage\Handler\MemcachedSessionHandler;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
function memcached_fpm_event(string $operation): void
{
    $GLOBALS['events'][] = $operation;
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_memcached_handler_')) {
            $GLOBALS['observed'][$frame['function']] = true;
        }
    }
}
class MemcachedFpmClient extends Memcached
{
    public function get(string $key, ?callable $cache_cb = null, int $get_flags = 0): mixed
    {
        memcached_fpm_event('get');

        return parent::get($key, $cache_cb, $get_flags);
    }

    public function getResultCode(): int
    {
        memcached_fpm_event('code');

        return parent::getResultCode();
    }

    public function set(string $key, mixed $value, int $expiration = 0): bool
    {
        memcached_fpm_event('set');
        if ('failure' === $GLOBALS['mode']) {
            throw new LogicException('Memcached write refused.');
        }

        return parent::set($key, $value, $expiration);
    }

    public function touch(string $key, int $expiration = 0): bool
    {
        memcached_fpm_event('touch');

        return parent::touch($key, $expiration);
    }

    public function delete(string $key, int $time = 0): bool
    {
        memcached_fpm_event('delete');

        return parent::delete($key, $time);
    }

    public function quit(): bool
    {
        memcached_fpm_event('quit');

        return parent::quit();
    }
}
$mode = $_SERVER['HTTP_X_CASE'];
$events = $observed = [];
[$host, $port] = explode(':', $_SERVER['SYMFONY_MEMCACHED_HANDLER_HOST']);
$reader = new Memcached();
$reader->addServer($host, (int) $port);
$client = new MemcachedFpmClient();
$client->addServer($host, (int) $port);
$handler = new MemcachedSessionHandler($client, ['prefix' => 'sessions:', 'ttl' => static function () use ($mode) {
    memcached_fpm_event('ttl');

    return 'long' === $mode ? 2592100 : 180;
}]);
ini_set('session.cache_limiter', '0');
ini_set('session.gc_probability', '0');
ini_set('session.use_strict_mode', '1');
session_name('MEMCACHEDID');
session_set_cookie_params(['path' => '/memcached', 'httponly' => true]);
if ('seed' === $mode) {
    $reader->set('foreign', 'keep');
}
if ('warm' === $mode) {
    $reader->touch('sessions:'.($_COOKIE['MEMCACHEDID'] ?? ''), 5);
}
if ('missing' === $mode) {
    $reader->delete('sessions:'.($_COOKIE['MEMCACHEDID'] ?? ''));
}
session_set_save_handler($handler, true);
session_start();
$initial = $_SESSION['count'] ?? 0;
if ('regenerate' === $mode) {
    session_regenerate_id(true);
}
if (!in_array($mode, ['warm', 'destroy', 'empty'], true)) {
    $_SESSION['count'] = $initial + 1;
}
$count = $_SESSION['count'] ?? 0;
$id = session_id();
$error = null;
try {
    if ('destroy' === $mode) {
        session_destroy();
    } else {
        session_write_close();
    }
} catch (LogicException $exception) {
    $error = $exception->getMessage();
}
$stored = $reader->get('sessions:'.$id);
$foreign = $reader->get('foreign');
$native = array_keys($observed);
sort($native);
echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'observed' => $native, 'authoritative' => $loader->isClassMapAuthoritative(),
    'initial' => $initial, 'count' => $count, 'id' => $id, 'closed' => \PHP_SESSION_ACTIVE !== session_status(), 'events' => $events, 'stored' => $stored, 'foreign' => $foreign, 'error' => $error], \JSON_THROW_ON_ERROR);
