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

final class InheritedMethodsTest extends TestCase
{
    public function testPrivateMethodsBelongOnlyToTheDeclaringClass()
    {
        $dumper = $this->dumper();
        $this->initialize($dumper, InheritedRoot::class);
        self::assertSame('getHidden2Service', $this->method($dumper, 'hidden'));
        $this->initialize($dumper, InheritedChild::class);
        self::assertSame('getHiddenService', $this->method($dumper, 'hidden'));
        self::assertSame('getOwn2Service', $this->method($dumper, 'own'));
    }

    public function testParentVisibilityAndCaseArePreserved()
    {
        $dumper = $this->dumper();
        $this->initialize($dumper, InheritedChild::class);
        self::assertSame('getPage2Service', $this->method($dumper, 'page'));
        self::assertSame('getPAGE3Service', $this->method($dumper, 'PAGE'));
        self::assertSame('getList2Service', $this->method($dumper, 'list'));
    }

    public function testTraitAliasesReserveBothNames()
    {
        $dumper = $this->dumper();
        $this->initialize($dumper, InheritedChild::class);
        self::assertSame('getEntry2Service', $this->method($dumper, 'entry'));
        self::assertSame('getItem2Service', $this->method($dumper, 'item'));
    }

    public function testFullMapFollowsReflectionOrder()
    {
        $dumper = $this->dumper();
        foreach ([Container::class, InheritedChild::class, InheritedRoot::class, MethodTrait::class, Countable::class, ArrayObject::class, Closure::class, stdClass::class] as $class) {
            $expected = [];
            foreach ((new ReflectionClass($class))->getMethods() as $method) {
                $expected[strtolower($method->getName())] = true;
            }
            self::assertSame($expected, $this->initialize($dumper, $class), $class);
        }
    }

    public function testInheritedNamesAreNotRetainedAcrossDumps()
    {
        $dumper = $this->dumper();
        $this->initialize($dumper, InheritedChild::class);
        self::assertSame('getPage2Service', $this->method($dumper, 'page'));
        self::assertSame([], $this->initialize($dumper, stdClass::class));
        self::assertSame('getPageService', $this->method($dumper, 'page'));
    }

    public function testAliasUsesTheActualReflectedClass()
    {
        $dumper = $this->dumper();
        $class = InheritedChild::class.'Alias';
        if (!class_exists($class, false)) {
            class_alias(InheritedChild::class, $class);
        }
        self::assertSame($this->initialize($dumper, InheritedChild::class), $this->initialize($dumper, $class));
    }

    public function testMissingReflectionLeavesAnEmptyTable()
    {
        $dumper = $this->dumper();
        $this->initialize($dumper, InheritedRoot::class);
        self::assertSame([], $this->initialize($dumper, 'string'));
        self::assertSame('getPageService', $this->method($dumper, 'page'));
    }

    public function testCustomReflectionCanReturnASubsetOfMethods()
    {
        $builder = new CustomReflectionBuilder();
        $dumper = $this->dumper($builder);
        $builder->source = new class(InheritedChild::class) extends ReflectionClass {
            public int $calls = 0;

            public function getMethods(?int $filter = null): array
            {
                ++$this->calls;

                return [$this->getMethod('getOwnService')];
            }
        };
        self::assertSame(['getownservice' => true], $this->initialize($dumper, InheritedChild::class));
        self::assertSame(1, $builder->source->calls);
        self::assertSame('getPageService', $this->method($dumper, 'page'));
        self::assertSame('getOwn2Service', $this->method($dumper, 'own'));
    }

    public function testThrowingReflectionResetsBothMaps()
    {
        $builder = new CustomReflectionBuilder();
        $dumper = $this->dumper($builder);
        $this->initialize($dumper, InheritedChild::class);
        self::assertSame('getPage2Service', $this->method($dumper, 'page'));
        $builder->source = new class(InheritedChild::class) extends ReflectionClass {
            public function getMethods(?int $filter = null): array
            {
                throw new LogicException('Reflection stopped.');
            }
        };
        try {
            $this->initialize($dumper, InheritedChild::class);
            self::fail('Expected the application reflection error.');
        } catch (LogicException $e) {
            self::assertSame('Reflection stopped.', $e->getMessage());
        }
        self::assertSame('getPageService', $this->method($dumper, 'page'));
    }

    public function testBuilderCanReturnAnUnrelatedClass()
    {
        $builder = new CustomReflectionBuilder();
        $dumper = $this->dumper($builder);
        $builder->source = new ReflectionClass(InheritedChild::class);
        $this->initialize($dumper, stdClass::class);
        self::assertSame('getOwn2Service', $this->method($dumper, 'own'));
        $builder->source = new ReflectionClass(stdClass::class);
        self::assertSame([], $this->initialize($dumper, InheritedChild::class));
    }

    private function dumper(?ContainerBuilder $builder = null): PhpDumper
    {
        $builder ??= new ContainerBuilder();
        $builder->compile();

        return new PhpDumper($builder);
    }

    private function initialize(PhpDumper $dumper, string $class): array
    {
        (new ReflectionMethod($dumper, 'initializeMethodNamesMap'))->invoke($dumper, $class);

        return (new ReflectionProperty($dumper, 'usedMethodNames'))->getValue($dumper);
    }

    private function method(PhpDumper $dumper, string $id): string
    {
        return (new ReflectionMethod($dumper, 'generateMethodName'))->invoke($dumper, $id);
    }
}

trait MethodTrait
{
    protected function getEntryService()
    {
    }
}

class InheritedRoot
{
    private function getHiddenService()
    {
    }

    protected function getPAGEService()
    {
    }

    final public static function getListService()
    {
    }
}

final class InheritedChild extends InheritedRoot
{
    use MethodTrait {
        getEntryService as private getItemService;
    }

    private function getOwnService()
    {
    }
}

final class CustomReflectionBuilder extends ContainerBuilder
{
    public ?ReflectionClass $source = null;

    public function getReflectionClass(?string $class, bool $throw = true): ?ReflectionClass
    {
        return $this->source ?? parent::getReflectionClass($class, $throw);
    }
}
