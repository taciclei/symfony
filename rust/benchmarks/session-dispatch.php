<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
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
$factory = static fn () => $session;
$missing = new Request();
$empty = new RequestStack();
$absent = new RequestStack([$missing]);
$lazy = new Request();
$stack = new RequestStack([$lazy]);
$nested = new RequestStack([$missing, $lazy]);
$match = new Request(cookies: [$session->getName() => 'id']);
$other = new Request(cookies: ['other' => 'id']);
$nullCookie = new Request(cookies: [$session->getName() => null]);
$nullCookie->setSession($session);
$noCookies = new Request();
$noCookies->setSessionFactory(static fn () => throw new LogicException('Unexpected factory call.'));

$cases = [
    'factoryRequest' => [static function () use ($lazy, $factory) {
        $lazy->setSessionFactory($factory);

        return $lazy->getSession();
    }, $session],
    'factoryStack' => [static function () use ($lazy, $factory, $stack) {
        $lazy->setSessionFactory($factory);

        return $stack->getSession();
    }, $session],
    'factoryNested' => [static function () use ($lazy, $factory, $nested) {
        $lazy->setSessionFactory($factory);

        return $nested->getSession();
    }, $session],
    'factoryMatch' => [static function () use ($match, $factory) {
        $match->setSessionFactory($factory);

        return $match->hasPreviousSession();
    }, true],
    'factoryOther' => [static function () use ($other, $factory) {
        $other->setSessionFactory($factory);

        return $other->hasPreviousSession();
    }, false],
    'factoryDeferred' => [static fn () => $noCookies->hasPreviousSession(), false],
    'previousNullCookie' => [static fn () => $nullCookie->hasPreviousSession(), true],
    'missingRequestSession' => [static function () use ($missing) {
        try {
            return $missing->getSession();
        } catch (SessionNotFoundException $e) {
            return $e->getMessage();
        }
    }, 'Session has not been set.'],
    'missingStackSession' => [static function () use ($absent) {
        try {
            return $absent->getSession();
        } catch (SessionNotFoundException $e) {
            return $e->getMessage();
        }
    }, (new SessionNotFoundException())->getMessage()],
    'missingEmptySession' => [static function () use ($empty) {
        try {
            return $empty->getSession();
        } catch (SessionNotFoundException $e) {
            return $e->getMessage();
        }
    }, (new SessionNotFoundException())->getMessage()],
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
