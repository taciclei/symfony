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
use Symfony\Component\Config\Definition\BooleanNode;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\Config\Definition\ScalarNode;
use Symfony\Component\Config\Definition\VariableNode;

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
$cases = ['empty', 'single', 'variable', 'scalar', 'boolean', 'strings', 'unknown', 'dropped', 'mixed', 'sparse', 'public', 'prototype list', 'prototype map', 'prototype keys', 'prototype append', 'prototype defaults', 'prototype named', 'prototype finalize'];
foreach ($cases as $case) {
    $prototype = str_starts_with($case, 'prototype');
    if ($prototype) {
        $node = new PrototypedArrayNode('root');
        $item = new VariableNode('item');
        $item->setDefaultValue('default');
        $node->setPrototype($item);
        if ('prototype keys' === $case) {
            $node->setKeyAttribute('id');
        }
        if ('prototype named' === $case) {
            $node->setKeyAttribute('id');
            $node->setAddChildrenIfNoneSet(array_map(static fn ($i) => 'key'.$i, range(1, 24)));
        }
        if ('prototype defaults' === $case) {
            $node->setAddChildrenIfNoneSet(24);
        }
    } else {
        $node = new class('root') extends ArrayNode {
            public function fields(array $input): array
            {
                return $this->normalizeValue($input);
            }
        };
        $node->setIgnoreExtraKeys(true, 'dropped' === $case);
    }
    $size = match ($case) {
        'empty' => 0,
        'single' => 1,
        default => 24,
    };
    $input = [];
    for ($i = 0; $i < $size; ++$i) {
        $key = 'sparse' === $case ? (string) (3 * $i) : 'opt_'.$i;
        if (!$prototype && !in_array($case, ['unknown', 'dropped'], true) && ('mixed' !== $case || $i % 2)) {
            $node->addChild(match ($case) {
                'boolean' => new BooleanNode($key),
                'scalar', 'strings', 'public' => new ScalarNode($key),
                default => new VariableNode($key),
            });
        }
        if ('prototype keys' === $case) {
            $input[] = ['id' => $key, 'value' => $i];
        } elseif ('prototype list' === $case || 'prototype append' === $case) {
            $input[] = $i;
        } else {
            $input[$key] = match ($case) {
                'strings' => 'value'.$i,
                'boolean' => (bool) ($i % 2),
                default => $i,
            };
        }
    }
    for ($i = -30; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $result = match ($case) {
            'prototype finalize' => $node->finalize($input),
            'prototype defaults', 'prototype named' => $node->getDefaultValue(),
            'prototype append' => $node->merge([1], $input),
            'public', 'prototype list', 'prototype map', 'prototype keys' => $node->normalize($input),
            default => $node->fields($input),
        };
        if (-1 === $i) {
            $expected = $result;
        }
    }
    $results['values '.$case] = (hrtime(true) - $start) / $iterations;
    if ($expected !== $result) {
        throw new LogicException('Unstable Config node normalization.');
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
