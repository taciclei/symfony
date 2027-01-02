<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// Responses with their own methods, for responses.rs.
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

require dirname(__DIR__, 2).'/test-runtime/vendor/autoload.php';

return new class implements HttpKernelInterface {
    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        return match ($request->getPathInfo()) {
            '/written' => new class('42', 201, ['X-Invoice' => '42']) extends Response {
                private static int $calls = 0;

                public function sendContent(): static
                {
                    echo 'Invoice ', $this->content, ', call ', ++self::$calls;

                    return $this;
                }
            },
            // PHP sends the stored content, and not the answer of this method.
            '/read' => new class('42') extends Response {
                public function getContent(): string|false
                {
                    return 'Invoice 42';
                }
            },
            // The first data leaves after the headers, which are known only then.
            '/sent' => new class('42', 202) extends Response {
                public function send(bool $flush = true): static
                {
                    $this->headers->set('X-Invoice', '42');
                    $this->headers->setCookie(new Cookie('seen', '1'));
                    $this->content = 'Sent '.$this->content;

                    return parent::send($flush);
                }
            },
            '/headers' => new class('42', 203) extends Response {
                public function sendHeaders(?int $statusCode = null): static
                {
                    $this->headers->set('X-Invoice', '42');

                    return parent::sendHeaders($statusCode);
                }
            },
            '/empty' => new class('42', 204) extends Response {
                public function send(bool $flush = true): static
                {
                    return $this->sendHeaders();
                }
            },
            '/inherited' => new class(['id' => 42]) extends JsonResponse {},
            default => new Response('42'),
        };
    }
};
