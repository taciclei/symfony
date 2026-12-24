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

final class DumperNamesTest extends TestCase
{
    public function testClassPrefixesAreRemovedAndCollisionsAreCaseInsensitive()
    {
        self::assertSame(['getCartService', 'getCart2Service', 'getCART3Service', 'getCartService'], $this->names(['A\Cart', 'B\Cart', 'C\CART', 'A\Cart']));
    }

    public function testNumericSuffixesAreClaimedLikeOrdinaryNames()
    {
        self::assertSame(['getCartService', 'getCart2Service', 'getCart22Service', 'getCart3Service'], $this->names(['cart', 'cart!', 'cart2', 'cart#']));
    }

    public function testBaseClassMethodsAreReservedAndReinitializationClearsNames()
    {
        $dumper = $this->dumper();
        $name = new ReflectionMethod($dumper, 'generateMethodName');
        self::assertSame('getPage3Service', $name->invoke($dumper, 'page'));
        (new ReflectionMethod($dumper, 'initializeMethodNamesMap'))->invoke($dumper, Container::class);
        self::assertSame('getPageService', $name->invoke($dumper, 'page'));
    }

    public function testUnderscoresDotsAndPunctuationHaveDifferentSemantics()
    {
        self::assertSame(['getApp_CartService', 'getAppCartService', 'getAppcart2Service', 'getFoo___DotService'], $this->names(['app.cart', 'app_cart', 'app--cart', 'foo...dot']));
    }

    public function testTerminalNamespaceSeparatorRetainsTheWholeId()
    {
        self::assertSame(['getA_B_Service', 'getCService', 'getS_Service'], $this->names(['A\\B\\', 'A\\B\\C', 'S\\']));
    }

    public function testBinaryBytesAndWhitespaceUseThePhpWordBoundaries()
    {
        self::assertSame(["getV\xff_IdService", "getX\xffTestService", 'getFoobarService', 'getFooBar2Service'], $this->names(["v\xff.id", "X\0\xff_test", 'foo-bar', "foo\tbar"]));
    }

    public function testEmptyStemsAvoidTheInheritedGetServiceMethod()
    {
        self::assertSame(['get2Service', 'get3Service', 'get0fooService'], $this->names(['@', '@#', '0foo']));
    }

    public function testLocalVariableCounterCrossesBothAlphabets()
    {
        $dumper = $this->dumper();
        $count = new ReflectionProperty($dumper, 'variableCount');
        $next = new ReflectionMethod($dumper, 'getNextVariableName');
        foreach ([0 => 'a', 25 => 'z', 26 => 'aa', 51 => 'za', 52 => 'ab', 702 => 'a0', 962 => 'a_', 987 => 'z_', 988 => 'aaa', 50000 => 'c9na'] as $index => $expected) {
            $count->setValue($dumper, $index);
            self::assertSame($expected, $next->invoke($dumper));
        }
    }

    public function testConsecutiveReservedLocalsAreSkippedInTheSameCall()
    {
        $dumper = $this->dumper();
        $count = new ReflectionProperty($dumper, 'variableCount');
        $next = new ReflectionMethod($dumper, 'getNextVariableName');
        $count->setValue($dumper, 685171);
        self::assertSame('uhis', $next->invoke($dumper));
        self::assertSame(685173, $count->getValue($dumper));
        (new ReflectionProperty($dumper, 'reservedVariables'))->setValue($dumper, ['z', 'aa', 'ba']);
        $count->setValue($dumper, 25);
        self::assertSame('ca', $next->invoke($dumper));
        self::assertSame(29, $count->getValue($dumper));
    }

    public function testSingleFileAndSplitFactoriesUseTheSameMethodNames()
    {
        $dumper = $this->dumper(['app.cart', 'A\Cart', 'app_cart', 'B\Cart', 'page', 'app--cart', 'cart2', 'cart!']);
        $options = ['class' => 'ShopNameCache', 'base_class' => DumperNameParent::class];
        $code = $dumper->dump($options);
        preg_match_all('/function (get\w+Service)\(/', $code, $matches);
        $expected = ['getCartService', 'getCart2Service', 'getAppcartService', 'getApp_CartService', 'getAppCart2Service', 'getCart3Service', 'getCart22Service', 'getPage3Service'];
        self::assertSame($expected, $matches[1]);
        $files = $dumper->dump($options + ['as_files' => true, 'inline_factories' => false]);
        $basenames = array_map('basename', array_keys($files));
        foreach ($expected as $method) {
            self::assertContains($method.'.php', $basenames);
        }
    }

    private function names(array $ids): array
    {
        $dumper = $this->dumper();
        $name = new ReflectionMethod($dumper, 'generateMethodName');

        return array_map(static fn ($id) => $name->invoke($dumper, $id), $ids);
    }

    private function dumper(array $ids = []): PhpDumper
    {
        $builder = new ContainerBuilder();
        foreach ($ids as $id) {
            $builder->register($id, stdClass::class)->setPublic(true);
        }
        $builder->compile();
        $dumper = new PhpDumper($builder);
        (new ReflectionMethod($dumper, 'initializeMethodNamesMap'))->invoke($dumper, DumperNameParent::class);

        return $dumper;
    }
}

class DumperNameParent extends Container
{
    protected function getPageService()
    {
    }

    public function getPAGE2Service()
    {
    }
}
