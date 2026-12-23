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
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequestEntityTagsTest extends TestCase
{
    public function testOnlyTheFirstHeaderIsSplitOnEveryRead()
    {
        $request = new Request();
        self::assertSame([], $request->getETags());

        foreach (['', ', , ,', '  ', "  a ,\tb, c ", '"a,b", W/"x",*', "x,\v y", "x,\f y", "a\0b,c", 'été, b', str_repeat('x', 512), str_repeat('x', 513)] as $line) {
            $request->headers->set('If-None-Match', [$line, '"ignored"']);
            $expected = preg_split('/\s*,\s*/', $line, -1, \PREG_SPLIT_NO_EMPTY);
            $tags = $request->getETags();
            self::assertSame($expected, $tags);
            $tags[0] = 'changed';
            self::assertSame($expected, $request->getETags());
        }
        $request->headers->remove('If-None-Match');
        self::assertSame([], $request->getETags());
    }

    public function testConditionalResponseUsesTheSameSeparatorsAndDateFallback()
    {
        $date = 'Wed, 01 Jan 2025 00:00:00 GMT';
        $request = new Request(server: ['HTTP_IF_MODIFIED_SINCE' => $date]);
        foreach (['"x"' => true, '"y", W/"x" ,' => true, '*' => true, ' "x"' => false, '"x" ' => false, '"y"' => false, ', ,' => true] as $line => $matches) {
            $request->headers->set('If-None-Match', $line);
            $response = new Response('content', headers: ['ETag' => 'W/"x"', 'Last-Modified' => $date]);
            self::assertSame($matches, $response->isNotModified($request), $line);
            self::assertSame($matches ? 304 : 200, $response->getStatusCode());
        }
    }

    public function testReadClearsAnEarlierPcreError()
    {
        $request = new Request(server: ['HTTP_IF_NONE_MATCH' => 'a,b']);
        preg_match('/./u', "\xff");
        $before = preg_last_error();
        $tags = $request->getETags();
        $after = preg_last_error();

        self::assertSame(\PREG_BAD_UTF8_ERROR, $before);
        self::assertSame(['a', 'b'], $tags);
        self::assertSame(\PREG_NO_ERROR, $after);
    }

    public function testPcreLimitIsPreserved()
    {
        $request = new Request(server: ['HTTP_IF_NONE_MATCH' => 'a, b']);
        $limit = ini_set('pcre.backtrack_limit', '0');
        try {
            $request->getETags();
            self::fail('Expected the split to fail.');
        } catch (TypeError $e) {
            self::assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
            self::assertStringContainsString('getETags()', $e->getMessage());
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    public function testCustomHeaderBagIsCalledOnceAndKeepsItsException()
    {
        $request = new Request();
        $error = new LogicException('header');
        $headers = new class($error) extends HeaderBag {
            public array $reads = [];

            public function __construct(private Throwable $error)
            {
            }

            public function get(string $key, ?string $default = null): ?string
            {
                $this->reads[] = [$key, $default];
                if (1 === count($this->reads)) {
                    return 'a, b';
                }

                throw $this->error;
            }
        };
        (new ReflectionProperty(Request::class, 'headers'))->setRawValue($request, $headers);

        self::assertSame(['a', 'b'], $request->getETags());
        try {
            $request->getETags();
            self::fail('Expected a header exception.');
        } catch (LogicException $actual) {
            self::assertSame($error, $actual);
            self::assertSame([['If-None-Match', ''], ['If-None-Match', '']], $headers->reads);
        }
    }
}
