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
use Symfony\Component\Config\Definition\FloatNode;
use Symfony\Component\Config\Definition\IntegerNode;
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
$cases = ['empty', 'one', 'absent', 'all', 'mixed', 'null', 'nested', 'final empty', 'final one', 'final absent', 'final defaults', 'final present', 'final mixed', 'final nested', 'final strings', 'final numeric', 'public'];
foreach ($cases as $case) {
    $node = new class('root') extends ArrayNode {
        public function complete(array $input): array
        {
            return $this->finalizeValue($input);
        }
    };
    $node->setAddIfNotSet(true);
    $count = match ($case) {
        'empty', 'final empty' => 0,
        'one', 'final one' => 1,
        default => 24,
    };
    $input = [];
    for ($i = 0; $i < $count; ++$i) {
        $key = 'opt_'.$i;
        if ('final strings' === $case) {
            $node->addChild(new ScalarNode($key));
            $input[$key] = 'value'.$i;
            continue;
        }
        if ('final numeric' === $case) {
            $node->addChild($i % 2 ? new IntegerNode($key) : new FloatNode($key));
            $input[$key] = $i % 2 ? $i : $i + 0.5;
            continue;
        }
        $child = match ($i % 3) {
            0 => new VariableNode($key),
            1 => new ScalarNode($key),
            default => new BooleanNode($key),
        };
        if (!in_array($case, ['absent', 'final absent'], true) && ('mixed' !== $case || $i % 2)) {
            $child->setDefaultValue('null' === $case ? null : (2 === $i % 3 ? false : $i));
        }
        if ('final present' === $case || (in_array($case, ['final mixed', 'public'], true) && $i % 2)) {
            $input[$key] = 2 === $i % 3 ? true : -$i;
        }
        if (in_array($case, ['nested', 'final nested'], true)) {
            if (0 === $i % 6) {
                $section = 'group_'.$i;
                $group = new ArrayNode($section);
                $group->setAddIfNotSet(true);
                $node->addChild($group);
            }
            $group->addChild($child);
            if ($i % 2) {
                $input[$section][$key] = 2 === $i % 3 ? true : -$i;
            }
        } else {
            $node->addChild($child);
        }
    }
    $public = 'public' === $case;
    $complete = str_starts_with($case, 'final');
    for ($i = -30; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        if ($public) {
            $result = $node->finalize($input);
        } else {
            $result = $complete ? $node->complete($input) : $node->getDefaultValue();
        }
        if (-1 === $i) {
            $expected = $result;
        }
    }
    $results['defaults '.$case] = (hrtime(true) - $start) / $iterations;
    if ($expected !== $result) {
        throw new LogicException('Unstable Config default values.');
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
