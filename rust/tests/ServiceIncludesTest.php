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

final class ServiceIncludesTest extends TestCase
{
    public function testParentAndChildInOneFileAreLoadedOnce()
    {
        $builder = new ContainerBuilder();
        $builder->register('first', IncludedChild::class)->setPublic(true)->addTag('fast');
        $builder->register('second', IncludedParent::class)->setPublic(true)->setFile('setup.php');
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $options = ['file' => __FILE__, 'hot_path_tag' => 'fast', 'inline_class_loader' => true, 'build_time' => 1234567890];
        $code = $dumper->dump($options);
        self::assertSame(1, substr_count($code, "ServiceIncludesTest.php';"));
        self::assertStringContainsString("        include_once 'setup.php';\n\n", $code);
        self::assertSame($code, $dumper->dump($options));
        $options['inline_class_loader'] = false;
        $code = $dumper->dump($options);
        self::assertStringNotContainsString('ServiceIncludesTest.php', $code);
        self::assertStringContainsString("        include_once 'setup.php';\n\n", $code);
    }

    public function testExplicitFileGetterCanChangeLaterFiles()
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['inline_class_loader' => true]);
        $later = (new Definition())->setFile('before.php');
        $first = new class($later) extends Definition {
            public int $reads = 0;

            public function __construct(private Definition $later)
            {
                parent::__construct();
            }

            public function getFile(): ?string
            {
                ++$this->reads;
                $this->later->setFile('after.php');

                return 'first.php';
            }
        };
        $definitions = new SplObjectStorage();
        $definitions[$first] = 1;
        $definitions[$later] = 1;
        (new ReflectionProperty($dumper, 'inlinedDefinitions'))->setValue($dumper, $definitions);
        (new ReflectionProperty($dumper, 'serviceCalls'))->setValue($dumper, []);
        $method = new ReflectionMethod($dumper, 'addServiceInclude');
        self::assertSame("        include_once 'first.php';\n        include_once 'after.php';\n\n", $method->invoke($dumper, 'service', $first, false));
        self::assertSame(1, $first->reads);
    }

    public function testEmptyLoaderAndSeparateProxyFile()
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['inline_class_loader' => false]);
        $method = new ReflectionMethod($dumper, 'addInlineRequires');
        self::assertSame('', $method->invoke($dumper, false));
        self::assertSame("\n        \$this->privates['service_container'] = static function (\$container) {\n            include_once __DIR__.'/proxy-classes.php';\n        };\n", $method->invoke($dumper, true));
    }
}

class IncludedParent
{
}

final class IncludedChild extends IncludedParent
{
}
