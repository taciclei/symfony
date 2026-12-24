<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection;

require_once \dirname(__DIR__, 2).'/vendor/autoload.php';

function installSetterOverrides(): void
{
    function array_values(array $values): array
    {
        ++$GLOBALS['lookups'];

        return [...$values];
    }
}

final class SetterBindingProbe
{
    public array $values = [];

    public function record(string $value): void
    {
        $this->values[] = $value;
    }
}

$late = 'late' === $argv[2];
$builder = new ContainerBuilder();
$builder->register('probe', SetterBindingProbe::class)
    ->setShared(false)
    ->addMethodCall('record', ['one'])
    ->addMethodCall('record', ['two']);
if ($late) {
    $builder->get('probe');
}
$lookups = 0;
$reads = 0;
if ('text' !== $argv[2]) {
    installSetterOverrides();
}
ParameterBag\installTextOverride();
for ($i = 0; $i < 3; ++$i) {
    if (['one', 'two'] !== $builder->get('probe')->values) {
        throw new \LogicException('Unexpected method order.');
    }
}
if (('early' === $argv[2] ? 12 : 0) !== $lookups || ($late ? 0 : 6) !== $reads) {
    throw new \LogicException("Unexpected call counts $lookups and $reads.");
}

echo "Runtime setter binding checks passed ($argv[2]).\n";

namespace Symfony\Component\DependencyInjection\ParameterBag;

use function str_contains as containsText;

function installTextOverride(): void
{
    function str_contains(string $name, string $needle): bool
    {
        if ('one' === $name || 'two' === $name) {
            ++$GLOBALS['reads'];
        }

        return containsText($name, $needle);
    }
}
