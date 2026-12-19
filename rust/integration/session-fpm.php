<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
$mode = $_SERVER['HTTP_X_CASE'];
$reports = [];
$error = null;
$nested = $fail = false;
$storage = new NativeSessionStorage(['name' => 'SESSIONID', 'save_path' => $_SERVER['SYMFONY_SESSION_PATH'], 'cache_limiter' => '', 'use_strict_mode' => true]);
$session = new Session($storage, null, null, static function () use (&$session, &$reports, &$nested, &$fail) {
    $direct = (bool) array_filter(array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), static fn ($name) => in_array($name, ['symfony_rust_session_empty', 'symfony_rust_session_metadata'], true));
    $reports[] = [$session->getUsageIndex(), func_num_args(), $direct];
    if ($nested) {
        $nested = false;
        $session->getMetadataBag();
    }
    if ($fail) {
        throw new RuntimeException('Session report failed.');
    }
});
$beforeStart = $session->isEmpty();
$session->start();
$beforeId = $session->getId();
$bag = (new ReflectionProperty(Session::class, 'attributeBag'))->getValue($session);
$initial = $bag->all();
$index = &$session->getUsageIndex();
if ('seed' === $mode) {
    $result = $session->isEmpty();
    $session->set('value', 1);
    $session->getFlashBag()->add('notice', 'ready');
} elseif ('read' === $mode) {
    $result = [$session->get('value'), $session->isEmpty(), $session->getMetadataBag() === $storage->getMetadataBag(), count($session), iterator_to_array($session)];
} elseif ('suspended' === $mode) {
    $index = -2;
    $result = [$session->isEmpty(), $index, $session->getMetadataBag() === $storage->getMetadataBag(), $index];
} elseif ('nested' === $mode) {
    $nested = true;
    $result = $session->isEmpty();
} elseif ('throw' === $mode) {
    $fail = true;
    try {
        $session->getMetadataBag();
    } catch (RuntimeException $exception) {
        $error = $exception->getMessage();
    }
    $fail = false;
    $session->set('after', true);
    $result = $session->isEmpty();
} elseif ('invalidate' === $mode) {
    $result = [$session->invalidate(120), $session->isEmpty()];
    $session->set('value', 2);
} elseif ('clear' === $mode) {
    $session->clear();
    $session->getFlashBag()->clear();
    $result = $session->isEmpty();
    $session->set('keep', true);
} else {
    $result = [$session->all(), $session->getFlashBag()->all(), $session->isEmpty()];
}
$active = $bag->all();
$identifier = $session->getId();
$session->save();
header('Content-Type: application/json');
echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'id' => $identifier, 'changed' => $identifier !== $beforeId, 'initial' => $initial, 'before' => $beforeStart, 'index' => $index, 'reports' => $reports, 'result' => $result, 'active' => $active, 'error' => $error, 'closed' => \PHP_SESSION_NONE === session_status()], \JSON_THROW_ON_ERROR);
