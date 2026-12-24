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
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Compiler\AbstractRecursivePass;
use Symfony\Component\DependencyInjection\Compiler\AnalyzeServiceReferencesPass;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class CompilerPassResourcesTest extends TestCase
{
    public function testCompilerKeepsTheFirstRegistrationOrder()
    {
        $builder = new ContainerBuilder();
        $reference = new ContainerBuilder();
        foreach ($builder->getCompilerPassConfig()->getPasses() as $pass) {
            $reference->addObjectResource($pass);
        }
        $builder->compile();

        $files = $this->files($reference);
        self::assertNotEmpty($files);
        self::assertSame($files, array_values(array_intersect($this->files($builder), $files)));
    }

    public function testNestedPassesAndAnApplicationTraitKeepTheirFiles()
    {
        $builder = new ContainerBuilder();
        $custom = new class extends AbstractRecursivePass {
            use ApplicationResourceTrait;
        };
        $config = $builder->getCompilerPassConfig();
        $recursive = new AnalyzeServiceReferencesPass();
        $config->setOptimizationPasses([$recursive, $recursive, $recursive, $custom, $recursive, new ResolveClassPass(), $recursive, $recursive]);
        $builder->compile();

        $files = $this->files($builder);
        self::assertContains(__FILE__, $files);
        foreach ([CompilerPassInterface::class, AbstractRecursivePass::class, AnalyzeServiceReferencesPass::class] as $class) {
            self::assertContains((new ReflectionClass($class))->getFileName(), $files);
        }
        self::assertSame($files, array_values(array_unique($files)));
    }

    public function testResourceTrackingCanBeDisabled()
    {
        $builder = new ContainerBuilder();
        $builder->setResourceTracking(false);
        $builder->compile();
        self::assertSame([], $builder->getResources());
    }

    public function testOverriddenRegistrationObservesEveryPassInOrder()
    {
        $builder = new class extends ContainerBuilder {
            public array $passes = [];

            public function addObjectResource(object|string $object): static
            {
                if ($object instanceof CompilerPassInterface) {
                    $this->passes[] = $object;
                }

                return parent::addObjectResource($object);
            }
        };
        $passes = $builder->getCompilerPassConfig()->getPasses();
        $builder->compile();

        self::assertSame($passes, $builder->passes);
    }

    public function testCompilationReplacesAnExistingResourceWithoutMovingIt()
    {
        $file = (new ReflectionClass(CompilerPassInterface::class))->getFileName();
        $original = new FileResource($file);
        $builder = new ContainerBuilder();
        $builder->addResource($original);
        $builder->compile();

        self::assertNotSame($original, $builder->getResources()[0]);
        self::assertSame($file, (string) $builder->getResources()[0]);
    }

    private function files(ContainerBuilder $builder): array
    {
        return array_values(array_map('strval', array_filter($builder->getResources(), static fn ($resource) => $resource instanceof FileResource)));
    }
}

trait ApplicationResourceTrait
{
}
