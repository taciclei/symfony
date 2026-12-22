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

final class ServiceHeadersTest extends TestCase
{
    public function testSplitSignaturesRespectHotTagsAndInlineFactories()
    {
        $builder = new ContainerBuilder();
        $builder->register('warm', stdClass::class)->setPublic(true)->addTag('app.hot');
        $builder->register('cold', stdClass::class)->setPublic(true)->setShared(false);
        $builder->compile();
        $dumper = new PhpDumper($builder);
        foreach ([false, true, false] as $inline) {
            $files = $dumper->dump(['as_files' => true, 'hot_path_tag' => 'app.hot', 'inline_factories' => $inline]);
            $source = implode('', $files);
            self::assertStringContainsString('protected static function getWarmService($container)', $source);
            self::assertStringContainsString($inline ? 'protected static function getColdService($container)' : 'public static function do($container, $lazyLoad = true)', $source);
            self::assertSame(!$inline, in_array('getColdService.php', array_map('basename', array_keys($files)), true));
        }
    }

    public function testGeneratedCommentsKeepReservedNamesAndEscapedBytes()
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump();
        $service = new ReflectionMethod($dumper, 'addService');
        $definition = (new Definition('\\\\Store\\Item'))->setAutowired(true)->setLazy(true)->addError('Unavailable');
        foreach (['a_b' => 'getABService', 'aB' => 'getAB2Service', "z*/\0\xff" => "getZ\xffService"] as $id => $method) {
            foreach ([false, true] as $public) {
                $definition->setPublic($public);
                [$path, $code] = $service->invoke($dumper, $id, $definition);
                $label = $public ? 'public' : 'private';
                self::assertNull($path);
                self::assertStringContainsString("Gets the $label '".str_replace('*/', '*\/', $id)."' shared autowired service.", $code);
                self::assertStringContainsString('@return \Store\Item', $code);
                self::assertStringContainsString("protected static function $method(\$container, \$lazyLoad = true)", $code);
            }
        }
    }

    public function testDefinitionOverridesAndBuilderLookupsRemainObservable()
    {
        $builder = new class extends ContainerBuilder {
            public array $resolved = [];

            public function resolveEnvPlaceholders(mixed $value, string|bool|null $format = null, ?array &$usedEnvs = null): mixed
            {
                $this->resolved[] = $value;

                return 'Alias' === $value ? 'Resolved' : $value;
            }
        };
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump();
        $definition = new class('Alias') extends Definition {
            public int $reads = 0;

            public function isAutowired(): bool
            {
                return 1 === ++$this->reads;
            }
        };
        $definition->addError('Unavailable');
        $service = new ReflectionMethod($dumper, 'addService');
        foreach ([true, false] as $wired) {
            $builder->resolved = [];
            [, $code] = $service->invoke($dumper, 'item', $definition);
            self::assertSame(['Alias', '@return \Resolved'], array_slice($builder->resolved, 0, 2));
            self::assertSame($wired, str_contains($code, ' autowired service.'));
        }
        self::assertSame(2, $definition->reads);
    }
}
