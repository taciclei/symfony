<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Config\ConfigCache;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

require __DIR__.'/preload.php';

foreach ([ConfigCache::class, Container::class, ServiceLocator::class, Request::class, RequestStack::class, Response::class] as $class) {
    if (!class_exists($class)) {
        throw new RuntimeException('Missing class '.$class);
    }
}
