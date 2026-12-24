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
use Symfony\Component\HttpFoundation\IpUtils;

final class IpCacheBoundaryTest extends TestCase
{
    private array $cache;

    protected function setUp(): void
    {
        $property = new ReflectionProperty(IpUtils::class, 'checkedIps');
        $this->cache = $property->getValue();
        $property->setValue(null, []);
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(IpUtils::class, 'checkedIps'))->setValue(null, $this->cache);
    }

    public function testHitRefreshesFalseValuesAndBreaksOldReferenceBindings()
    {
        $value = false;
        $property = new ReflectionProperty(IpUtils::class, 'checkedIps');
        $property->setValue(null, ['first' => &$value, 'null' => null, 'last' => true]);
        $get = new ReflectionMethod(IpUtils::class, 'getCacheResult');
        self::assertFalse($get->invoke(null, 'first'));
        $value = true;
        self::assertSame(['null' => null, 'last' => true, 'first' => false], $property->getValue());
        self::assertNull($get->invoke(null, 'null'));
        self::assertSame(['null', 'last', 'first'], array_keys($property->getValue()));
    }

    public function testCacheHitPrecedesValidationAndKeepsStoredScalar()
    {
        $property = new ReflectionProperty(IpUtils::class, 'checkedIps');
        $property->setValue(null, ["bad\0-*-v4" => '0', 'next' => true]);
        self::assertFalse(IpUtils::checkIp4("bad\0", '*'));
        self::assertSame(['next' => true, "bad\0-*-v4" => '0'], $property->getValue());
        $property->setValue(null, ['bad-*-v6' => true]);
        self::assertTrue(IpUtils::checkIp6('bad', '*'));
    }

    public function testPruningOccursBeforeInsertionOnlyAboveOneThousand()
    {
        $property = new ReflectionProperty(IpUtils::class, 'checkedIps');
        $property->setValue(null, array_fill(0, 1000, false));
        $set = new ReflectionMethod(IpUtils::class, 'setCacheResult');
        self::assertTrue($set->invoke(null, 'first-new', true));
        self::assertCount(1001, $property->getValue());
        self::assertFalse($set->invoke(null, 'second-new', false));
        $cache = $property->getValue();
        self::assertCount(502, $cache);
        self::assertSame(500, array_key_first($cache));
        self::assertSame('second-new', array_key_last($cache));
        self::assertTrue($cache['first-new']);
    }

    public function testPruningReleasesFreshValuesWhenDestructionClearsTheCacheAndThrows()
    {
        $cache = ['drop' => new class {
            public function __destruct()
            {
                (new ReflectionProperty(IpUtils::class, 'checkedIps'))->setValue(null, []);
                throw new RuntimeException('Cache release failed.');
            }
        }];
        for ($i = 0; $i < 499; ++$i) {
            $cache['old'.$i] = false;
        }
        $selected = new stdClass();
        $weak = WeakReference::create($selected);
        $cache['selected'] = $selected;
        unset($selected);
        for ($i = 0; $i < 500; ++$i) {
            $cache['keep'.$i] = true;
        }
        $property = new ReflectionProperty(IpUtils::class, 'checkedIps');
        $property->setValue(null, $cache);
        unset($cache);
        $ignore = ini_set('zend.exception_ignore_args', '0');
        try {
            try {
                (new ReflectionMethod(IpUtils::class, 'setCacheResult'))->invoke(null, 'written', true);
                self::fail('Destruction must fail.');
            } catch (RuntimeException $error) {
                self::assertSame('Cache release failed.', $error->getMessage());
                self::assertSame([], $property->getValue());
                self::assertNull($weak->get());
            }
        } finally {
            ini_set('zend.exception_ignore_args', $ignore);
        }
    }

    public function testPruningPublishesBeforeDestructionAndPreservesSelectedReferences()
    {
        $selected = false;
        $calls = [];
        $cache = ['drop' => new class($selected, $calls) {
            public function __construct(public bool &$selected, public array &$calls)
            {
            }

            public function __destruct()
            {
                $this->selected = true;
                $property = new ReflectionProperty(IpUtils::class, 'checkedIps');
                $cache = $property->getValue();
                $this->calls[] = [array_key_first($cache), count($cache), isset($cache['written']), in_array('symfony_rust_ip_cache_set', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];
                $cache['from-destructor'] = true;
                $property->setValue(null, $cache);
            }
        }];
        for ($i = 0; $i < 499; ++$i) {
            $cache['old'.$i] = false;
        }
        $cache['selected'] = &$selected;
        for ($i = 0; $i < 500; ++$i) {
            $cache['keep'.$i] = true;
        }
        $property = new ReflectionProperty(IpUtils::class, 'checkedIps');
        $property->setValue(null, $cache);
        unset($cache);
        self::assertFalse((new ReflectionMethod(IpUtils::class, 'setCacheResult'))->invoke(null, 'written', false));
        self::assertSame([['selected', 501, false, extension_loaded('symfony_rust')]], $calls);
        $cache = $property->getValue();
        self::assertCount(503, $cache);
        self::assertTrue($cache['selected']);
        self::assertTrue($cache['from-destructor']);
        self::assertFalse($cache['written']);
    }
}
