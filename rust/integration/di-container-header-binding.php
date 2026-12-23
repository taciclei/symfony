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

require_once \dirname(__DIR__, 2).'/vendor/autoload.php';

use function explode as splitLines;
use function str_replace as replaceText;

// The first str_replace call is already being evaluated. Install a hook
// while the dumper builds its argument, before the second call resolves.
function explode(string $separator, string $string, int $limit = \PHP_INT_MAX): array
{
    if ("hello\n%s" === $string && !\function_exists(__NAMESPACE__.'\str_replace')) {
        function str_replace(string|array $search, string|array $replace, string|array $subject, ?int &$count = null): string|array
        {
            if (\is_string($search) && str_starts_with($search, '    private const ')) {
                $GLOBALS['calls'][] = $search;
            }

            return replaceText($search, $replace, $subject, $count);
        }
    }

    return splitLines($separator, $string, $limit);
}

if (('rust' === $argv[1]) !== \extension_loaded('symfony_rust') || \ini_get('opcache.enable_cli')) {
    throw new \LogicException('Unexpected header binding backend.');
}

for ($i = 0; $i < 16; ++$i) {
    $builder = new ContainerBuilder();
    $builder->setParameter('item', 'sku');
    $builder->deprecateParameter('item', 'shop/catalog', '1.0', $i ? 'update %s' : "hello\n%s");
    $builder->compile();
    $GLOBALS['calls'] = [];
    (new PhpDumper($builder))->dump(['debug' => false, 'build_time' => 1]);
    $expected ??= $GLOBALS['calls'];
    if (!$expected || $expected !== $GLOBALS['calls']) {
        throw new \LogicException('Lost a header replacement callback after binding.');
    }
}

echo "Container header binding checks passed.\n";
