<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ServerEvent;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

require dirname(__DIR__, 2).'/test-runtime/vendor/autoload.php';

return new class implements HttpKernelInterface, TerminableInterface {
    private int $requests = 0;

    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        ++$this->requests;
        echo 'stray output';

        $response = match ($request->getPathInfo()) {
            '/echo' => new JsonResponse([
                'method' => $request->getMethod(),
                'uri' => $request->getUri(),
                'base' => $request->getBaseUrl(),
                'ip' => $request->getClientIp(),
                'query' => $request->query->all(),
                'post' => $request->request->all(),
                'cookies' => $request->cookies->all(),
                'body' => base64_encode($request->getContent()),
                'x' => $request->headers->get('X-Test'),
                'globals' => [$_GET, $_POST, $_COOKIE],
            ]),
            '/upload' => $this->upload($request),
            '/count' => new Response(getmypid().' '.$this->requests),
            '/cookies' => $this->withCookies(),
            '/binary' => new Response("\0\xff".str_repeat('x', 3_000_000), 201, ['Content-Type' => 'application/octet-stream', 'Content-Length' => '3000002']),
            '/stream' => new StreamedResponse(static function (): void {
                foreach (range(1, 5) as $i) {
                    echo str_repeat((string) $i, 10_000);
                    flush();
                }
            }),
            '/events' => new EventStreamResponse(static function () use ($request) {
                for ($i = 0; $i < $request->query->getInt('n', 2); ++$i) {
                    yield new ServerEvent('event '.$i);
                    usleep(300_000);
                }
            }),
            '/broken-stream' => new StreamedResponse(static function (): void {
                echo str_repeat('a', 20_000);
                throw new RuntimeException('Expected by the test.');
            }),
            '/exit' => exit(3),
            '/throw' => throw new RuntimeException('Expected by the test.'),
            '/slow' => $this->slow(),
            '/shared' => new Response($this->requests.' '.$request->headers->get('Accept'), 200, ['Cache-Control' => 'public, s-maxage=60', 'Vary' => 'Accept', 'ETag' => '"tag"']),
            '/private' => new Response((string) $this->requests, 200, ['Cache-Control' => 'private, max-age=60']),
            '/bad-header' => $this->badHeader(),
            default => new Response('Not found', 404),
        };

        return $response->prepare($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if ('/terminate' === $request->getPathInfo()) {
            usleep(400_000);
            file_put_contents($request->query->get('file'), 'done');
        }
    }

    private function upload(Request $request): Response
    {
        $files = $request->files->all();
        array_walk_recursive($files, static function (&$file) use ($request) {
            if (!$file) {
                return;
            }
            $path = $file->getPathname();
            $info = [$file->getClientOriginalName(), $file->getClientMimeType(), $file->isValid(), strlen($file->getContent()), md5($file->getContent())];
            if ($request->query->has('move')) {
                $path = $file->move($request->query->get('move'), 'moved')->getPathname();
            }
            $file = [...$info, $path];
        });

        return new JsonResponse(['post' => $request->request->all(), 'files' => $files, 'body' => $request->getContent(), 'extra' => array_filter(array_keys($_SERVER), static fn ($k) => str_contains($k, ' '))], 200, [], false);
    }

    private function withCookies(): Response
    {
        $response = new Response('ok');
        $response->headers->setCookie(Cookie::create('a', '1'));
        $response->headers->setCookie(Cookie::create('b', '2'));

        return $response;
    }

    private function slow(): Response
    {
        sleep(4);

        return new Response('late');
    }

    private function badHeader(): Response
    {
        $response = new Response('ok');
        $response->headers->set('X-Bad', "a\r\nInjected: yes");

        return $response;
    }
};
