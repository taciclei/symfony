<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

final class ArgumentEmissionTest extends TestCase
{
    public function testIntegerBatchSurvivesTheFallbackAtTheVisitLimit()
    {
        $dumper = $this->dumper();
        $emit = (new ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
        $definition = new Definition('Cart');
        foreach ([4096, 4097, 4095, 1] as $size) {
            $arguments = array_fill(0, $size, -10);
            $arguments[0] = \PHP_INT_MIN;
            $arguments[$size - 1] = \PHP_INT_MAX;
            $definition->setArguments($arguments);
            $expected = implode(', ', array_map(static fn ($n) => var_export($n, true), $arguments));
            self::assertSame('new \Cart('.$expected.')', $emit($definition));
        }
    }

    public function testEscapedPublicationKeysAroundTheIdLimit()
    {
        $dumper = $this->dumper();
        $emit = (new ReflectionMethod($dumper, 'addServiceMethodCalls'))->getClosure($dumper);
        $definition = (new Definition())->addMethodCall('copy', [\PHP_INT_MIN], true);
        $value = var_export(\PHP_INT_MIN, true);
        foreach ([4096, 4097, 4095, 2] as $size) {
            $id = str_pad('', $size, "'\\");
            $scope = 0 === $size % 2 ? 'services' : 'privates';
            $definition->setPublic('services' === $scope);
            $expected = '        $container->'.$scope.'['.var_export($id, true).'] = $instance = $instance->copy('.$value.");\n";
            self::assertSame($expected, $emit($definition, 'instance', $id));
        }
    }

    private function dumper(): PhpDumper
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['build_time' => 1234567890]);

        return $dumper;
    }
}
