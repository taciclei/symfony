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
use Symfony\Component\EventDispatcher\EventDispatcher;

final class DispatcherCloneDuringDispatchTest extends TestCase
{
    public function testACloneInsideAListenerHasItsOwnRegistryAndCache()
    {
        foreach ([new EventDispatcher(), new class extends EventDispatcher {}] as $dispatcher) {
            $calls = [];
            $keep = static function () use (&$calls) { $calls[] = 'original'; };
            $dispatcher->addListener('keep', $keep);
            $dispatcher->dispatch(new stdClass(), 'keep');
            $dispatcher->addListener('run', static function () use ($dispatcher, $keep, &$calls) {
                $clone = clone $dispatcher;
                $clone->addListener('only-on-clone', static function () use (&$calls) { $calls[] = 'clone'; });
                $clone->removeListener('keep', $keep);
                $clone->dispatch(new stdClass(), 'only-on-clone');
                $clone->dispatch(new stdClass(), 'keep');
            });

            foreach ([1, 2] as $count) {
                $dispatcher->dispatch(new stdClass(), 'run');
                self::assertFalse($dispatcher->hasListeners('only-on-clone'));
                self::assertTrue($dispatcher->hasListeners('keep'));
                $dispatcher->dispatch(new stdClass(), 'keep');
                self::assertSame(1 + 2 * $count, count($calls));
            }
            self::assertSame(['original', 'clone', 'original', 'clone', 'original'], $calls);
        }
    }

    public function testSubclassReceivesPhpListenerError()
    {
        $dispatcher = new class extends EventDispatcher {
            public function getListeners(?string $eventName = null): array
            {
                return [[new stdClass(), 'missing']];
            }
        };

        $this->expectException(Error::class);
        $this->expectExceptionMessage('Call to undefined method stdClass::missing()');
        $dispatcher->dispatch(new stdClass());
    }
}
