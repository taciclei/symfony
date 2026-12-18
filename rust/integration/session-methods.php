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
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
$internal = $native && !ini_get('opcache.preload');
$request = new Request();
$stack = new RequestStack([$request]);
$stackGet = new ReflectionMethod($stack, 'getSession');
$has = new ReflectionMethod($request, 'hasSession');
$get = new ReflectionMethod($request, 'getSession');
if ($native !== extension_loaded('symfony_rust') || $get->isInternal() !== $internal || $has->isInternal() !== $internal
    || $stackGet->isInternal() !== $internal || SessionInterface::class !== (string) $stackGet->getReturnType()
    || SessionInterface::class !== (string) $get->getReturnType() || 0 !== $get->getNumberOfParameters()
    || 'bool' !== (string) $has->getReturnType() || 1 !== $has->getNumberOfParameters()
    || 'skipIfUninitialized' !== $has->getParameters()[0]->getName() || false !== $has->getParameters()[0]->getDefaultValue()) {
    throw new LogicException('Unexpected request session methods.');
}

for ($i = 0; $i < 2; ++$i) {
    require dirname(__DIR__, 2).'/src/Symfony/Component/HttpFoundation/Internal/RequestSessionMethods.php';
}

$first = new Session(new MockArraySessionStorage());
$second = new Session(new MockArraySessionStorage());
$calls = 0;
for ($i = 0; $i < 4096; ++$i) {
    $expected = $i % 2 ? $first : $second;
    $request->setSessionFactory(static function () use ($expected, &$calls) {
        ++$calls;

        return $expected;
    });
    if (!$request->hasSession() || $request->hasSession(skipIfUninitialized: true) || $calls !== $i
        || ($i % 2 ? $stack : $request)->getSession() !== $expected || !$request->hasSession(true)
        || $request->getSession() !== $expected || $stack->getSession() !== $expected
        || $calls !== $i + 1) {
        throw new LogicException('A session read changed factory timing or identity.');
    }
}
