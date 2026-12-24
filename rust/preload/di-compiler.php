<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\AddBehaviorDescribingTagsPass;
use Symfony\Component\DependencyInjection\Compiler\ResettableServicePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

// Include after the application's Composer loader in an OPcache preload
// script. Construct only the standard passes, without compiling services.
(new ContainerBuilder())->getCompilerPassConfig();

// ServicesBundle registers these passes separately. Load their argument types
// without constructing application services or invoking the passes.
class_exists(AddBehaviorDescribingTagsPass::class);
class_exists(ResettableServicePass::class);
class_exists(Reference::class);
class_exists(IteratorArgument::class);
