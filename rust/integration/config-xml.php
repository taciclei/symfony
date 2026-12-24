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

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$node = new class('root') extends ArrayNode {
    public function xml(array $input): array
    {
        return $this->remapXml($input);
    }
};
$node->setXmlRemappings([['item', 'items']]);
$calls = [];
$observed = [];
spl_autoload_register(static function (string $class) use (&$calls) {
    if (Processor::class === $class) {
        $calls[] = 'processor';
    }
}, true, true);
foreach (['missing' => [], 'null' => ['item' => null], 'plural' => ['item' => 1, 'items' => []], 'scalar' => ['item' => 1], 'array' => ['item' => ['x' => 1]], 'list' => ['item' => [2]], 'again' => ['item' => ['y' => 2]]] as $phase => $input) {
    $calls[] = $phase;
    $observed[] = $node->xml($input);
    if ($argv[1] === $phase) {
        function key(array $value): int
        {
            $GLOBALS['calls'][] = $value;

            return 0;
        }
    }
}
echo json_encode([$observed, $calls], \JSON_THROW_ON_ERROR);
