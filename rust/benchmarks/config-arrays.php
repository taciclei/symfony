<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Config\Definition\ArrayNode;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

if (!str_starts_with((new ReflectionClass(ArrayNode::class))->getFileName(), $directory.'/')) {
    throw new RuntimeException('Unexpected ArrayNode source.');
}

$results = [];
$cases = ['empty', 'absent', 'misses', 'scalar', 'list', 'map', 'wrap', 'plural', 'chain', 'many', 'normalize', 'merge empty', 'merge single', 'merge new', 'merge existing', 'merge auto', 'merge mixed', 'merge public'];
foreach ($cases as $case) {
    $node = new class('root') extends ArrayNode {
        public function xml(array $input): array
        {
            return $this->remapXml($input);
        }

        public function combine(array $left, array $right): array
        {
            return $this->mergeValues($left, $right);
        }
    };
    $node->setIgnoreExtraKeys(true, false);
    $node->setAttribute('auto_enable', 'merge auto' === $case);
    $left = ['name' => 'alpha'];
    $right = match ($case) {
        'scalar', 'normalize', 'chain', 'merge single', 'merge auto' => ['item' => 'alpha'],
        'list' => ['item' => [2, 3]],
        'map' => ['item' => ['key' => 2]],
        'wrap' => ['item' => []],
        'plural' => ['item' => 'unused', 'items' => ['beta']],
        'absent', 'misses' => ['other' => 2],
        default => [],
    };
    $rules = match ($case) {
        'empty', 'misses', 'many' => [],
        'chain' => [['item', 'items'], ['items', 'children']],
        default => [['item', 'items']],
    };
    for ($i = 0; $i < 24; ++$i) {
        if ('many' === $case || 'misses' === $case) {
            $rules[] = ['field'.$i, 'fields'.$i];
        }
        if ('merge existing' === $case || ('merge mixed' === $case && $i % 2)) {
            $left['field'.$i] = $i;
        }
        if (in_array($case, ['many', 'merge new', 'merge existing', 'merge mixed', 'merge public'], true)) {
            $right['field'.$i] = 2 * $i;
        }
    }
    $node->setXmlRemappings($rules);
    $merging = str_starts_with($case, 'merge');
    $full = 'merge public' === $case || 'normalize' === $case;
    for ($i = -30; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        if ($merging) {
            $result = $full ? $node->merge($left, $right) : $node->combine($left, $right);
        } else {
            $result = $full ? $node->normalize($right) : $node->xml($right);
        }
        if (-1 === $i) {
            $expected = $result;
        }
    }
    $results['arrays '.$case] = (hrtime(true) - $start) / $iterations;
    if ($result !== $expected) {
        throw new LogicException('Unstable Config array handling.');
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
