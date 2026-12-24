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

final class ContainerHeaderTest extends TestCase
{
    public function testSingleFileKeepsNamespaceAndConstructor()
    {
        [$dumper] = self::prepare();
        $code = self::header($dumper, false, true);
        self::assertStringStartsWith("<?php\n\nnamespace Shop;\n\n", $code);
        self::assertStringContainsString("class Catalog extends Container\n{\n    protected \$parameters = [];\n\n    public function __construct()\n    {\n", $code);
        self::assertStringNotContainsString('private const', $code);
        self::assertSame($code, self::header($dumper, false, false));
    }

    public function testSplitLayoutCanChangeBetweenCalls()
    {
        [$dumper] = self::prepare();
        foreach ([true, false, true] as $target) {
            $code = self::header($dumper, true, $target);
            self::assertStringNotContainsString('namespace Shop', $code);
            self::assertStringContainsString('public function __construct(private array $buildParameters = [], protected string $containerDir = __DIR__)', $code);
            self::assertSame($target, str_contains($code, 'protected $targetDir;'));
            self::assertSame($target, str_contains($code, '$this->targetDir = \dirname($containerDir);'));
        }
    }

    public function testReplacementsAlsoApplyInsideMetadata()
    {
        [$dumper, $builder] = self::prepare();
        $text = '__construct()__construct() $parameters = []';
        self::replace($builder, new FrozenParameterBag([], ['a' => ['pkg', '1', $text, 'a']], ['z' => $text]));
        $single = self::header($dumper, false, false);
        self::assertSame(2, substr_count($single, $text));
        $split = self::header($dumper, true, true);
        self::assertSame(5, substr_count($split, '__construct(private array '));
        self::assertSame(3, substr_count($split, "\$targetDir;\n    protected \$parameters = []"));
        self::assertSame($single, self::header($dumper, false, false));
    }

    public function testCurrentBagControlsTheGeneratedConstants()
    {
        [$dumper, $builder] = self::prepare();
        $bag = new FrozenParameterBag([], ['old' => ['vendor/pkg', '2.0', "Update %s\nnow", 'old']], ['new' => "Owner's value"]);
        self::replace($builder, $bag);
        $code = self::header($dumper, false, false);
        self::assertStringContainsString("'old' => ['vendor/pkg', '2.0', 'Update %s'.\"\\n\".'now', 'old']", $code);
        self::assertStringContainsString("'new' => 'Owner\\'s value'", $code);
        self::assertSame($code, self::header($dumper, false, false));
        self::replace($builder, new FrozenParameterBag());
        self::assertStringNotContainsString('private const', self::header($dumper, false, false));
    }

    public function testCustomBagMethodsRunOnceInOrder()
    {
        [$dumper, $builder] = self::prepare();
        $bag = new class extends FrozenParameterBag {
            public array $calls = [];

            public function allDeprecated(): array
            {
                $this->calls[] = 'deprecated';

                return [];
            }

            public function allNonEmpty(): array
            {
                $this->calls[] = 'required';

                return ['key' => 'custom'];
            }
        };
        self::replace($builder, $bag);
        self::assertStringContainsString("'key' => 'custom'", self::header($dumper, true, false));
        self::assertSame(['deprecated', 'required'], $bag->calls);
    }

    public function testBadTupleCannotPoisonTheNextHeader()
    {
        [$dumper, $builder] = self::prepare();
        self::replace($builder, new FrozenParameterBag([], ['z' => 'not a tuple']));
        try {
            self::header($dumper, false, false);
            self::fail('Expected the array_map error.');
        } catch (TypeError $e) {
            self::assertStringContainsString('array_map()', $e->getMessage());
        }
        self::replace($builder, new FrozenParameterBag([], [], ['key' => 'fresh']));
        self::assertStringContainsString("'key' => 'fresh'", self::header($dumper, false, false));
    }

    private static function prepare(): array
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['namespace' => 'Shop', 'debug' => false, 'build_time' => 1]);

        return [$dumper, $builder];
    }

    private static function replace(ContainerBuilder $builder, FrozenParameterBag $bag): void
    {
        (new ReflectionProperty(Container::class, 'parameterBag'))->setValue($builder, $bag);
    }

    private static function header(PhpDumper $dumper, bool $files, bool $target): string
    {
        return Closure::bind(static function () use ($dumper, $files, $target) {
            $dumper->asFiles = $files;
            $dumper->targetDirRegex = $target ? '#^/app/#' : null;

            return $dumper->startClass('Catalog', 'Container', false);
        }, null, PhpDumper::class)();
    }
}
