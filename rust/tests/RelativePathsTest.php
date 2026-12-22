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

final class RelativePathsTest extends TestCase
{
    public function testGreedyDirectoryAndSplitFiles()
    {
        $dumper = $this->dumper();
        $export = $this->exporter($dumper);
        foreach ([false, true, false] as $split) {
            (new ReflectionProperty($dumper, 'asFiles'))->setValue($dumper, $split);
            self::assertSame($split ? "\$container->targetDir.''" : '__DIR__', $export('/srv/shop/cache'));
            self::assertSame($split ? '\dirname(__DIR__, 2)' : '\dirname(__DIR__, 1)', $export('/srv/shop'));
            self::assertSame($split ? '\dirname(__DIR__, 3)' : '\dirname(__DIR__, 2)', $export('/srv'));
        }
    }

    public function testPathListsAndPartialComponents()
    {
        $export = $this->exporter($this->dumper());
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame("('file://'.__DIR__.'/item.php')", $export('file:///srv/shop/cache/item.php'));
            self::assertSame("(__DIR__.'d')", $export('/srv/shop/cached'));
            self::assertSame("('a|'.\\dirname(__DIR__, 1).'/b:/srv/shop/cache')", $export('a|/srv/shop/b:/srv/shop/cache'));
            self::assertSame('('.$export("x\r\n").'.__DIR__)', $export("x\r\n/srv/shop/cache"));
            self::assertSame("'a\t/srv/shop/cache'", $export("a\t/srv/shop/cache"));
            self::assertSame("('a\xff;'.__DIR__.'/raw\xff')", $export("a\xff;/srv/shop/cache/raw\xff"));
        }
    }

    public function testFileUriWithRootDirectory()
    {
        $dumper = $this->dumper();
        (new ReflectionProperty($dumper, 'targetDirRegex'))->setValue($dumper, '#(^|file://|[:;, \|\r\n])/#');
        (new ReflectionProperty($dumper, 'targetDirMaxMatches'))->setValue($dumper, 0);
        $export = $this->exporter($dumper);
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame("('file://'.__DIR__.'a')", $export('file:///a'));
            self::assertSame("('file:'.__DIR__.'/a')", $export('file://a'));
        }
    }

    public function testChangedDirectoryIsAppliedImmediately()
    {
        $dumper = $this->dumper();
        $export = $this->exporter($dumper);
        self::assertSame('__DIR__', $export('/srv/shop/cache'));
        (new ReflectionProperty($dumper, 'targetDirRegex'))->setValue($dumper, '#(^|file://|[:;, \|\r\n])/alt(/web)?#');
        (new ReflectionProperty($dumper, 'targetDirMaxMatches'))->setValue($dumper, 1);
        self::assertSame("'/srv/shop/cache'", $export('/srv/shop/cache'));
        self::assertSame('__DIR__', $export('/alt/web'));
        self::assertSame('\dirname(__DIR__, 1)', $export('/alt'));
    }

    public function testNestedKeyCannotUseACachedRawString()
    {
        $dumper = $this->dumper();
        $export = $this->exporter($dumper);
        $export('Shop\Page');
        $export('x');
        $cache = new ReflectionProperty($dumper, 'exportedVariables');
        $cache->setValue($dumper, ['/srv/shop/cache' => "'stale'"] + $cache->getValue($dumper));
        $create = (new ReflectionMethod($dumper, 'addNewInstance'))->getClosure($dumper);
        $page = new Definition('Shop\Page', [['/srv/shop/cache' => 'x']]);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame("new \\Shop\\Page([__DIR__ => 'x'])", $create($page));
        }
    }

    public function testReusingDumperAcrossDirectories()
    {
        $builder = new ContainerBuilder();
        $builder->register('shop', 'Shop\Page')->setPublic(true)->setArguments([__DIR__.'/catalog.php']);
        $builder->compile();
        $dumper = new PhpDumper($builder);
        foreach ([__DIR__.'/Container.php', dirname(__DIR__).'/Container.php', null] as $file) {
            $options = ['file' => $file, 'build_time' => 1234567890];
            self::assertSame((new PhpDumper($builder))->dump($options), $dumper->dump($options));
        }
    }

    private function dumper(): PhpDumper
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump();
        (new ReflectionProperty($dumper, 'targetDirRegex'))->setValue($dumper, '#(^|file://|[:;, \|\r\n])/srv(/shop(/cache)?)?#');
        (new ReflectionProperty($dumper, 'targetDirMaxMatches'))->setValue($dumper, 2);

        return $dumper;
    }

    private function exporter(PhpDumper $dumper): Closure
    {
        return (new ReflectionMethod($dumper, 'export'))->getClosure($dumper);
    }
}
