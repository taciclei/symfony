<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Dumper;

use Symfony\Component\DependencyInjection\ContainerBuilder;

use function preg_match as matchPattern;
use function preg_replace_callback as replacePattern;
use function str_replace as replaceText;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

if (('rust' === $argv[1]) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected interpolation backend.');
}

function registerTextHooks(): void
{
    function preg_match($pattern, $subject, &$matches = null, ...$args)
    {
        $GLOBALS['events'][] = 'match';

        return matchPattern($pattern, $subject, $matches, ...$args);
    }

    function preg_replace_callback(...$args)
    {
        $GLOBALS['events'][] = 'replace';

        return replacePattern(...$args);
    }

    function str_replace(...$args)
    {
        $GLOBALS['events'][] = 'unescape';

        return replaceText(...$args);
    }
}

$builder = new class extends ContainerBuilder {
    public bool $duringExport = false;

    public function resolveEnvPlaceholders(mixed $value, string|bool|null $format = null, ?array &$usedEnvs = null): mixed
    {
        if ($this->duringExport) {
            $this->duringExport = false;
            registerTextHooks();
        }

        return parent::resolveEnvPlaceholders($value, $format, $usedEnvs);
    }
};
$builder->setParameter('count', 12);
$builder->compile();
$dumper = new PhpDumper($builder);
$dump = (fn (string $value) => $this->dumpValue($value))->bindTo($dumper, $dumper);

$GLOBALS['events'] = [];
if ('early' === $argv[2]) {
    registerTextHooks();
} elseif ('export' === $argv[2]) {
    $builder->duringExport = true;
}
if ("'first '.12.''" !== $dump('first %count%')) {
    throw new \LogicException('The first parameter was lost.');
}
if ('late' === $argv[2]) {
    registerTextHooks();
}
if ("'second %'" !== $dump('second %%') || '12' !== $dump('%count%')) {
    throw new \LogicException('Unexpected parameter after a namespace change.');
}
$expected = 'early' === $argv[2] ? ['match', 'replace', 'unescape', 'match', 'replace', 'unescape', 'match'] : [];
if ($expected !== $GLOBALS['events']) {
    throw new \LogicException('Unexpected order of interpolation hooks.');
}
