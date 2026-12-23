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
use Symfony\Component\DependencyInjection\Compiler\ResettableServicePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\ServicesResetter;

final class ResettablePassTest extends TestCase
{
    public function testSparseDeclarationsKeepOrderAndStripOnlyOneQuestionMark()
    {
        [$builder, $resetter] = $this->newBuilder();
        $builder->register('reader')->setTags(['kernel.reset' => [
            3 => ['method' => '??clear', 'on_shutdown' => 'only'],
            7 => ['method' => 'reset', 'on_invalid' => 'ignore', 'on_shutdown' => 'flag'],
            2 => ['method' => '?'],
            8 => ['method' => "?\0binary"],
            10 => ['method' => 'reset', 'on_invalid' => 'Ignore'],
        ]]);

        (new ResettableServicePass())->process($builder);

        $this->assertSame([
            ['?clear', true, 'only'],
            ['reset', true, 'flag'],
            ['', true, null],
            ["\0binary", true, null],
            ['reset', false, null],
        ], $resetter->getArgument(1)['reader']);
        $reference = $resetter->getArgument(0)->getValues()['reader'];
        $this->assertSame(ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE, $reference->getInvalidBehavior());
        $this->assertSame('reader', (string) $reference);
    }

    public function testEarlierWritesSurviveALaterInvalidMethod()
    {
        [$builder, $resetter] = $this->newBuilder();
        $service = $builder->register('worker')->setShared(false)
            ->addTag('container.tracked_for_reset', ['method' => ['before', true, 'only']])
            ->addTag('kernel.reset', ['method' => '?first'])
            ->addTag('kernel.reset', ['method' => 'bad', 'on_shutdown' => 'invalid'])
            ->addTag('kernel.reset', ['method' => 'last']);

        try {
            (new ResettableServicePass())->process($builder);
            $this->fail('Expected a bad shutdown mode.');
        } catch (RuntimeException $e) {
            $this->assertSame('The "on_shutdown" attribute of tag "kernel.reset" on service "worker" must be "flag" or "only".', $e->getMessage());
        }
        $this->assertSame([
            ['method' => ['before', true, 'only']],
            ['method' => ['first', true, null]],
        ], $service->getTag('container.tracked_for_reset'));
        $this->assertSame([null, []], $resetter->getArguments());
    }

    public function testAnOverriddenTagWriterCanChangeALaterMethodByReference()
    {
        [$builder] = $this->newBuilder();
        $service = new class extends Definition {
            public string $next = 'early';

            public function addTag(string $name, array $attributes = []): static
            {
                if ('container.tracked_for_reset' === $name) {
                    $this->next = '?later';
                }

                return parent::addTag($name, $attributes);
            }
        };
        $builder->setDefinition('listener', $service)->setShared(false)
            ->addTag('kernel.reset', ['method' => 'first'])
            ->addTag('kernel.reset', ['method' => &$service->next]);

        (new ResettableServicePass())->process($builder);
        $service->next = 'after';
        $this->assertSame([
            ['method' => ['first', false, null]],
            ['method' => ['later', true, null]],
        ], $service->getTag('container.tracked_for_reset'));
    }

    public function testSharedServicesWithNoMethodsStillHaveAReference()
    {
        [$builder, $resetter] = $this->newBuilder();
        $builder->register('0')->setTags(['kernel.reset' => []]);
        $builder->register('01')->addTag('kernel.reset', ['method' => 'clear']);

        (new ResettableServicePass())->process($builder);

        $this->assertSame([0, '01'], array_keys($resetter->getArgument(0)->getValues()));
        $this->assertSame(['01' => [['clear', false, null]]], $resetter->getArgument(1));
    }

    public function testANonSharedServiceWithNoMethodsLeavesNoResetter()
    {
        [$builder, $resetter] = $this->newBuilder();
        $builder->setDefinition('original', $resetter);
        $builder->setAlias('services_resetter', 'original');
        $builder->register('worker')->setShared(false)->setTags(['kernel.reset' => []]);

        (new ResettableServicePass())->process($builder);

        $this->assertFalse($builder->has('services_resetter'));
        $this->assertSame($resetter, $builder->getDefinition('original'));
        $this->assertSame([null, []], $resetter->getArguments());
    }

    public function testThePrefixCheckAndSubstringEachConvertTheMethod()
    {
        [$builder, $resetter] = $this->newBuilder();
        $name = new class implements Stringable {
            public int $conversions = 0;

            public function __toString(): string
            {
                return '?converted'.++$this->conversions;
            }
        };
        $builder->register('reader')->addTag('kernel.reset', ['method' => $name]);

        (new ResettableServicePass())->process($builder);

        $this->assertSame(2, $name->conversions);
        $this->assertSame(['reader' => [['converted2', true, null]]], $resetter->getArgument(1));
    }

    public function testTheResetterDoesNotKeepNonSharedInstancesAlive()
    {
        [$builder] = $this->newBuilder();
        $builder->register('temporary', ResettablePassWorker::class)->setShared(false)->setPublic(true)
            ->addTag('kernel.reset', ['method' => '?missing'])
            ->addTag('kernel.reset', ['method' => 'reset', 'on_shutdown' => 'flag'])
            ->addTag('kernel.reset', ['method' => 'close', 'on_shutdown' => 'only']);
        $builder->addCompilerPass(new ResettableServicePass());
        $builder->compile();

        $resetter = $builder->get('services_resetter');
        $worker = $builder->get('temporary');
        $other = $builder->get('temporary');
        $weak = WeakReference::create($other);
        unset($other);
        $this->assertNull($weak->get());
        $resetter->reset();
        $this->assertSame([false], $worker->events);
        $resetter->reset(true);
        $resetter->reset(true);
        $this->assertSame([false, true, 'close'], $worker->events);
    }

    private function newBuilder(): array
    {
        $builder = new ContainerBuilder();
        $resetter = $builder->register('services_resetter', ServicesResetter::class)->setPublic(true)->setArguments([null, []]);

        return [$builder, $resetter];
    }
}

class ResettablePassWorker
{
    public array $events = [];

    public function reset(bool $shutdown = false): void
    {
        $this->events[] = $shutdown;
    }

    public function close(): void
    {
        $this->events[] = 'close';
    }
}
