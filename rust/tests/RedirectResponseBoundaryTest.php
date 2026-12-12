<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class RedirectResponseBoundaryTest extends TestCase
{
    public function testConstructorCallsTargetBeforeValidationAndUsesOriginalStatusForCache()
    {
        $response = new class('/target', 301) extends RedirectResponse {
            public array $calls = [];
            public array $frames = [];

            public function setTargetUrl(string $url): static
            {
                $this->calls[] = ['target', func_get_args()];
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                $this->setStatusCode(302);

                return parent::setTargetUrl($url);
            }

            public function isRedirect(?string $location = null): bool
            {
                $this->calls[] = ['redirect', func_get_args()];

                return true;
            }
        };
        self::assertSame([['target', ['/target']], ['redirect', []]], $response->calls);
        self::assertSame(302, $response->getStatusCode());
        self::assertFalse($response->headers->has('Cache-Control'));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_redirect_initialize', $response->frames, true));
    }

    public function testInvalidStatusKeepsEarlierTargetContentAndHeaders()
    {
        $response = new class extends RedirectResponse {
            public function __construct()
            {
            }

            public function initialize(): void
            {
                parent::__construct('/target', 404);
            }
        };
        try {
            $response->initialize();
            self::fail('The status must be rejected.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('The HTTP status code is not a redirect ("404" given).', $error->getMessage());
        }
        self::assertSame(['/target', '/target', 'text/html; charset=utf-8'], [$response->getTargetUrl(), $response->headers->get('Location'), $response->headers->get('Content-Type')]);
        self::assertStringContainsString('Redirecting to /target', $response->getContent());
    }

    #[DataProvider('provideTargets')]
    public function testTargetKeepsOriginalBytesAndHtmlEscaping(string $url, string $escaped)
    {
        $response = new class('/initial') extends RedirectResponse {
            public array $frames = [];

            public function setContent(?string $content): static
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::setContent($content);
            }
        };
        self::assertSame($response, $response->setTargetUrl($url));
        self::assertSame($url, $response->getTargetUrl());
        self::assertSame($url, $response->headers->get('Location'));
        self::assertSame('<!DOCTYPE html>
<html>
    <head>
        <meta charset="UTF-8" />
        <meta http-equiv="refresh" content="0;url=\''.$escaped.'\'" />

        <title>Redirecting to '.$escaped.'</title>
    </head>
    <body>
        Redirecting to <a href="'.$escaped.'">'.$escaped.'</a>.
    </body>
</html>', $response->getContent());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_redirect_target', $response->frames, true));
    }

    public static function provideTargets(): array
    {
        return [["/<tag>?x='&y=\"", '/&lt;tag&gt;?x=&#039;&amp;y=&quot;'], ["/bad\xff", ''], ["/nul\0", "/nul\0"], ['0', '0']];
    }

    public function testEmptyTargetDoesNotChangeExistingResponse()
    {
        $response = new RedirectResponse('/before');
        $content = $response->getContent();
        try {
            $response->setTargetUrl('');
            self::fail('Empty target must fail.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Cannot redirect to an empty URL.', $error->getMessage());
        }
        self::assertSame(['/before', '/before', $content], [$response->getTargetUrl(), $response->headers->get('Location'), $response->getContent()]);
    }

    public function testTargetRereadsHeadersAfterContentAndLocationOverrides()
    {
        $response = new class('/before') extends RedirectResponse {
            public ?ResponseHeaderBag $next = null;

            public function setContent(?string $content): static
            {
                if ($this->next) {
                    $this->headers = $this->next;
                }

                return parent::setContent($content);
            }
        };
        $last = new ResponseHeaderBag();
        $next = new class($response, $last) extends ResponseHeaderBag {
            public function __construct(private RedirectResponse $response, private ResponseHeaderBag $last)
            {
                parent::__construct();
            }

            public function set(string $key, string|array|null $values, bool $replace = true): void
            {
                parent::set($key, $values, $replace);
                if ('Location' === $key) {
                    $this->response->headers = $this->last;
                }
            }
        };
        $response->next = $next;
        $response->setTargetUrl('/after');
        self::assertSame('/after', $next->get('Location'));
        self::assertFalse($next->has('Content-Type'));
        self::assertSame('text/html; charset=utf-8', $last->get('Content-Type'));
        self::assertFalse($last->has('Location'));
    }

    #[DataProvider('provideCacheHeaders')]
    public function testPermanentCacheSelectionKeepsExplicitNullAndMixedCase(int $status, array $headers, bool $present)
    {
        $response = new RedirectResponse('/target', $status, $headers);
        self::assertSame($present, $response->headers->has('Cache-Control'));
    }

    public static function provideCacheHeaders(): array
    {
        return [[301, [], false], [308, [], false], [302, [], true], [307, [], true], [301, ['CaChE-CoNtRoL' => null], true], [308, ['Cache-Control' => 'public'], true]];
    }

    public function testTemporaryContentResultStopsBeforeHeaderPublication()
    {
        $response = new class('/before') extends RedirectResponse {
            public bool $armed = false;
            public bool $temporary = false;

            public function setContent(?string $content): static
            {
                if (!$this->armed) {
                    return parent::setContent($content);
                }
                $copy = clone $this;
                $copy->temporary = true;

                return $copy;
            }

            public function __destruct()
            {
                if ($this->temporary) {
                    throw new RuntimeException('Content result failed.');
                }
            }
        };
        $response->armed = true;
        try {
            $response->setTargetUrl('/after');
            self::fail('The temporary result must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Content result failed.', $error->getMessage());
        }
        self::assertSame('/after', $response->getTargetUrl());
        self::assertSame('/before', $response->headers->get('Location'));
    }
}
