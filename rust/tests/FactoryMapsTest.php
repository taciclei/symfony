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
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

final class FactoryMapsTest extends TestCase
{
    public function testOnlyPublicNonSyntheticDefinitionsGetFactories()
    {
        $dumper = $this->dumper([
            'public' => $this->service(),
            'private' => new Definition(),
            'generated' => (new Definition())->setSynthetic(true),
            'public.other' => $this->service(),
        ]);
        self::assertSame($this->source('methodMap', ['public' => 'getPublicService', 'public.other' => 'getPublic_OtherService']), $this->render($dumper));
    }

    public function testSplitCacheKeepsHotServicesInTheClass()
    {
        $dumper = $this->dumper([
            'warm' => $this->service()->addTag('fast'),
            'cold' => $this->service(),
            'old' => $this->service()->addTag('fast')->setDeprecated('app', '1', ''),
            'private' => (new Definition())->addTag('fast'),
            'external' => (new Definition())->setSynthetic(true),
        ], true);
        self::assertSame($this->source('methodMap', ['warm' => 'getWarmService']), $this->render($dumper));
        self::assertSame($this->source('fileMap', ['cold' => 'getColdService', 'old' => 'getOldService']), $this->render($dumper, true));
    }

    public function testDisabledHotPathKeepsAllFactoriesInFiles()
    {
        foreach (['', '0'] as $tag) {
            $dumper = $this->dumper(['plain' => $this->service()->addTag($tag)], true, false, $tag);
            self::assertSame('', $this->render($dumper));
            self::assertSame($this->source('fileMap', ['plain' => 'getPlainService']), $this->render($dumper, true));
        }
    }

    public function testInlineFactoriesIgnoreHotPathTags()
    {
        $dumper = $this->dumper(['plain' => $this->service(), 'warm' => $this->service()->addTag('fast')], true, true);
        self::assertSame($this->source('methodMap', ['plain' => 'getPlainService', 'warm' => 'getWarmService']), $this->render($dumper));
    }

    public function testCollisionsSpanMethodsAliasesAndFiles()
    {
        $aliases = ['Legacy\\Page' => (new Alias('Shop\\Page'))->setDeprecated('app', '1', ''), 'shop' => new Alias('Shop\\Page')];
        $dumper = $this->dumper(['Cart\\Page' => $this->service(), 'Shop\\Page' => $this->service()->addTag('fast')], true, false, 'fast', $aliases);
        $methods = $this->source('methodMap', ['Shop\\Page' => 'getPage2Service', 'Legacy\\Page' => 'getPage3Service']);
        $files = $this->source('fileMap', ['Cart\\Page' => 'getPage4Service']);
        self::assertSame($methods, $this->render($dumper));
        self::assertSame($files, $this->render($dumper, true));
        self::assertSame($methods, $this->render($dumper));
        self::assertSame($files, $this->render($dumper, true));
        self::assertSame(['Shop\\Page' => 'getPage2Service', 'Legacy\\Page' => 'getPage3Service', 'Cart\\Page' => 'getPage4Service'], $this->read($dumper, 'serviceIdToMethodNameMap'));
        self::assertSame(['getpageservice', 'getpage2service', 'getpage3service', 'getpage4service'], array_keys($this->read($dumper, 'usedMethodNames')));
    }

    public function testNumericAndEscapedIdentifiers()
    {
        $dumper = $this->dumper([12 => $this->service(), "a'b" => $this->service(), "\xff" => $this->service()]);
        self::assertSame($this->source('methodMap', [12 => 'get12Service', "a'b" => 'getAbService', "\xff" => "get\xffService"]), $this->render($dumper));
    }

    public function testAChangedDefinitionDoesNotLoseItsAssignedName()
    {
        $first = $this->service();
        $second = $this->service();
        $dumper = $this->dumper(['abc' => $first, 'ABC' => $second]);
        self::assertSame($this->source('methodMap', ['abc' => 'getAbcService', 'ABC' => 'getABC2Service']), $this->render($dumper));
        $first->setPublic(false);
        self::assertSame($this->source('methodMap', ['ABC' => 'getABC2Service']), $this->render($dumper));
        $second->setSynthetic(true);
        self::assertSame('', $this->render($dumper));
    }

    public function testCallbackCanChangeAnUpcomingService()
    {
        $later = $this->service();
        $first = new class($later) extends Definition {
            public array $calls = [];

            public function __construct(private Definition $later)
            {
                parent::__construct();
            }

            public function isPublic(): bool
            {
                $this->calls[] = 'public';
                $this->later->setPublic(false);

                return true;
            }

            public function hasTag(string $name): bool
            {
                $this->calls[] = $name;

                return true;
            }
        };
        $dumper = $this->dumper(['first' => $first, 'next' => $later], true);
        self::assertSame($this->source('methodMap', ['first' => 'getFirstService']), $this->render($dumper));
        self::assertSame(['public', 'fast'], $first->calls);
    }

    public function testFailedInspectionLeavesEarlierNamesReserved()
    {
        $stop = new class extends Definition {
            public function isSynthetic(): bool
            {
                throw new LogicException('Paused.');
            }
        };
        $dumper = $this->dumper(['before' => $this->service(), 'stop' => $stop, 'later' => $this->service()]);
        try {
            $this->render($dumper);
            self::fail('Expected the original application error.');
        } catch (LogicException $e) {
            self::assertSame('Paused.', $e->getMessage());
        }
        self::assertSame(['before' => 'getBeforeService'], $this->read($dumper, 'serviceIdToMethodNameMap'));
    }

    public function testEmptyInputsDoNotCreateMaps()
    {
        $dumper = $this->dumper([]);
        self::assertSame('', $this->render($dumper));
        self::assertSame('', $this->render($dumper, true));
        self::assertSame([], $this->read($dumper, 'serviceIdToMethodNameMap'));
    }

    private function dumper(array $definitions, bool $split = false, bool $inline = false, string $tag = 'fast', array $aliases = []): PhpDumper
    {
        $builder = new class extends ContainerBuilder {
            public array $provided = [];

            public function getAliases(): array
            {
                return $this->provided;
            }
        };
        $builder->compile();
        $builder->provided = $aliases;
        $dumper = new PhpDumper($builder);
        foreach (['asFiles' => $split, 'inlineFactories' => $inline, 'hotPathTag' => $tag, 'sortedDefinitions' => $definitions] as $name => $value) {
            (new ReflectionProperty($dumper, $name))->setValue($dumper, $value);
        }
        (new ReflectionMethod($dumper, 'initializeMethodNamesMap'))->invoke($dumper, FactoryBase::class);

        return $dumper;
    }

    private function service(): Definition
    {
        return (new Definition())->setPublic(true);
    }

    private function read(PhpDumper $dumper, string $name): array
    {
        return (new ReflectionProperty($dumper, $name))->getValue($dumper);
    }

    private function render(PhpDumper $dumper, bool $file = false): string
    {
        return (new ReflectionMethod($dumper, $file ? 'addFileMap' : 'addMethodMap'))->invoke($dumper);
    }

    private function source(string $name, array $map): string
    {
        $code = '        $this->'.$name." = [\n";
        foreach ($map as $id => $method) {
            $code .= '            '.var_export($id, true).' => '.var_export($method, true).",\n";
        }

        return $code."        ];\n";
    }
}

class FactoryBase
{
    protected function getPageService()
    {
    }
}
