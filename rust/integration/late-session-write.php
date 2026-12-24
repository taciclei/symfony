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
use Symfony\Component\HttpFoundation\RequestMatcher\PathRequestMatcher;
use Symfony\Component\Routing\Route;

require dirname(__DIR__, 2).'/vendor/autoload.php';

if ('finish' !== $_SERVER['LATE_WRITE']) {
    $handler = new class implements SessionHandlerInterface {
        public function open(string $path, string $name): bool
        {
            return true;
        }

        public function close(): bool
        {
            return true;
        }

        public function read(string $id): string
        {
            return '';
        }

        public function write(string $id, string $data): bool
        {
            $route = new Route('/article/{slug}', requirements: ['slug' => '[a-z]+']);
            $path = $route->compile()->getStaticPrefix().'/sample';
            if (!(new PathRequestMatcher('^/article/sample$'))->matches(Request::create($path))) {
                throw new LogicException('Unexpected path at shutdown.');
            }

            return false !== file_put_contents($_SERVER['LATE_WRITE'], getmypid()."\n", \FILE_APPEND);
        }

        public function destroy(string $id): bool
        {
            return true;
        }

        public function gc(int $max_lifetime): int|false
        {
            return 0;
        }
    };
    // The session module runs write() during its own request shutdown.
    session_set_save_handler($handler, false);
    session_start();
    $_SESSION['article'] = 'sample';
}

echo json_encode([getmypid(), extension_loaded('symfony_rust')], \JSON_THROW_ON_ERROR);
