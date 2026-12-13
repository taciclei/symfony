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
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionBagProxy;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
$mode = $_SERVER['HTTP_X_CASE'];
$reports = [];
$fail = $nested = false;
$error = null;
$storage = new NativeSessionStorage(['name' => 'PROXYID', 'save_path' => $_SERVER['SYMFONY_PROXY_PATH'], 'cache_limiter' => '', 'use_strict_mode' => true]);
$session = new Session($storage, null, null, static function () use (&$session, &$proxy, &$reports, &$fail, &$nested) {
    $index = $session->getUsageIndex();
    $native = (bool) array_filter(array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), static fn ($name) => str_starts_with($name, 'symfony_rust_proxy_'));
    $reports[] = [$index, func_num_args(), $native];
    if ($nested && 5 === $index) {
        $nested = false;
        $proxy->getBag();
    }
    if ($fail && 5 === $index) {
        throw new RuntimeException('Report failed.');
    }
});
$bag = new AttributeBag('probe');
$bag->setName('probe');
$session->registerBag($bag);
$session->start();
$proxy = $storage->getBag('probe');
$session->set('keep', true);
$initial = $bag->all();
$before = $session->getUsageIndex();
$index = &$session->getUsageIndex();
if ('seed' === $mode) {
    $proxy->getBag()->set('value', 1);
    $result = $bag->all();
} elseif ('read' === $mode) {
    $result = [$proxy->isEmpty(), $proxy->getBag()->get('value')];
} elseif ('suspended' === $mode) {
    $index = -2;
    $selected = $proxy->getBag();
    $paused = $index;
    $empty = $proxy->isEmpty();
    $resumed = $index;
    $proxy->getBag()->set('value', 2);
    $result = [$selected === $bag, $paused, $empty, $resumed];
} elseif ('reentrant' === $mode) {
    $nested = true;
    $proxy->getBag()->set('value', 3);
    $result = $bag->all();
} elseif ('throw' === $mode) {
    $fail = true;
    try {
        $proxy->getBag()->set('value', 4);
    } catch (RuntimeException $exception) {
        $error = $exception->getMessage();
    }
    $fail = false;
    $proxy->getBag()->set('after', true);
    $result = $bag->all();
} elseif ('absent' === $mode) {
    Closure::bind(static function ($proxy): void { unset($proxy->data['probe']); }, null, SessionBagProxy::class)($proxy);
    $result = $proxy->isEmpty();
} elseif ('rebind' === $mode) {
    $input = ['value' => 9];
    $proxy->initialize($input);
    $input['local'] = true;
    $result = [$proxy->getBag() === $bag, $bag->all(), $proxy->isEmpty()];
} else {
    $proxy->getBag()->set('value', 5);
    $result = $bag->all();
}
$active = $bag->all();
$stored = $_SESSION['probe'];
$identifier = $session->getId();
$session->save();
header('Content-Type: application/json');
echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'id' => $identifier, 'initial' => $initial, 'before' => $before, 'index' => $index, 'reports' => $reports, 'result' => $result, 'active' => $active, 'stored' => $stored, 'error' => $error, 'closed' => \PHP_SESSION_NONE === session_status()], \JSON_THROW_ON_ERROR);
