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
use Symfony\Component\DependencyInjection\Compiler\CheckArgumentsValidityPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

final class ArgumentValidityTest extends TestCase
{
    public function testEachCallStartsWithItsOwnPositionAndNames()
    {
        $container = new ContainerBuilder();
        $value = new stdClass();
        $item = $container->register('item');
        $item->setArguments([&$value, '_a0' => null, "\x7f" => 2, "\xff3" => false]);
        $item->addMethodCall('first', ['key' => true]);
        $item->addMethodCall('second', [0, 1, '_2' => 'end'], true);
        $item->addMethodCall('third', []);
        $pass = new CheckArgumentsValidityPass();
        $pass->process($container);
        $value = new stdClass();
        $pass->process($container);

        self::assertSame($value, $item->getArguments()[0]);
        self::assertFalse($item->hasErrors());
        self::assertSame(['second', [0, 1, '_2' => 'end'], true], $item->getMethodCalls()[1]);
    }

    public function testPositionalArgumentAfterANameIsReportedInBothLists()
    {
        $container = new ContainerBuilder();
        $item = $container->register('entry');
        $item->setArguments(['key' => 1, 2]);
        $item->addMethodCall('run', ['key' => 2, 3]);
        (new CheckArgumentsValidityPass(false))->process($container);

        self::assertSame([
            'Invalid constructor argument for service "entry": cannot use positional argument after named argument. Check your service definition.',
            'Invalid argument for method call "run" of service "entry": cannot use positional argument after named argument. Check your service definition.',
        ], $item->getErrors());
    }

    public function testMultipleErrorsRetainTheOriginalOrder()
    {
        $container = new ContainerBuilder();
        $item = $container->register('source');
        $item->setArguments([2 => 1, 'name' => 2, 4 => 3]);
        $item->addMethodCall('load', ['09' => true]);
        $item->addMethodCall('save', [0, 'key' => true, 1 => false]);
        (new CheckArgumentsValidityPass(false))->process($container);

        self::assertSame([
            'Invalid constructor argument 3 for service "source": argument 1 must be defined before. Check your service definition.',
            'Invalid constructor argument 5 for service "source": argument 2 must be defined before. Check your service definition.',
            'Invalid constructor argument for service "source": cannot use positional argument after named argument. Check your service definition.',
            'Invalid argument for method call "load" of service "source": integer expected but found string "09". Check your service definition.',
            'Invalid argument for method call "save" of service "source": cannot use positional argument after named argument. Check your service definition.',
        ], $item->getErrors());
    }

    public function testReusedPassSeesChangesAndStopsAtTheFirstError()
    {
        $container = new ContainerBuilder();
        $item = $container->register('entry');
        $item->setArguments([0, 'name' => 1])->addMethodCall('load', ['key' => 2]);
        $pass = new CheckArgumentsValidityPass();
        $pass->process($container);
        $item->addMethodCall('save', ['x-y' => false]);
        $item->addMethodCall('later', [8 => 'skipped']);

        try {
            $pass->process($container);
            self::fail('Expected an invalid method argument.');
        } catch (RuntimeException $e) {
            self::assertSame('Invalid argument for method call "save" of service "entry": integer expected but found string "x-y". Check your service definition.', $e->getMessage());
            self::assertSame([$e->getMessage()], $item->getErrors());
        }
    }

    public function testOverriddenGettersAndExcludedServices()
    {
        $container = new ContainerBuilder();
        $item = new class extends Definition {
            public array $log = [];

            public function getArguments(): array
            {
                $this->log[] = 'constructor';

                return ['key' => true];
            }

            public function getMethodCalls(): array
            {
                $this->log[] = 'calls';

                return [['load', ['name' => true, 0 => 1]]];
            }
        };
        $container->setDefinition('item', $item);
        $excluded = $container->register('skip')->addTag('container.excluded')->setArguments([5 => 2]);
        (new CheckArgumentsValidityPass(false))->process($container);
        self::assertSame(['constructor', 'calls'], $item->log);
        self::assertTrue($item->hasErrors());
        self::assertFalse($excluded->hasErrors());
    }

    public function testMatchResetsAPreviousPcreErrorOnlyForNonemptyLists()
    {
        $container = new ContainerBuilder();
        $item = $container->register('item');
        $pass = new CheckArgumentsValidityPass();
        $item->setArguments(['key' => true]);
        $pass->process($container);
        $item->setArguments([]);
        preg_match('//u', "\xff");
        $pass->process($container);
        $afterEmpty = preg_last_error();
        $item->setArguments(['key' => true]);
        $pass->process($container);
        $afterMatch = preg_last_error();
        self::assertSame(\PREG_BAD_UTF8_ERROR, $afterEmpty);
        self::assertSame(\PREG_NO_ERROR, $afterMatch);
    }
}
