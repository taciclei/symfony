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
    function session_start()
    {
        native_storage_event('start');

        return ('session_start')();
    }
    function session_id($id)
    {
        native_storage_event('new_id');

        return ('session_id')($id);
    }
    function session_regenerate_id($destroy)
    {
        native_storage_event('regenerate', $destroy);

        return ('session_regenerate_id')($destroy);
    }
}

namespace {
    use Psr\Clock\ClockInterface;
    use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
    use Symfony\Component\HttpFoundation\Session\Storage\Handler\NativeFileSessionHandler;
    use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
    use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

    $loader = require dirname(__DIR__, 2).'/vendor/autoload.php';

    function native_storage_event(string $name, mixed $value = null): void
    {
        $native = (bool) array_filter(array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), static fn ($function) => str_starts_with($function, 'symfony_rust_storage_'));
        $GLOBALS['events'][] = [$name, $value, $native];
    }

    class NativeStorageFpmClock implements ClockInterface
    {
        public function now(): DateTimeImmutable
        {
            return new DateTimeImmutable('@'.$GLOBALS['time']);
        }
    }

    class NativeStorageFpmMetadata extends MetadataBag
    {
        public function stampNew(?int $lifetime = null): void
        {
            native_storage_event('stamp', func_num_args());
            parent::stampNew($lifetime);
        }
    }

    class NativeStorageFpm extends NativeSessionStorage
    {
        public bool $failLoad = false;

        public function save(): void
        {
            native_storage_event('save');
            parent::save();
        }

        protected function loadSession(?array &$session = null): void
        {
            native_storage_event('load', $this->failLoad);
            if ($this->failLoad) {
                $this->failLoad = false;
                throw new RuntimeException('Bag loading failed.');
            }
            parent::loadSession($session);
        }
    }

    $mode = $_SERVER['HTTP_X_CASE'];
    $time = ['seed' => 100, 'read' => 200, 'keep' => 300, 'lifetime' => 400, 'load-failure' => 500, 'external' => 600, 'empty' => 700, 'invalid' => 800, 'recovery' => 900][$mode];
    $events = [];
    $storage = new NativeStorageFpm(['name' => 'NATIVEID', 'cache_limiter' => '', 'cookie_lifetime' => 73, 'cookie_path' => '/native', 'use_strict_mode' => true, 'gc_probability' => 0], new NativeFileSessionHandler($_SERVER['SYMFONY_NATIVE_STORAGE_PATH']), new NativeStorageFpmMetadata('_sf2_meta', 0, null, new NativeStorageFpmClock()));
    $bag = new AttributeBag();
    $storage->registerBag($bag);
    $error = $failed = null;
    if ('load-failure' === $mode) {
        $storage->failLoad = true;
    }
    if ('external' === $mode) {
        session_start();
    }
    try {
        $storage->start();
    } catch (RuntimeException $exception) {
        $error = $exception->getMessage();
        $failed = [$storage->isStarted(), session_status()];
        $storage->getBag('attributes');
    }
    $beforeId = $storage->getId();
    $initial = $bag->all();
    $bag->set('count', $bag->get('count', 0) + 1);
    $regenerated = null;
    if ('keep' === $mode) {
        $regenerated = $storage->regenerate(false);
    }
    if ('lifetime' === $mode) {
        $regenerated = $storage->regenerate(true, 120);
    }
    if ('empty' === $mode) {
        $storage->clear();
    }
    $storage->start();
    $final = $bag->all();
    $metadata = $_SESSION['_sf2_meta'];
    $identifier = $storage->getId();
    $storage->save();
    $stored = file_get_contents($_SERVER['SYMFONY_NATIVE_STORAGE_PATH'].'/sess_'.$identifier);
    header('Content-Type: application/json');
    echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'id' => $identifier, 'changed' => $beforeId !== $identifier, 'initial' => $initial, 'final' => $final, 'metadata' => $metadata, 'result' => $regenerated, 'error' => $error, 'failed' => $failed, 'events' => $events, 'lifetime' => (int) ini_get('session.cookie_lifetime'), 'old_file' => is_file($_SERVER['SYMFONY_NATIVE_STORAGE_PATH'].'/sess_'.$beforeId), 'empty' => '' === $stored, 'closed' => \PHP_SESSION_NONE === session_status() && !$storage->isStarted()], \JSON_THROW_ON_ERROR);
}
