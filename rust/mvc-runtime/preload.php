<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\Router;

require __DIR__.'/vendor/autoload.php';

class_exists(EventDispatcher::class);
class_exists(ContainerBuilder::class);
class_exists(HttpKernel::class);
class_exists(Router::class);
class_exists(CompiledUrlMatcherDumper::class);
