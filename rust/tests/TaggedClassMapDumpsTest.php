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
use Symfony\Component\DependencyInjection\Argument\TaggedClassMapArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

final class TaggedClassMapDumpsTest extends TestCase
{
    public function testCompiledMapKeepsPrioritiesAndExcludedClasses()
    {
        $builder = new ContainerBuilder();
        $builder->register('plain', stdClass::class)->addResourceTag('app.work', ['key' => 'plain']);
        $builder->register('first', ArrayObject::class)->addResourceTag('app.work', ['key' => 'first', 'priority' => 16]);
        $builder->register('other', ArrayIterator::class)->addResourceTag('app.work', ['key' => 'other']);
        $builder->register('controller', stdClass::class)->setPublic(true)
            ->setProperty('handlers', new TaggedClassMapArgument('app.work', 'key', [ArrayIterator::class]))
            ->setProperty('missing', new TaggedClassMapArgument('app.missing'));
        $builder->compile();
        $class = 'TaggedMapContainer'.bin2hex(random_bytes(8));
        $dumper = new PhpDumper($builder);
        $options = ['class' => $class, 'debug' => false, 'build_time' => 1];
        $file = tempnam(sys_get_temp_dir(), 'class-map');
        try {
            $source = $dumper->dump($options);
            self::assertSame($source, $dumper->dump($options));
            file_put_contents($file, $source);
            require $file;
            $container = new $class();
            $controller = $container->get('controller');
            self::assertSame(['first' => ArrayObject::class, 'plain' => stdClass::class], $controller->handlers);
            self::assertSame([], $controller->missing);
        } finally {
            unlink($file);
        }
    }

    public function testStrictParameterSearchPrecedesLiteralRendering()
    {
        $values = ['key' => 'Item'];
        $builder = new ContainerBuilder();
        $builder->setParameter('handlers', $values);
        $builder->setParameter('same', $values);
        $dumper = self::dumper($builder);
        $render = self::renderer();
        $arg = new TaggedClassMapArgument('work');
        $arg->setValues($values);
        self::assertSame('$container->parameters[\'handlers\']', $render($dumper, $arg));
        self::assertSame("['key' => 'Item']", $render($dumper, $arg, false));
        self::assertSame('[\'outer\' => $container->parameters[\'handlers\']]', $render($dumper, ['outer' => $values]));
        $arg->setValues(['key' => 'Other']);
        self::assertSame("['key' => 'Other']", $render($dumper, $arg));
    }

    public function testListDetectionFollowsCurrentKeyOrder()
    {
        $dumper = self::dumper(new ContainerBuilder());
        $arg = new TaggedClassMapArgument('work');
        $render = self::renderer();
        $list = ['deleted' => 'unused', 0 => 'Item', 1 => 'Other'];
        unset($list['deleted']);
        $arg->setValues($list);
        self::assertSame("['Item', 'Other']", $render($dumper, $arg));
        unset($list[0]);
        $list[0] = 'New';
        $arg->setValues($list);
        self::assertSame("[1 => 'Other', 0 => 'New']", $render($dumper, $arg));
        $arg->setValues([-2 => 'Item', '09' => 'Item', 4 => 'Last']);
        self::assertSame("[-2 => 'Item', '09' => 'Item', 4 => 'Last']", $render($dumper, $arg));
    }

    public function testExportsKeepRawPercentSignsAndInsertionOrder()
    {
        $dumper = self::dumper(new ContainerBuilder());
        $render = self::renderer();
        $state = Closure::bind(static fn ($d) => $d->exportedVariables, null, PhpDumper::class);
        $arg = new TaggedClassMapArgument('work');
        $arg->setValues(['%%rate%%' => "App\\Item'X", 'again' => "App\\Item'X", 'zero' => '0']);
        $quoted = var_export("App\\Item'X", true);
        $expected = "['%rate%' => $quoted, 'again' => $quoted, 'zero' => '0']";
        self::assertSame($expected, $render($dumper, $arg));
        $exports = $state($dumper);
        self::assertSame(['%%rate%%' => "'%%rate%%'", "App\\Item'X" => $quoted, 'again' => "'again'", 'zero' => "'zero'", 0 => "'0'"], $exports);
        self::assertSame($expected, $render($dumper, $arg));
        self::assertSame(str_replace('%rate%', '%%rate%%', $expected), $render($dumper, $arg, false));
        self::assertSame($exports, $state($dumper));
    }

    public function testNestedScalarsAndRealParameters()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('rate', 17);
        $dumper = self::dumper($builder);
        $render = self::renderer();
        $values = ['key' => ['%rate%', 'rate=%rate%', 0, false, null, -0.25, []]];
        self::assertSame("['key' => [17, 'rate='.17.'', 0, false, NULL, -0.25, []]]", $render($dumper, $values));
        self::assertSame("['key' => ['%rate%', 'rate=%rate%', 0, false, NULL, -0.25, []]]", $render($dumper, $values, false));
    }

    public function testOverriddenReferenceSeesOnlyPreviouslyExportedEntries()
    {
        $dumper = self::dumper(new ContainerBuilder());
        $render = self::renderer();
        $state = Closure::bind(static fn ($d) => $d->exportedVariables, null, PhpDumper::class);
        $reference = new class('custom') extends Reference {
            public function __toString(): string
            {
                throw new LogicException('custom reference');
            }
        };
        try {
            $render($dumper, ['before' => 'Item', 'active' => $reference, 'after' => 'Other']);
            self::fail('The overridden method must throw.');
        } catch (LogicException $e) {
            self::assertSame('custom reference', $e->getMessage());
        }
        self::assertSame(['before', 'Item', 'active'], array_keys($state($dumper)));
    }

    private static function renderer(): Closure
    {
        return Closure::bind(static fn ($d, $arg, $interpolate = true) => $d->dumpValue($arg, $interpolate), null, PhpDumper::class);
    }

    private static function dumper(ContainerBuilder $builder): PhpDumper
    {
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['debug' => false]);

        return $dumper;
    }
}
