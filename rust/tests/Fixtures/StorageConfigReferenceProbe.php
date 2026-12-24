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
    function headers_sent()
    {
        return false;
    }
    function session_status()
    {
        return \PHP_SESSION_NONE;
    }
    function ini_set($name, &$value)
    {
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if ('symfony_rust_config_storage_options' === $frame['function']) {
                $GLOBALS['observed'] = true;
            }
        }
        $GLOBALS['events'][] = ['write', $name, \is_object($value) ? $value::class : $value];
        $GLOBALS['escaped'] = &$value;
        if ('typed' === $GLOBALS['mode']) {
            $GLOBALS['referenceHolder']->value = &$value;
        }
        if (str_starts_with($GLOBALS['mode'], 'throw')) {
            throw new \RuntimeException('Reference callback failed.');
        }
        if ('replace' === $GLOBALS['mode']) {
            $value = 'replacement';
        }
    }
}

namespace {
    use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

    require dirname(__DIR__, 3).'/vendor/autoload.php';
    class StorageConfigReferenceValue
    {
        public function __destruct()
        {
            $GLOBALS['events'][] = ['drop'];
        }
    }
    class StorageConfigReferenceHolder
    {
        public string $value = 'initial';
    }
    $mode = $argv[1];
    $referenceHolder = new StorageConfigReferenceHolder();
    $events = [];
    $observed = false;
    $error = null;
    ini_set('zend.exception_ignore_args', str_ends_with($mode, '-args') ? '0' : '1');
    $storage = (new ReflectionClass(NativeSessionStorage::class))->newInstanceWithoutConstructor();
    try {
        if (str_starts_with($mode, 'throw') || 'object' === $mode) {
            $storage->setOptions(['name' => new StorageConfigReferenceValue()]);
        } else {
            $storage->setOptions(['name' => 'SID', 'cookie_path' => '/kept']);
        }
    } catch (Throwable $exception) {
        $error = [$exception::class, $exception->getMessage()];
    }
    $observedValue = is_object($GLOBALS['escaped']) ? $GLOBALS['escaped']::class : $GLOBALS['escaped'];
    $before = $events;
    unset($exception);
    gc_collect_cycles();
    $afterException = $events;
    unset($GLOBALS['escaped']);
    gc_collect_cycles();
    echo json_encode(['native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'error' => $error, 'escaped' => $observedValue, 'events' => $before, 'after_exception' => $afterException, 'released' => $events], \JSON_THROW_ON_ERROR);
}
