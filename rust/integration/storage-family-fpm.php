<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\NativeFileSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\MockFileSessionStorageFactory;
use Symfony\Component\HttpFoundation\Session\Storage\PhpBridgeSessionStorageFactory;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
function storage_family_fpm_event(string $name): void
{
    $GLOBALS['events'][] = $name;
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (preg_match('/^symfony_rust_(mock_|bridge_storage_|factory_storage_)/', $frame['function'])) {
            $GLOBALS['observed'] = true;
        }
    }
}
class StorageFamilyFpmBag extends AttributeBag
{
    public function initialize(array &$array): void
    {
        storage_family_fpm_event('initialize');
        if ('bridge-failure' === $GLOBALS['mode']) {
            throw new RuntimeException('Attach failed.');
        }
        parent::initialize($array);
    }

    public function clear(): mixed
    {
        storage_family_fpm_event('clear');

        return parent::clear();
    }
}
class StorageFamilyFpmFailure
{
    public function __serialize(): array
    {
        storage_family_fpm_event('serialize');
        throw new RuntimeException('Serialization failed.');
    }
}
class StorageFamilyFpmRequest extends Request
{
    public function isSecure(): bool
    {
        storage_family_fpm_event('https');

        return parent::isSecure();
    }
}
$mode = $_SERVER['HTTP_X_CASE'];
$events = [];
$observed = false;
$error = null;
$initial = null;
$oldExists = null;
$persisted = null;
$foreign = null;
$directory = $_SERVER['SYMFONY_STORAGE_FAMILY_PATH'];
$bag = new StorageFamilyFpmBag();
$before = [session_status(), session_id(), session_name(), ini_get('session.save_path')];
if (str_starts_with($mode, 'bridge-')) {
    session_name('BRIDGEID');
    session_cache_limiter('');
    ini_set('session.gc_probability', '0');
    $request = new StorageFamilyFpmRequest([], [], [], [], [], ['HTTPS' => 'on']);
    $storage = (new PhpBridgeSessionStorageFactory(new NativeFileSessionHandler($directory), null, true))->createStorage($request);
    $storage->registerBag($bag);
    session_start();
    $_SESSION['foreign'] = ($_SESSION['foreign'] ?? 0) + 1;
    try {
        $storage->start();
        $initial = $bag->get('count', 0);
        $bag->set('count', $initial + 1);
        if ('bridge-clear' === $mode) {
            $storage->clear();
        }
        $storage->save();
    } catch (RuntimeException $exception) {
        $error = $exception->getMessage();
        session_write_close();
    }
    $foreign = $_SESSION['foreign'];
    $id = $storage->getId();
    $exists = is_file($directory.'/sess_'.$id);
    $untouched = null;
} else {
    $storage = (new MockFileSessionStorageFactory($directory))->createStorage(null);
    $storage->registerBag($bag);
    if (isset($_SERVER['HTTP_X_SESSION_ID'])) {
        $storage->setId($_SERVER['HTTP_X_SESSION_ID']);
    }
    $storage->start();
    $initial = $bag->get('count', 0);
    $bag->set('count', $initial + 1);
    $oldId = $storage->getId();
    if (in_array($mode, ['mock-keep', 'mock-destroy'], true)) {
        $storage->regenerate('mock-destroy' === $mode);
        $oldExists = is_file($directory.'/'.$oldId.'.mocksess');
    }
    if ('mock-clear' === $mode) {
        $storage->clear();
    }
    if ('mock-failure' === $mode) {
        $bag->set('bad', new StorageFamilyFpmFailure());
    }
    try {
        $storage->save();
    } catch (RuntimeException $exception) {
        $error = $exception->getMessage();
    }
    $id = $storage->getId();
    $exists = is_file($directory.'/'.$id.'.mocksess');
    if ($exists) {
        $persisted = unserialize(file_get_contents($directory.'/'.$id.'.mocksess'))['_sf2_attributes']['count'] ?? 0;
    }
    $untouched = $before === [session_status(), session_id(), session_name(), ini_get('session.save_path')];
}
header('Content-Type: application/json');
echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'authoritative' => $loader->isClassMapAuthoritative(), 'id' => $id, 'initial' => $initial, 'count' => $bag->get('count', 0), 'events' => $events, 'error' => $error, 'exists' => $exists, 'old_exists' => $oldExists, 'persisted' => $persisted, 'foreign' => $foreign, 'untouched' => $untouched, 'started' => $storage->isStarted(), 'engine_closed' => \PHP_SESSION_NONE === session_status()], \JSON_THROW_ON_ERROR);
