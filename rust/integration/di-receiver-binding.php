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

use function str_contains as containsText;
use function str_replace as replaceText;
use function str_starts_with as startsWithText;

require_once \dirname(__DIR__, 2).'/vendor/autoload.php';

function installReceiverChecks(): void
{
    function str_contains(string $text, string $part): bool
    {
        if (ReceiverBindingProbe::class === $text) {
            ++$GLOBALS['reads'];
        }

        return containsText($text, $part);
    }

    function str_starts_with(string $text, string $part): bool
    {
        if ('class' === $text) {
            ++$GLOBALS['env'];
        }

        return startsWithText($text, $part);
    }
}

function installReceiverText(): void
{
    function str_replace(string $needle, string $replacement, string $value): string
    {
        if ('literal' === $value) {
            ++$GLOBALS['quotes'];

            return 'custom';
        }

        return replaceText($needle, $replacement, $value);
    }
}

final class ReceiverBindingProbe
{
    public static function make(string $text): \stdClass
    {
        return (object) ['value' => $text];
    }
}

$late = 'late' === $argv[2];
$builder = new ContainerBuilder();
$builder->setParameter('class', ReceiverBindingProbe::class);
$definition = $builder->register('probe', \stdClass::class)
    ->setShared(false)
    ->setArguments(['literal'])
    ->setFactory(['%class%', 'make']);
if ($late) {
    $builder->get('probe');
    $builder->get('probe');
}
if ('text' !== $argv[2]) {
    installReceiverChecks();
}
installReceiverText();
$reads = $env = $quotes = 0;
foreach (['%class%', ReceiverBindingProbe::class, '%class%', ReceiverBindingProbe::class] as $name) {
    $definition->setFactory([$name, 'make']);
    if (($late ? 'literal' : 'custom') !== $builder->get('probe')->value) {
        throw new \LogicException('Wrong argument binding.');
    }
}
$expected = 'early' === $argv[2] ? [4, 2, 4] : [0, 0, $late ? 0 : 4];
if ($expected !== [$reads, $env, $quotes]) {
    throw new \LogicException("Unexpected callback counts $reads, $env, $quotes.");
}

echo "Receiver binding checks passed ($argv[2]).\n";
