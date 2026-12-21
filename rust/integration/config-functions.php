<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Definition;

use function array_diff_key as builtinDiff;
use function array_intersect_key as builtinIntersect;
use function str_contains as builtinContains;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$node = new class('root') extends ArrayNode {
    public function prepare(array $input): array
    {
        return $this->preNormalize($input);
    }
};
$node->addChild(new ArrayNode('items'));
$node->addChild(new ArrayNode('sibling'));
$calls = [];
$observed = [];
foreach (['early' => [], 'plain' => ['abc' => 1], 'mixed' => ['a_b-c' => true], 'eligible' => ['foo-bar' => 1], 'group' => ['foo-bar' => 1, 'sibling' => 2], 'repeated' => ['foo-bar' => 1, -5 => 5, 'sibling' => null]] as $phase => $input) {
    if ('group' === $phase) {
        $node->setAttribute('wraps_arrays_into', 'items');
    }
    $observed[] = $node->prepare($input);
    if ($argv[1] === $phase) {
        function str_contains($haystack, $needle): bool
        {
            $GLOBALS['calls'][] = ['contains', $haystack, $needle];

            return builtinContains($haystack, $needle);
        }

        function str_replace($search, $replace, $subject): string
        {
            $GLOBALS['calls'][] = ['replace', $subject];

            return 'changed-'.$subject;
        }

        function array_diff_key(array $values, array $siblings): array
        {
            $GLOBALS['calls'][] = 'diff';

            return ['nested' => builtinDiff($values, $siblings)];
        }

        function array_intersect_key(array $values, array $siblings): array
        {
            $GLOBALS['calls'][] = 'intersect';

            return builtinIntersect($values, $siblings);
        }
    }
}
echo json_encode([$observed, $calls], \JSON_THROW_ON_ERROR);
