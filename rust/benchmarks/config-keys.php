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
$cases = ['empty', 'single', 'rename', 'plain', 'dashes', 'mixed', 'collisions', 'packed', 'sparse', 'negative', 'binary', 'long', 'wrap', 'partition', 'xml', 'normalize'];
foreach ($cases as $case) {
    $node = new class('root') extends ArrayNode {
        public function prepare(array $input): array
        {
            return $this->preNormalize($input);
        }
    };
    $input = match ($case) {
        'single' => ['name' => 'alpha'],
        'rename' => ['given-name' => 'alpha'],
        'packed' => range(0, 31),
        default => [],
    };
    if (in_array($case, ['wrap', 'partition', 'xml'], true)) {
        $node->addChild(new ArrayNode('items'));
        $node->addChild(new ArrayNode('children'));
        $node->addChild(new ArrayNode('sibling'));
        $node->setAttribute('wraps_arrays_into', 'items');
        $node->setNormalizeKeys('partition' !== $case);
        $input = ['sibling' => ['name' => 'alpha'], 'child' => []];
        if ('xml' === $case) {
            $node->setXmlRemappings([['child', 'children'], ['item', 'items']]);
        }
    }
    $node->setIgnoreExtraKeys(true, false);
    for ($i = 0; $i < 24; ++$i) {
        $input += match ($case) {
            'plain', 'partition' => ['section_'.$i => $i],
            'dashes', 'wrap', 'xml', 'normalize' => ['opt-section-'.$i => $i],
            'mixed' => ['x_'.$i.'-field' => $i],
            'collisions' => ['opt-'.$i => $i, 'opt_'.$i => null],
            'sparse' => [3 * $i => $i],
            'negative' => [-1 - $i => $i],
            'binary' => ["\0key-\xFF-".$i => $i],
            'long' => [str_repeat('config-', 24).$i => $i],
            default => [],
        };
    }
    $full = 'normalize' === $case;
    $expected = $full ? $node->normalize($input) : $node->prepare($input);
    for ($i = -30; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $result = $full ? $node->normalize($input) : $node->prepare($input);
    }
    $results['config '.$case] = (hrtime(true) - $start) / $iterations;
    if ($result !== $expected) {
        throw new LogicException('Unstable Config normalization.');
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
