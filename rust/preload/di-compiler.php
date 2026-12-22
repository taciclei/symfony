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

// Include after the application's Composer loader in an OPcache preload
// script. Construct only the standard passes, without compiling services.
(new ContainerBuilder())->getCompilerPassConfig();
