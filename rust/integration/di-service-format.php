<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

if (!function_exists('sprintf')) {
    function sprintf(string $format, mixed ...$values): string
    {
        $result = vsprintf($format, $values);
        if (in_array($format, ["        \$%s->%s = %s;\n", "        %s\$%s->%s(%s);\n", "        %s::%s(\$%s);\n"], true)) {
            $GLOBALS['formatted'][] = trim($result);
        }

        return $result;
    }
}

require dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust') || (new ReflectionFunction('sprintf'))->isInternal()) {
    throw new LogicException('Unexpected formatter backend.');
}

$builder = new ContainerBuilder();
for ($i = 0; $i < 4; ++$i) {
    $builder->register('stock.'.$i, stdClass::class)->setPublic(true);
}
$builder->compile();
$expected = [];
for ($i = 0; $i < 4; ++$i) {
    $builder->getDefinition('stock.'.$i)->setProperty('stock', $i)->addMethodCall('setStock', [$i])->setConfigurator(['Shop\Catalog', 'configure']);
    $expected[] = "\$instance->stock = $i;";
    $expected[] = "\$instance->setStock($i);";
    $expected[] = '\Shop\Catalog::configure($instance);';
}

$formatted = [];
(new PhpDumper($builder))->dump(['inline_class_loader' => false]);
if ($expected !== $formatted) {
    throw new LogicException('Service setup skipped a call to the custom formatter.');
}
