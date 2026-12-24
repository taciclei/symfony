<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage {
    function session_register_shutdown()
    {
        storage_config_fpm_event('shutdown');

        return ('session_register_shutdown')();
    }
    function session_set_save_handler($handler, $shutdown)
    {
        $name = $handler->getHandler() instanceof \StorageConfigFpmReplacement ? 'second' : 'first';
        storage_config_fpm_event('register', [$name, $shutdown]);
        if ('registration-failure' === $GLOBALS['mode'] && 'second' === $name) {
            throw new \RuntimeException('Registration refused.');
        }

        return ('session_set_save_handler')($handler, $shutdown);
    }
}

namespace {
    use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
    use Symfony\Component\HttpFoundation\Session\Storage\Handler\NativeFileSessionHandler;
    use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

    $loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
    function storage_config_fpm_event(string $name, mixed $value = null): void
    {
        $GLOBALS['events'][] = [$name, $value];
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_config_storage_')) {
                $GLOBALS['observed'] = true;
            }
        }
    }
    class StorageConfigFpmHandler extends NativeFileSessionHandler
    {
        public function write(string $id, string $data): bool
        {
            storage_config_fpm_event('write', 'first');

            return parent::write($id, $data);
        }
    }
    class StorageConfigFpmReplacement implements SessionHandlerInterface
    {
        public function open(string $path, string $name): bool
        {
            throw new RuntimeException('The replacement must not be installed.');
        }

        public function close(): bool
        {
            return true;
        }

        public function read(string $id): string|false
        {
            return '';
        }

        public function write(string $id, string $data): bool
        {
            storage_config_fpm_event('write', 'second');

            return false;
        }

        public function destroy(string $id): bool
        {
            return true;
        }

        public function gc(int $lifetime): int|false
        {
            return 0;
        }
    }
    $mode = $_SERVER['HTTP_X_CASE'];
    $events = [];
    $observed = false;
    $error = null;
    $changed = false;
    $first = new StorageConfigFpmHandler($_SERVER['SYMFONY_STORAGE_CONFIG_PATH']);
    $options = ['name' => 'CONFID', 'cache_limiter' => '', 'cookie_path' => '/config', 'cookie_lifetime' => 81, 'cookie_secure' => 'auto', 'gc_probability' => 0];
    $storage = new NativeSessionStorage($options, $first);
    if ('double' === $mode) {
        $secondStorage = new NativeSessionStorage($options, $first);
    }
    $bag = new AttributeBag();
    $storage->registerBag($bag);
    if ('options-before' === $mode) {
        $storage->setOptions(['cookie_path' => '/changed', 'cookie_lifetime' => 99, 'cookie_secure' => 'auto', 'auto_start' => 1]);
    }
    if ('registration-failure' === $mode) {
        $replacement = new StorageConfigFpmReplacement();
        try {
            $storage->setSaveHandler($replacement);
        } catch (RuntimeException $exception) {
            $error = $exception->getMessage();
        }
        $changed = $storage->getSaveHandler()->getHandler() === $replacement;
    }
    $storage->start();
    if ('active-options' === $mode) {
        $storage->setOptions(['cookie_path' => '/ignored', 'cookie_lifetime' => 900, 'cookie_secure' => true]);
        $replacement = new StorageConfigFpmReplacement();
        $storage->setSaveHandler($replacement);
        $changed = $storage->getSaveHandler()->getHandler() === $replacement;
    }
    $initial = $bag->get('count', 0);
    $bag->set('count', $initial + 1);
    $identifier = $storage->getId();
    $params = session_get_cookie_params();
    $storage->save();
    header('Content-Type: application/json');
    echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'authoritative' => $loader->isClassMapAuthoritative(), 'id' => $identifier, 'initial' => $initial, 'count' => $bag->get('count'), 'events' => $events, 'error' => $error, 'changed' => $changed, 'options' => [$params['path'], $params['lifetime'], $params['secure'], ini_get('session.auto_start')], 'closed' => \PHP_SESSION_NONE === session_status() && !$storage->isStarted()], \JSON_THROW_ON_ERROR);
}
