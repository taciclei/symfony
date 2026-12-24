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

final class GenericEventBoundaryTest extends TestCase
{
    public function testNullNumericAndBinaryKeysKeepArraySemantics()
    {
        $event = new GenericEvent(null, ['0' => null, '01' => false, "a\0\xff" => 1]);
        self::assertTrue($event->hasArgument('0'));
        self::assertTrue(isset($event['0']));
        self::assertNull($event['0']);
        self::assertSame($event, $event->setArgument("a\0\xff", 2));
        self::assertSame([0 => null, '01' => false, "a\0\xff" => 2], $event->getArguments());
        unset($event['01']);
        self::assertFalse($event->hasArgument('01'));
    }

    public function testReferencesAndCopyOnWrite()
    {
        $value = 1;
        $event = new GenericEvent(null, ['value' => &$value, 'plain' => 2]);
        $copy = clone $event;
        $snapshot = $event->getArguments();
        $iterator = $event->getIterator();
        $event->setArgument('value', 3)->setArgument('plain', 4);
        self::assertSame(3, $value);
        self::assertSame(['value' => 3, 'plain' => 2], $copy->getArguments());
        self::assertSame($snapshot, iterator_to_array($iterator));
        unset($event['value']);
        self::assertSame(3, $value);
    }

    public function testTypedReferencesRejectInvalidAssignments()
    {
        $owner = new class {
            public int $value = 1;
        };
        $event = new GenericEvent(null, ['value' => &$owner->value]);
        try {
            $event->setArgument('value', new stdClass());
            self::fail('A typed reference must reject an object.');
        } catch (TypeError) {
            self::assertSame(1, $owner->value);
            self::assertSame(1, $event->getArgument('value'));
        }
    }

    public function testGetArgumentCallsOverridesThroughTheSelectedBackend()
    {
        $event = new class extends GenericEvent {
            public array $frames = [];

            public function hasArgument(string $key): bool
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                $this->setArguments([$key => 'from override']);

                return true;
            }
        };
        self::assertSame('from override', $event->getArgument('key'));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_generic_get', $event->frames, true));
    }

    public function testMissingArgumentKeepsBinaryExceptionMessage()
    {
        $key = "missing\0\xff";
        try {
            (new GenericEvent())->getArgument($key);
            self::fail('Missing arguments must throw.');
        } catch (InvalidArgumentException $error) {
            self::assertSame(sprintf('Argument "%s" not found.', $key), $error->getMessage());
        }
    }

    public function testOffsetMethodsKeepVirtualCallsAndWeakCoercion()
    {
        $event = new class extends GenericEvent {
            public array $calls = [];

            public function getArgument(string $key): mixed
            {
                $this->calls[] = ['get', $key];

                return 42;
            }

            public function setArgument(string $key, mixed $value): static
            {
                $this->calls[] = ['set', $key, $value];

                return $this;
            }

            public function hasArgument(string $key): bool
            {
                $this->calls[] = ['has', $key];

                return false;
            }
        };
        self::assertSame(42, $event[12]);
        $event[13] = true;
        self::assertFalse(isset($event[14]));
        unset($event[15]);
        self::assertSame([['get', '12'], ['set', '13', true], ['has', '14'], ['has', '15']], $event->calls);
    }

    public function testUnsetDoesNotConvertTheOriginalStringableKey()
    {
        $event = new GenericEvent(null, ['key' => true]);
        $key = new class implements Stringable {
            public function __toString(): string
            {
                return 'key';
            }
        };
        try {
            unset($event[$key]);
            self::fail('The original object is not a valid array offset.');
        } catch (TypeError) {
            self::assertTrue($event->hasArgument('key'));
        }
    }

    public function testOverrideCanInitializeAnUnsetArgumentsProperty()
    {
        $event = new class extends GenericEvent {
            public function __construct()
            {
                unset($this->arguments);
            }

            public function hasArgument(string $key): bool
            {
                $this->arguments = [$key => 42];

                return true;
            }
        };
        self::assertSame(42, $event->getArgument('key'));
    }

    public function testOverrideCanUnsetTheArgumentsPropertyBeforeReading()
    {
        $event = new class(null, ['key' => 42]) extends GenericEvent {
            public function hasArgument(string $key): bool
            {
                unset($this->arguments);

                return true;
            }
        };
        $this->expectException(Error::class);
        $this->expectExceptionMessage('must not be accessed before initialization');
        $event->getArgument('key');
    }

    public function testSetArgumentInitializesAnUnsetArgumentsProperty()
    {
        $event = new class extends GenericEvent {
            public function __construct()
            {
                unset($this->arguments);
            }
        };
        $event->setArgument('key', 42);
        self::assertSame(['key' => 42], $event->getArguments());
    }

    public function testReplacingAnArgumentAllowsDestructorReentry()
    {
        $event = new GenericEvent();
        $event->setArgument('value', new class($event) {
            public function __construct(private GenericEvent $event)
            {
            }

            public function __destruct()
            {
                $this->event->setArguments(['reentered' => true]);
            }
        });
        $event->setArgument('value', 'replacement');
        self::assertSame(['reentered' => true], $event->getArguments());
    }
}
