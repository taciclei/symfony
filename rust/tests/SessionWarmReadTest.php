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
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBag;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionBagInterface;
use Symfony\Component\HttpFoundation\Session\SessionBagProxy;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

final class SessionWarmReadTest extends TestCase
{
    public function testEveryReadUsesTheCurrentBagAndCountsOnce()
    {
        foreach ([new MockArraySessionStorage(), (new ReflectionClass(NativeSessionStorage::class))->newInstanceWithoutConstructor()] as $storage) {
            $session = new Session($storage);
            if ($storage instanceof NativeSessionStorage) {
                (new ReflectionProperty($storage, 'started'))->setValue($storage, true);
            }
            $usage = &$session->getUsageIndex();
            $session->set('key', 'first');
            $session->set('null', null);
            $usage = 0;
            self::assertSame('first', $session->get('key'));
            self::assertNull($session->get('null', 'fallback'));
            self::assertSame('fallback', $session->get('missing', 'fallback'));
            self::assertSame(3, $usage);

            $replacement = new AttributeBag();
            $replacement->set('key', 'second');
            if ($storage instanceof NativeSessionStorage) {
                (new ReflectionProperty($storage, 'started'))->setValue($storage, false);
            }
            $session->registerBag($replacement);
            if ($storage instanceof NativeSessionStorage) {
                (new ReflectionProperty($storage, 'started'))->setValue($storage, true);
            }
            self::assertSame('second', $session->get('key'));
            self::assertSame(4, $usage);
        }
    }

    public function testCustomBagLookupsAndUsageCallbacksRemainObservable()
    {
        $reports = 0;
        $session = new class(new MockArraySessionStorage(), usageReporter: static function () use (&$reports) {
            ++$reports;
        }) extends Session {
            public int $reads = 0;

            public function getBag(string $name): SessionBagInterface
            {
                ++$this->reads;

                return parent::getBag($name);
            }
        };
        $session->set('answer', 42);
        $before = $reports;
        self::assertSame(42, $session->get('answer'));
        self::assertSame(42, $session->get('answer'));
        self::assertSame($before + 2, $reports);
        self::assertSame(3, $session->reads);
    }

    public function testInvalidAttributeBagStillCountsOneUseBeforeTheTypeError()
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('key', 'value');
        $wrong = new FlashBag();
        $wrong->setName('attributes');
        $session->registerBag($wrong);
        $usage = &$session->getUsageIndex();
        $usage = 0;
        try {
            $session->get('key');
            self::fail('Expected an attribute bag type error.');
        } catch (TypeError $error) {
            self::assertStringContainsString('Session::getAttributeBag()', $error->getMessage());
            self::assertSame(1, $usage);
        }
    }

    public function testStorageAndProxyChangesAreNeverMemoized()
    {
        $storage = new MockArraySessionStorage();
        $session = new Session($storage);
        $session->set('k', 'v');
        self::assertSame('v', $session->get('k'));
        $data = [];
        $usage = 0;
        $reports = 0;
        $bag = new AttributeBag();
        $bag->set('k', 'new');
        $storage->registerBag(new SessionBagProxy($bag, $data, $usage, static function () use (&$reports) { ++$reports; }));
        self::assertSame('new', $session->get('k'));
        self::assertSame(1, $usage);
        self::assertSame(1, $reports);

        $separate = 11;
        $storage->registerBag(new SessionBagProxy($bag, $data, $separate, null));
        self::assertSame('new', $session->get('k'));
        self::assertSame(12, $separate);
        self::assertSame(1, $usage);

        $plain = new AttributeBag();
        $plain->set('k', 'plain');
        $storage->registerBag($plain);
        self::assertSame('plain', $session->get('k'));
        self::assertSame(1, $usage);
    }
}
