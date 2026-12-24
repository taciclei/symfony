<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\NativeFileSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';

function storage_bags_fpm_event(string $name, mixed $value = null): void
{
    $GLOBALS['events'][] = [$name, $value];
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_bag_storage_')) {
            $GLOBALS['observed'] = true;
        }
    }
}

class StorageBagsFpmBag extends AttributeBag
{
    public function initialize(array &$array): void
    {
        storage_bags_fpm_event('initialize');
        parent::initialize($array);
    }

    public function clear(): mixed
    {
        storage_bags_fpm_event('clear');

        return parent::clear();
    }
}
class StorageBagsFpmHandler extends NativeFileSessionHandler
{
    public function write(string $id, string $data): bool
    {
        storage_bags_fpm_event('write', array_keys($_SESSION));
        if ('write-failure' === $GLOBALS['mode']) {
            return false;
        }

        return parent::write($id, $data);
    }
}

$mode = $_SERVER['HTTP_X_CASE'];
$events = $warnings = [];
$observed = false;
$path = $_SERVER['SYMFONY_STORAGE_BAGS_PATH'];
$storage = new NativeSessionStorage(['name' => 'BAGSID', 'cache_limiter' => '', 'gc_probability' => 0, 'use_strict_mode' => true], new StorageBagsFpmHandler($path));
$bag = new StorageBagsFpmBag();
$empty = new AttributeBag('empty');
$empty->setName('empty');
$storage->registerBag($bag);
$storage->registerBag($empty);
set_error_handler(static function ($type, $message) use (&$warnings) {
    $warnings[] = [$type, $message];

    return true;
});
if ('external' === $mode) {
    session_start();
}
$attached = $storage->getBag('attributes') === $bag;
$initial = $bag->all();
$bag->set('count', $bag->get('count', 0) + 1);
if ('clear' === $mode) {
    $storage->clear();
}
$final = $bag->all();
$identifier = $storage->getId();
$storage->save();
$memory = array_keys($_SESSION);
$closed = !$storage->isStarted() && \PHP_SESSION_NONE === session_status();
$persisted = file_get_contents($path.'/sess_'.$identifier);
$bag->set('after', true);
$shared = isset($_SESSION['_sf2_attributes']['after']);
restore_error_handler();
header('Content-Type: application/json');
echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'authoritative' => $loader->isClassMapAuthoritative(), 'id' => $identifier, 'attached' => $attached, 'initial' => $initial, 'final' => $final, 'events' => $events, 'warnings' => $warnings, 'memory' => $memory, 'closed' => $closed, 'shared' => $shared, 'empty_file' => '' === $persisted], \JSON_THROW_ON_ERROR);
