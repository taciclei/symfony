<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\ParameterBag;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Parameter;

require_once \dirname(__DIR__, 2).'/vendor/autoload.php';

$late = 'late' === $argv[2];
$builder = new ContainerBuilder();
$builder->setParameter('label', 'value');
$arguments = [new Parameter('label')];
if ($late && ['value'] !== $builder->resolveServices($arguments)) {
    throw new \LogicException('Initial parameter read failed.');
}

function installOverride(): void
{
    function str_starts_with(string $name, string $prefix): bool
    {
        if ('label' === $name) {
            ++$GLOBALS['reads'];
        }

        return 0 === strncmp($name, $prefix, \strlen($prefix));
    }
}

$reads = 0;
installOverride();
for ($i = 0; $i < 2; ++$i) {
    if (['value'] !== $builder->resolveServices($arguments)) {
        throw new \LogicException('Unexpected parameter.');
    }
}
if (($late ? 0 : 2) !== $reads) {
    throw new \LogicException('The first PHP call must bind the parameter bag namespace.');
}

echo "Runtime binding checks passed ($argv[2]).\n";
