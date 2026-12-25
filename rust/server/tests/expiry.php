<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\HttpKernelInterface;

require dirname(__DIR__, 2).'/test-runtime/vendor/autoload.php';

// Each response takes 300 ms. The log and the mode are shared by all workers.
return new class implements HttpKernelInterface {
    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        $directory = getenv('EXPIRY_DIR');
        if ('/count' === $path = $request->getPathInfo()) {
            return new Response((string) @filesize($directory.'/log'));
        }
        if ('/mode' === $path) {
            file_put_contents($directory.'/mode', $request->query->get('is'));

            return new Response();
        }

        file_put_contents($directory.'/log', '.', \FILE_APPEND);
        $content = uniqid(more_entropy: true).$request->headers->get('Accept');
        usleep(300_000);
        $headers = ['Vary' => 'Accept', 'ETag' => '"tag"', 'Cache-Control' => match ($path) {
            '/while-revalidate' => 'public, s-maxage=1, stale-while-revalidate=60',
            '/if-error' => 'public, s-maxage=1, stale-if-error=60',
            default => 'public, s-maxage=1',
        }];
        $response = match (@file_get_contents($directory.'/mode')) {
            'error' => new Response('error', 500),
            'exit' => exit(3),
            'private' => new Response($content, 200, ['Cache-Control' => 'private']),
            'stream' => new StreamedResponse([$content], 200),
            default => new Response($content, 200, $headers),
        };
        $response->isNotModified($request);

        return $response->prepare($request);
    }
};
