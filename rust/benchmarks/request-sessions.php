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
use Symfony\Component\HttpFoundation\RequestStack;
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

foreach ([Request::class, RequestStack::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected component source for '.$class);
    }
}

$session = new Session(new MockArraySessionStorage());
$empty = new Request();
$ready = new Request();
$ready->setSession($session);
$other = new Request();
$other->setSession(new Session(new MockArraySessionStorage()));
$missing = new Request(cookies: ['other' => 'id']);
$missing->setSession($session);
$cookie = new Request(cookies: [$session->getName() => 'id']);
$cookie->setSession($session);
$lazy = new Request();
$lazy->setSessionFactory(static fn () => throw new LogicException('Unexpected factory call.'));
$main = new RequestStack([$ready]);
$nested = new RequestStack([$other, $ready]);
$deep = new RequestStack([...array_fill(0, 31, $other), $ready]);

$cases = [
    'sessionAbsent' => [static fn () => $empty->hasSession(), false],
    'sessionPresent' => [static fn () => $ready->hasSession(), true],
    'sessionLazy' => [static fn () => $lazy->hasSession(), true],
    'sessionInitialized' => [static fn () => $ready->hasSession(true), true],
    'sessionDeferred' => [static fn () => $lazy->hasSession(true), false],
    'sessionGet' => [static fn () => $ready->getSession(), $session],
    'sessionMain' => [static fn () => $main->getSession(), $session],
    'sessionNested' => [static fn () => $nested->getSession(), $session],
    'sessionDeep' => [static fn () => $deep->getSession(), $session],
    'previousAbsent' => [static fn () => $empty->hasPreviousSession(), false],
    'previousNoCookie' => [static fn () => $lazy->hasPreviousSession(), false],
    'previousOther' => [static fn () => $missing->hasPreviousSession(), false],
    'previousMatch' => [static fn () => $cookie->hasPreviousSession(), true],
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
