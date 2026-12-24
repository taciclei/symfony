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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\UrlHelper;

final class UrlGuardTest extends TestCase
{
    public function testSchemeRulesAndEmbeddedSeparators()
    {
        $request = new UrlGuardRequest();
        $helper = new UrlHelper(new RequestStack([$request]));
        for ($i = 0; $i < 2; ++$i) {
            foreach (['A0+.z-X:value', 'z:', 'a://b', '//host', '/local?u=https://host', "a\0b://c", str_repeat('a', 4096).':x'] as $url) {
                self::assertSame($url, $helper->getAbsoluteUrl($url));
            }
            foreach (['0x:x', 'a_b:c', 'a/b:c', ':empty', "a\0b:c", "\xff:x"] as $path) {
                self::assertSame('uri:/dir/'.$path, $helper->getAbsoluteUrl($path));
            }
            self::assertSame('relative:tel:1', $helper->getRelativePath('tel:1'));
            self::assertSame('x://y', $helper->getRelativePath('x://y'));
        }
    }

    public function testExternalInputsLeaveUninitializedPropertiesAlone()
    {
        $helper = (new ReflectionClass(UrlHelper::class))->newInstanceWithoutConstructor();
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame('//host', $helper->getAbsoluteUrl('//host'));
            self::assertSame('mailto:user', $helper->getAbsoluteUrl('mailto:user'));
            self::assertSame('//host', $helper->getRelativePath('//host'));
        }
        $this->expectException(Error::class);
        $this->expectExceptionMessage('::$requestStack must not be accessed before initialization');
        $helper->getAbsoluteUrl('/file');
    }

    public function testShortCircuitsPreserveAnEarlierPcreError()
    {
        $helper = new UrlHelper(new RequestStack());
        $helper->getAbsoluteUrl('warm');
        $helper->getRelativePath('warm');
        preg_match('//u', "\xff");
        self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
        self::assertSame('a://b', $helper->getAbsoluteUrl('a://b'));
        self::assertSame('//host', $helper->getAbsoluteUrl('//host'));
        self::assertSame('x:y', $helper->getRelativePath('x:y'));
        self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
        self::assertSame('/path', $helper->getAbsoluteUrl('/path'));
        self::assertSame(\PREG_NO_ERROR, preg_last_error());
    }

    public function testChangedPcreLimitsStillAffectTheSchemeCheck()
    {
        $helper = new UrlHelper(new RequestStack([new UrlGuardRequest()]));
        $helper->getAbsoluteUrl('warm');
        $previous = ini_set('pcre.backtrack_limit', '0');
        try {
            $matches = preg_match('/^[a-z][a-z0-9+.-]*:/i', 'mailto:x');
            $error = preg_last_error();
            self::assertSame($matches ? 'mailto:x' : 'uri:/dir/mailto:x', $helper->getAbsoluteUrl('mailto:x'));
            self::assertSame($error, preg_last_error());
        } finally {
            ini_set('pcre.backtrack_limit', $previous);
            preg_match('//', '');
        }
        self::assertSame('mailto:x', $helper->getAbsoluteUrl('mailto:x'));
    }

    public function testDirectoryUsesTheLivePathAndPropagatesExceptions()
    {
        $request = new UrlGuardRequest();
        $helper = new UrlHelper(new RequestStack([$request]));
        foreach (['/a/b' => '/a/', '/' => '/', '/dir/' => '/dir/', '' => '/', 'relative' => '/', '/x//y' => '/x//'] as $path => $prefix) {
            $request->info = $path;
            self::assertSame('uri:'.$prefix.'item', $helper->getAbsoluteUrl('item'));
        }
        $request->failure = new LogicException('failed');
        try {
            $helper->getAbsoluteUrl('item');
            self::fail('Expected the original path exception.');
        } catch (LogicException $error) {
            self::assertSame($request->failure, $error);
        }
        $request->failure = null;
        self::assertSame('uri:/x//item', $helper->getAbsoluteUrl('item'));
    }

    public function testReferencesAreCapturedBeforeTheNextGetterRuns()
    {
        $request = new UrlGuardRequest();
        $helper = new UrlHelper(new RequestStack([$request]));
        foreach (['q=1', '', '0', "q=\0x", 'a?b'] as $query) {
            $request->uri = '/index.php/dir/path?'.$query;
            $request->info = '/dir/path';
            $request->events = [];
            self::assertSame('https://host/index.php/dir/path?'.$query.'#id', $helper->getAbsoluteUrl('#id'));
            self::assertSame(['uri', 'info', 'base', 'host'], $request->events);
        }
        $request->uri = '/index.php?old';
        $request->info = '/';
        self::assertSame('https://host/index.php?new', $helper->getAbsoluteUrl('?new'));
        $request->uri = '/index.php';
        $request->info = '/';
        self::assertSame('https://host/index.php#id', $helper->getAbsoluteUrl('#id'));
    }

    public function testReplacingTheStackChangesTheDispatchOnEveryCall()
    {
        $request = new UrlGuardRequest();
        $stack = new class($request) extends RequestStack {
            public function __construct(public ?Request $main)
            {
            }

            public function &getMainRequest(): ?Request
            {
                return $this->main;
            }
        };
        $helper = new UrlHelper(new RequestStack([$request]));
        self::assertSame('https://host/a', $helper->getAbsoluteUrl('/a'));
        self::assertSame('https://host/b', $helper->getAbsoluteUrl('/b'));
        $property = new ReflectionProperty(UrlHelper::class, 'requestStack');
        $property->setValue($helper, $stack);
        self::assertSame('https://host/c', $helper->getAbsoluteUrl('/c'));
        $stack->main = null;
        self::assertSame('/d', $helper->getAbsoluteUrl('/d'));
        $property->setValue($helper, new RequestStack([$request]));
        self::assertSame('https://host/e', $helper->getAbsoluteUrl('/e'));
    }
}

final class UrlGuardRequest extends Request
{
    public string $info = '/dir/path';
    public string $uri = '/dir/path?x';
    public array $events = [];
    public ?LogicException $failure = null;

    public function &getRequestUri(): string
    {
        $this->events[] = 'uri';

        return $this->uri;
    }

    public function &getPathInfo(): string
    {
        if ($this->failure) {
            throw $this->failure;
        }
        $this->uri = '/changed?later';
        $this->events[] = 'info';

        return $this->info;
    }

    public function getBaseUrl(): string
    {
        $this->events[] = 'base';
        $this->info = '/changed';

        return '/index.php';
    }

    public function getSchemeAndHttpHost(): string
    {
        $this->events[] = 'host';

        return 'https://host';
    }

    public function getUriForPath(string $path): string
    {
        return 'uri:'.$path;
    }

    public function getRelativeUriForPath(string $path): string
    {
        return 'relative:'.$path;
    }
}
