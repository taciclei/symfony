<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\PriorityTaggedServiceTrait;

require __DIR__.'/tagged-services-preload.php';

trait_exists(PriorityTaggedServiceTrait::class);
