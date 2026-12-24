<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Config\Resource\ClassExistenceResource;
use Symfony\Component\Config\Resource\ReflectionClassResource;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\LazyProxy\PhpDumper\LazyServiceDumper;
use Symfony\Component\DependencyInjection\Variable;

// Load after the application's Composer loader, before the first dump.
// No services, application expressions or providers run during preload.
class_exists(ClassExistenceResource::class);
class_exists(ReflectionClassResource::class);
class_exists(Variable::class);
class_exists(ServiceLocatorArgument::class);
class_exists(LazyServiceDumper::class);
