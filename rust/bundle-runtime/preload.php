<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\AbstractRecursivePass;
use Symfony\Component\DependencyInjection\Compiler\AutowireRequiredMethodsPass;
use Symfony\Component\DependencyInjection\Compiler\AutowireRequiredPropertiesPass;

require __DIR__.'/vendor/autoload.php';

foreach ([AbstractRecursivePass::class, AutowireRequiredMethodsPass::class, AutowireRequiredPropertiesPass::class] as $pass) {
    if (!class_exists($pass)) {
        throw new RuntimeException('Missing compiler pass '.$pass);
    }
}
