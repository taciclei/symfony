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
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag;

final class ParameterMetadataTest extends TestCase
{
    public function testDeprecationsSortNamesAndKeepTupleOrder()
    {
        $values = [
            'z' => ['vendor/package', '1.0', 'Update %s.', 'z'],
            'a' => ['package' => 'vendor/second', 7 => '2.0', 'message' => "Shop\\Owner's %s.", 'name' => 'a'],
        ];
        $expected = <<<'PHP'
                private const DEPRECATED_PARAMETERS = [
                    'a' => ['vendor/second', '2.0', 'Shop\\Owner\'s %s.', 'a'],
                    'z' => ['vendor/package', '1.0', 'Update %s.', 'z'],
                ];


            PHP;

        $dumper = self::dumper($values, []);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame([$expected, ''], self::metadata($dumper));
        }
    }

    public function testNonEmptyMessagesKeepBinaryBytesAndLineEndings()
    {
        $dumper = self::dumper([], ["z\xff" => "\0\0", 'a' => "a\r\nb\n", 'b' => '%env(REGION)%']);
        $expected = "    private const NONEMPTY_PARAMETERS = [\n"
            ."        'a' => 'a\r'.\"\\n\".'b'.\"\\n\".'',\n"
            ."        'b' => '%env(REGION)%',\n"
            ."        'z\xff' => '' . \"\\0\" . '' . \"\\0\" . '',\n    ];\n\n";
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(['', $expected], self::metadata($dumper));
        }
    }

    public function testNumericNamesKeepPhpComparisonAndStableTies()
    {
        $required = ['10' => 'ten', '2e0' => 'first', 2 => 'second', '02' => 'third', -1 => 'minus'];
        $dumper = self::dumper([], $required);
        self::assertSame(<<<'PHP'
                private const NONEMPTY_PARAMETERS = [
                    -1 => 'minus',
                    '2e0' => 'first',
                    2 => 'second',
                    '02' => 'third',
                    10 => 'ten',
                ];


            PHP, self::metadata($dumper)[1]);
    }

    public function testReferencesAndDeletedEntriesStayLive()
    {
        $label = 'old';
        $messages = ['z' => &$label, 'removed' => 'ignore', 'a' => 'first'];
        unset($messages['removed']);
        $dumper = self::dumper(['z' => ['app', '1.0', &$label, 'z']], $messages);
        foreach (['old', 'new'] as $label) {
            [$deprecated, $required] = self::metadata($dumper);
            self::assertStringContainsString("['app', '1.0', '".$label."', 'z']", $deprecated);
            self::assertStringContainsString("'z' => '".$label."'", $required);
            self::assertStringNotContainsString('removed', $required);
        }
    }

    public function testExportsIgnoreTheCacheAndLeaveItUntouched()
    {
        $dumper = self::dumper(['z' => ['app', '2', '%s', 'z']], ['a' => 'z']);
        $cache = new ReflectionProperty($dumper, 'exportedVariables');
        $cache->setValue($dumper, ['z' => 'cached']);
        [$deprecated, $required] = self::metadata($dumper);
        self::assertStringContainsString("'z' => ['app', '2', '%s', 'z']", $deprecated);
        self::assertStringContainsString("'a' => 'z'", $required);
        self::assertSame(['z' => 'cached'], $cache->getValue($dumper));
    }

    public function testInvalidTuplePreservesArrayMapError()
    {
        $dumper = self::dumper(['a' => ['app', '1', 'message'], 'z' => 'invalid'], []);
        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('array_map()');
        self::metadata($dumper);
    }

    private static function dumper(array $deprecated, array $required): PhpDumper
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        (new ReflectionProperty(Container::class, 'parameterBag'))->setValue($builder, new FrozenParameterBag([], $deprecated, $required));

        return new PhpDumper($builder);
    }

    private static function metadata(PhpDumper $dumper): array
    {
        return Closure::bind(static fn () => [$dumper->addDeprecatedParameters(), $dumper->addNonEmptyParameters()], null, PhpDumper::class)();
    }
}
