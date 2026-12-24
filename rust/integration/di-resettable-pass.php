<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ServicesResetter;

use function str_starts_with as builtinStartsWith;
use function substr as builtinSubstring;
use function symfony_rust_reset_methods as resetMethods;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \function_exists('symfony_rust_reset_methods')) {
    throw new \LogicException('Unexpected reset backend.');
}

if ($native) {
    $declarations = [
        9 => ['method' => 'clear', 'on_invalid' => 'ignore', 'on_shutdown' => 'flag'],
        5 => ['method' => '??save', 'on_shutdown' => 'only'],
        7 => ['method' => "?\0\xff"],
        2 => ['method' => ''],
    ];
    $expected = [['clear', true, 'flag'], ['?save', true, 'only'], ["\0\xff", true, null], ['', false, null]];
    if ($expected !== resetMethods($declarations, true) || [] !== resetMethods([], true) || null !== resetMethods(1, true)) {
        throw new \LogicException('Unexpected reset tuples.');
    }
    if (null !== resetMethods($declarations, false) || null !== resetMethods([], 0)
        || [['reset', false, null]] !== resetMethods([['method' => 'reset']], false)) {
        throw new \LogicException('Only a prefixed name requires a bound substring function.');
    }
    $method = '?first';
    $invalid = 'ignore';
    $shutdown = 'flag';
    $row = ['method' => $method];
    $computed = new class implements \Stringable {
        public function __toString(): string
        {
            throw new \LogicException('Conversions belong in the original loop.');
        }
    };
    foreach ([
        [], null, ['method' => $computed], ['method' => 42], ['method' => null],
        ['method' => &$method], ['method' => 'x', 'on_invalid' => &$invalid],
        ['method' => 'x', 'on_shutdown' => &$shutdown], ['method' => 'x', 'on_shutdown' => 'Only'],
    ] as $invalidRow) {
        if (null !== resetMethods([['method' => 'valid'], $invalidRow], true)) {
            throw new \LogicException('Returning a partial list would duplicate tracking tags.');
        }
    }
    if (null !== resetMethods([&$row], true)) {
        throw new \LogicException('A previous callback can replace the row.');
    }
}

$builder = new ContainerBuilder();
$resetter = $builder->register('services_resetter', ServicesResetter::class)->setArguments([null, []]);
$service = $builder->register('reader')->addTag('kernel.reset', ['method' => 'clear']);
$pass = new ResettableServicePass();
$when = $argv[2] ?? null;
if ('early' !== $when) {
    if ('empty' === $when) {
        $service->setTags(['kernel.reset' => []]);
    } elseif ('both' === $when) {
        $service->addTag('kernel.reset', ['method' => '?close']);
    }
    $pass->process($builder);
}

$calls = [];
if (null !== $when) {
    function str_starts_with(string $name, string $prefix): bool
    {
        $GLOBALS['calls'][] = 'check';

        return builtinStartsWith($name, $prefix);
    }

    function substr(string $name, int $start): string
    {
        $GLOBALS['calls'][] = 'strip';

        return 'custom'.builtinSubstring($name, $start);
    }
}

$check = 'empty' === $when || 'early' === $when;
$strip = $check || 'plain' === $when;
$service->setTags(['kernel.reset' => [['method' => '?reset', 'on_shutdown' => 'only']]]);
$expected = ['reader' => [[$strip ? 'customreset' : 'reset', true, 'only']]];
for ($i = 0; $i < 4; ++$i) {
    $calls = [];
    $pass->process($builder);
    if ($expected !== $resetter->getArgument(1) || $calls !== ($check ? ['check', 'strip'] : ($strip ? ['strip'] : []))) {
        throw new \LogicException('Namespace functions must bind at their own first call.');
    }
}
