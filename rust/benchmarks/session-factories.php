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
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    // Prepend only the pinned component. Both backends use the same dependencies.
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\HttpFoundation\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

foreach ([Request::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected component source for '.$class);
    }
}

$session = new Session(new MockArraySessionStorage());
$first = new class extends Request {};
$other = new class extends Request {};
$first->setSession($session);
$other->setSession($session);
$factory = static fn () => $session;
$reference = static function &() use (&$session) {
    return $session;
};

$cases = [
    'factoryInherited' => [static function () use ($first, $factory) {
        $first->setSessionFactory($factory);

        return $first->getSession();
    }, $session],
    'factoryInheritedReference' => [static function () use ($first, $reference) {
        $first->setSessionFactory($reference);

        return $first->getSession();
    }, $session],
    'factoryAlternating' => [static function () use ($first, $other, $factory) {
        $first->setSessionFactory($factory);
        $other->setSessionFactory($factory);

        return $first->getSession() === $other->getSession();
    }, true],
    'sessionAlternating' => [static fn () => $first->getSession() === $other->getSession(), true],
    'sessionAlternatingPresence' => [static fn () => $first->hasSession(true) && $other->hasSession(true), true],
];

$measurements = [];
foreach ($cases as $name => [$operation, $expected]) {
    for ($i = 0; $i < 100; ++$i) {
        if ($operation() !== $expected) {
            throw new LogicException('Unexpected warmup result for '.$name);
        }
    }

    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        if ($operation() !== $expected) {
            throw new LogicException('Unexpected result for '.$name);
        }
    }
    $measurements[$name] = (hrtime(true) - $start) / $iterations;
}

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
