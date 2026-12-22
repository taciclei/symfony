<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\AttributeAutoconfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\RegisterAutoconfigureAttributesPass;

require __DIR__.'/autoconfiguration-preload.php';

class_exists(AttributeAutoconfigurationPass::class);
class_exists(RegisterAutoconfigureAttributesPass::class);
