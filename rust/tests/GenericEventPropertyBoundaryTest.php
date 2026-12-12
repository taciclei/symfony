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
use Symfony\Component\EventDispatcher\GenericEvent;

final class GenericEventPropertyBoundaryTest extends TestCase
{
    public function testArgumentAssignmentReadsAPropertyHookOnce()
    {
        $event = new class extends GenericEvent {
            public int $reads = 0;
            protected array $arguments = [] {
                &get {
                    ++$this->reads;

                    return $this->arguments;
                }
            }
        };
        $event->setArgument('key', 42);

        self::assertSame(1, $event->reads);
        self::assertSame(['key' => 42], $event->getArguments());
    }

    public function testArgumentAssignmentUsesTheArrayReturnedByTheFirstHookCall()
    {
        $event = new class extends GenericEvent {
            private array $first = [];
            private array $second = [];
            public int $reads = 0;
            protected array $arguments = [] {
                &get {
                    if (1 === ++$this->reads) {
                        return $this->first;
                    }

                    return $this->second;
                }
            }

            public function snapshot(): array
            {
                return [$this->first, $this->second];
            }
        };
        $event->setArgument('key', 42);

        self::assertSame([['key' => 42], []], $event->snapshot());
        self::assertSame(1, $event->reads);
    }
}
