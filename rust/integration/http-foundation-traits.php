<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Internal\RequestStackMethods;
use Symfony\Component\HttpFoundation\Internal\ResponseStatus;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
if (!(opcache_get_status(false)['opcache_enabled'] ?? false) || $native !== extension_loaded('symfony_rust')) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

foreach ([RequestStack::class => RequestStackMethods::class, Response::class => ResponseStatus::class] as $class => $trait) {
    if (!class_exists($class) || !trait_exists($trait, false) || $native !== (new ReflectionClass($trait))->isInternal()) {
        throw new RuntimeException('Unexpected trait origin.');
    }
}

// Simulate a loader that includes all component files after loading the classes.
require dirname(__DIR__, 2).'/src/Symfony/Component/HttpFoundation/Internal/RequestStackMethods.php';
require dirname(__DIR__, 2).'/src/Symfony/Component/HttpFoundation/Internal/ResponseStatus.php';
