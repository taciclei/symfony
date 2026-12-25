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

return new class implements HttpKernelInterface {
    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        if ('/leave' === $request->getPathInfo()) {
            posix_setsid();
        }
        while ('/leave' === $request->getPathInfo() || '/stuck' === $request->getPathInfo()) {
        }

        if ('/stdin' === $request->getPathInfo()) {
            return new Response('read: '.(int) stream_isatty(\STDIN).shell_exec('sleep 1; head -n 1'));
        }
        if ('/broken' === $request->getPathInfo()) {
            return new StreamedResponse(static function (): void {
                echo str_repeat('a', 20_000);
                throw new RuntimeException('Expected by the test.');
            });
        }
        if ('/include' === $request->getPathInfo()) {
            $file = $request->server->get('QUERY_STRING');

            return new Response((include $file).' '.(int) opcache_is_script_cached($file));
        }

        return new Response(getmypid().' '.posix_getppid());
    }
};
