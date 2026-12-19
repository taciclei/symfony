<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Session\Storage\Handler\RedisSessionHandler;
use Symfony\Contracts\Service\ResetInterface;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
class RedisFpmClient extends Predis\Client implements ResetInterface
{
    public function __call($method, $arguments)
    {
        $GLOBALS['events'][] = $method;
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_redis_handler_')) {
                $GLOBALS['observed'][$frame['function']] = true;
            }
        }
        if ('unlink' === $method) {
            throw new LogicException('UNLINK unavailable.');
        }
        if ('failure' === $GLOBALS['mode'] && 'setEx' === $method) {
            throw new LogicException('Redis write refused.');
        }

        return parent::__call($method, $arguments);
    }

    public function reset(): void
    {
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if ('symfony_rust_redis_handler_shutdown' === $frame['function']) {
                $GLOBALS['observed'][$frame['function']] = true;
            }
        }
        $GLOBALS['events'][] = 'reset';
        $this->disconnect();
    }
}
$mode = $_SERVER['HTTP_X_CASE'];
$events = $observed = [];
[$host, $port] = explode(':', $_SERVER['SYMFONY_REDIS_HANDLER_HOST']);
$reader = new Predis\Client(['host' => $host, 'port' => $port]);
$client = new RedisFpmClient(['host' => $host, 'port' => $port]);
$handler = new RedisSessionHandler($client, ['prefix' => 'sessions:{shared}:', 'ttl' => static fn () => 180]);
ini_set('session.cache_limiter', '0');
ini_set('session.gc_probability', '0');
ini_set('session.use_strict_mode', '1');
session_name('REDISID');
session_set_cookie_params(['path' => '/redis', 'httponly' => true]);
if ('seed' === $mode) {
    $reader->set('foreign', 'keep');
    $reader->set('sessions:{shared}:spare', 'old');
}
if ('warm' === $mode) {
    $reader->expire('sessions:{shared}:'.($_COOKIE['REDISID'] ?? ''), 5);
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
$error = null;
try {
    if ('destroy' === $mode) {
        session_destroy();
    } else {
        session_write_close();
        if ('clear' === $mode) {
            $handler->clear();
        }
    }
} catch (LogicException $exception) {
    $error = $exception->getMessage();
}
$handler->shutdown();
$keys = $reader->keys('*');
sort($keys);
$rows = [];
foreach ($keys as $key) {
    $rows[$key] = $reader->get($key);
}
$ttl = $reader->ttl('sessions:{shared}:'.$id);
$native = array_keys($observed);
sort($native);
echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'observed' => $native, 'authoritative' => $loader->isClassMapAuthoritative(),
    'initial' => $initial, 'count' => $count, 'id' => $id, 'closed' => \PHP_SESSION_ACTIVE !== session_status(), 'events' => $events, 'rows' => $rows, 'ttl' => $ttl, 'error' => $error], \JSON_THROW_ON_ERROR);
