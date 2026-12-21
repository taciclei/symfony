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
use Symfony\Component\Config\Resource\ClassExistenceResource;
use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\Config\Resource\ResourceInterface;
use Symfony\Component\Config\Resource\SelfCheckingResourceChecker;
use Symfony\Component\Config\Resource\SelfCheckingResourceInterface;
use Symfony\Component\Config\Resource\SkippingResourceChecker;
use Symfony\Component\Config\ResourceCheckerConfigCache;
use Symfony\Component\Config\ResourceCheckerInterface;

final class ConfigTrackingTest extends TestCase
{
    private string $path;
    private string $meta;
    private array $cache;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'sf-config-');
        $this->meta = $this->path.'.custom';
        $cache = new ReflectionProperty(SelfCheckingResourceChecker::class, 'cache');
        $this->cache = $cache->getValue();
        $cache->setValue(null, []);
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(SelfCheckingResourceChecker::class, 'cache'))->setValue(null, $this->cache);
        foreach ([$this->path, $this->meta, $this->meta.'.json'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function testOnlyTheJsonViewUsesPublicPropertyNames()
    {
        $cache = new ResourceCheckerConfigCache($this->path, [new SkippingResourceChecker()], $this->meta);
        $resource = new ConfigTrackingRecord('hé/東京', ['inner' => new ConfigTrackingRecord('ß', [])]);
        $input = ['key' => $resource];
        $expected = serialize($input);
        for ($i = 0; $i < 2; ++$i) {
            $cache->write('data'.$i, $input);
            self::assertSame('data'.$i, file_get_contents($this->path));
            self::assertSame($expected, file_get_contents($this->meta));
            self::assertSame(['resources' => ['key' => [
                '@type' => ConfigTrackingRecord::class,
                'name' => 'hé/東京',
                'options' => ['inner' => ['@type' => ConfigTrackingRecord::class, 'name' => 'ß', 'options' => []]],
            ]]], json_decode(file_get_contents($this->meta.'.json'), true, flags: \JSON_THROW_ON_ERROR));
            self::assertTrue($cache->isFresh());
        }
    }

    public function testReusedObjectsAndEmptyMetadata()
    {
        $cache = new ResourceCheckerConfigCache($this->path, [new SkippingResourceChecker()], $this->meta);
        $item = new FileResource(__FILE__);
        $cache->write('original', [$item, $item]);
        self::assertSame(serialize([$item, $item]), file_get_contents($this->meta));
        $data = json_decode(file_get_contents($this->meta.'.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($data['resources'][0], $data['resources'][1]);
        self::assertSame(FileResource::class, $data['resources'][1]['@type']);
        $cache->write('new', []);
        self::assertSame('{"resources":[]}', file_get_contents($this->meta.'.json'));
        self::assertTrue($cache->isFresh());
    }

    public function testFirstSupportingCheckerOwnsTheDecision()
    {
        $file = new FileResource(__FILE__);
        $check = new SelfCheckingResourceChecker();
        $skip = new SkippingResourceChecker([FileResource::class]);
        $cache = $this->prepare([$check], [$file], 1);
        self::assertFalse($cache->isFresh());
        self::assertFalse($cache->isFresh());
        self::assertTrue((new ResourceCheckerConfigCache($this->path, [$skip, $check], $this->meta))->isFresh());
        self::assertFalse((new ResourceCheckerConfigCache($this->path, [$check, $skip], $this->meta))->isFresh());
        self::assertTrue((new ResourceCheckerConfigCache($this->path, [new SkippingResourceChecker([stdClass::class])], $this->meta))->isFresh());
    }

    public function testFileAndExistenceKeysDoNotCollide()
    {
        $check = new SelfCheckingResourceChecker();
        $file = new FileResource(__FILE__);
        $exists = new FileExistenceResource(__FILE__);
        self::assertFalse($check->isFresh($file, 1));
        self::assertTrue($check->isFresh($exists, 1));
        $cache = $this->prepare([new SkippingResourceChecker([FileResource::class]), $check], [$file, $exists], 1);
        self::assertTrue($cache->isFresh());
        self::assertTrue($cache->isFresh());
    }

    public function testMetadataTimestampSeparatesCachedDecisions()
    {
        $check = new SelfCheckingResourceChecker();
        $cache = $this->prepare([$check], [new FileResource(__FILE__)], 1);
        self::assertFalse($cache->isFresh());
        touch($this->meta, time() + 60);
        clearstatcache();
        self::assertTrue($cache->isFresh());
        self::assertTrue($cache->isFresh());
        touch($this->meta, 1);
        clearstatcache();
        self::assertFalse($cache->isFresh());
    }

    public function testAnUncachedItemRunsBeforeACachedFailure()
    {
        $check = new SelfCheckingResourceChecker();
        $file = new FileResource(__FILE__);
        self::assertFalse($check->isFresh($file, 1));
        ConfigTrackingObserver::$calls = [];
        $cache = $this->prepare([$check], [new ConfigTrackingObserver(), $file, new ConfigTrackingObserver()], 1);
        self::assertFalse($cache->isFresh());
        self::assertFalse($cache->isFresh());
        self::assertSame(['name', 1, 'name'], ConfigTrackingObserver::$calls);
    }

    public function testCheckerIgnoresResourcesThatDoNotSupportSelfChecking()
    {
        $check = new SelfCheckingResourceChecker();
        $resource = new ClassExistenceResource(stdClass::class, true);
        $cache = $this->prepare([$check], [new ConfigTrackingRecord('x', []), $resource], 1);
        self::assertTrue($cache->isFresh());
        self::assertTrue($cache->isFresh());
    }

    public function testCheckerSubclassAndIteratorKeepTheirCalls()
    {
        $check = new class extends SkippingResourceChecker {
            public array $seen = [];

            public function supports(ResourceInterface $metadata): bool
            {
                $this->seen[] = $metadata::class;

                return true;
            }

            public function isFresh(ResourceInterface $resource, int $timestamp): bool
            {
                $this->seen[] = $timestamp;

                return false;
            }
        };
        $cache = $this->prepare([$check], [new FileResource(__FILE__)], 5);
        self::assertFalse($cache->isFresh());
        $iterable = new ArrayIterator([$check]);
        self::assertFalse((new ResourceCheckerConfigCache($this->path, $iterable, $this->meta))->isFresh());
        self::assertSame([FileResource::class, 5, FileResource::class, 5], $check->seen);
    }

    public function testAnExceptionInSupportsStillEscapes()
    {
        $check = new class implements ResourceCheckerInterface {
            public function supports(ResourceInterface $metadata): bool
            {
                throw new LogicException('checker reached');
            }

            public function isFresh(ResourceInterface $resource, int $timestamp): bool
            {
                throw new LogicException('unreachable');
            }
        };
        $cache = $this->prepare([$check, new SkippingResourceChecker()], [new FileResource(__FILE__)], 1);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('checker reached');
        $cache->isFresh();
    }

    private function prepare(array $checkers, array $resources, int $mtime): ResourceCheckerConfigCache
    {
        file_put_contents($this->meta, serialize($resources));
        touch($this->meta, $mtime);
        clearstatcache();

        return new ResourceCheckerConfigCache($this->path, $checkers, $this->meta);
    }
}

class ConfigTrackingRecord implements ResourceInterface
{
    public function __construct(private string $name, protected array $options)
    {
    }

    public function __toString(): string
    {
        return $this->name;
    }
}

final class ConfigTrackingObserver implements SelfCheckingResourceInterface
{
    public static array $calls = [];

    public function __toString(): string
    {
        self::$calls[] = 'name';

        return 'config-tracking-observer';
    }

    public function isFresh(int $timestamp): bool
    {
        self::$calls[] = $timestamp;

        return true;
    }
}
