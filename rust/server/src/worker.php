<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

// The server embeds this program and runs it with "php -r". The second
// argument is the descriptor of a socket: requests come in and responses go
// out as framed messages. With a third argument, this process only forks the
// workers. They connect to that socket and share the OPcache of this process,
// as in PHP-FPM.
(static function (string $app, string $descriptor, ?string $path = null): void {
    $socket = fopen('php://fd/'.$descriptor, 'r+');
    // Both ends may stay idle for days. PHP counts this limit in
    // milliseconds, with 32 bits.
    stream_set_timeout($socket, 2_000_000);
    if (null !== $path) {
        $able = true;
        foreach (['pcntl_fork', 'pcntl_waitpid', 'posix_kill', 'stream_socket_client', 'getmypid'] as $function) {
            $able = $able && function_exists($function);
        }
        fwrite($socket, $able ? '1' : '0');
        $workers = [];
        $forked = null;
        // A line asks for a worker, or contains the identifier of one to stop.
        while ($able && (false !== ($line = fgets($socket)) || !feof($socket))) {
            if (false === $line) {
                continue;
            }
            while (0 < $id = pcntl_waitpid(-1, $status, \WNOHANG)) {
                unset($workers[$id]);
            }
            // Only this process collects a stopped worker, so an identifier
            // in this list never belongs to another program.
            if ("fork\n" !== $line) {
                isset($workers[(int) $line]) && posix_kill((int) $line, \SIGKILL);
                continue;
            }
            if (0 > $forked = pcntl_fork()) {
                fwrite(\STDERR, "Unable to fork a worker.\n");
                exit(1);
            }
            if (!$forked) {
                break;
            }
            $workers[$forked] = true;
        }
        if (0 !== $forked) {
            foreach ($workers as $id => $_) {
                posix_kill($id, \SIGKILL);
            }
            // The server may have stopped without removing its files.
            @unlink($path);
            @rmdir(dirname($path));
            exit(0);
        }
        if (!$socket = stream_socket_client('unix://'.$path)) {
            exit(1);
        }
        stream_set_timeout($socket, 2_000_000);
    }
    stream_set_read_buffer($socket, 0);
    $send = static function (string $type, string $payload = '') use ($socket): void {
        $frame = pack('V', 1 + strlen($payload)).$type.$payload;
        for ($sent = 0, $size = strlen($frame); $sent < $size; $sent += $written) {
            if (!$written = fwrite($socket, $sent ? substr($frame, $sent) : $frame)) {
                exit(1);
            }
        }
    };
    $read = static function (string $data, int $size) use ($socket): string {
        for (; strlen($data) < $size; $data .= $part) {
            // The next request only comes after the answer to this one, so
            // reading more than asked never takes bytes from it.
            if ('' === $part = (string) fread($socket, max(8192, $size - strlen($data)))) {
                // The server closed the socket: stop without an error.
                feof($socket) && exit(0);
            }
        }

        return $data;
    };

    $head = static function (Response $response): string {
        $head = $response->getStatusCode()."\0";
        foreach ($response->headers->allPreserveCase() as $name => $values) {
            foreach ($values as $value) {
                $head .= $name."\0".$value."\0";
            }
        }

        return $head;
    };

    null === $path || $send('P', getmypid());

    // How each class of response is sent: with its own headers, with its own
    // content, or from the content that it stores.
    $ways = [];
    $way = static function (Response $response): string {
        $class = static fn (string $method): string => (new ReflectionMethod($response, $method))->class;

        return match (true) {
            Response::class !== $class('send'), !in_array($class('sendHeaders'), [Response::class, StreamedResponse::class], true) => 'send',
            Response::class !== $class('sendContent'), Response::class !== $class('getContent') => 'content',
            default => 'stored',
        };
    };
    // Nothing may reach standard output, or PHP would consider headers sent.
    ob_start(static fn () => '');
    $kernel = require $app;
    if (!$kernel instanceof HttpKernelInterface) {
        fwrite(\STDERR, sprintf("%s must return an instance of %s.\n", $app, HttpKernelInterface::class));
        exit(1);
    }
    if ($kernel instanceof KernelInterface) {
        $kernel->boot();
    }
    // Without a listener, kernel.terminate has nothing to do. The answer can
    // then tell the server that this worker is free, in a single message.
    $container = $kernel instanceof Kernel && Kernel::class === (new ReflectionMethod($kernel, 'terminate'))->class ? $kernel->getContainer() : null;
    $dispatcher = null;
    if ($container?->has('http_kernel') && $container->has('event_dispatcher') && !$container->has('http_cache')) {
        $dispatcher = HttpKernel::class === $container->get('http_kernel')::class ? $container->get('event_dispatcher') : null;
    }
    $base = array_diff_key($_SERVER, ['argv' => 1, 'argc' => 1]);
    $script = dirname(realpath($app)).'/index.php';
    $level = ob_get_level();
    $send('R');

    while (true) {
        $data = $read('', 8);
        [, $size, $bodySize] = unpack('V2', $data);
        $data = $read($data, 8 + $size + $bodySize);
        $server = unserialize(substr($data, 8, $size), ['allowed_classes' => false]);
        $body = $bodySize ? substr($data, 8 + $size) : '';
        $data = null;

        $files = $handles = [];
        if (null !== $form = $server['symfony form'] ?? null) {
            $names = '';
            $limit = (int) ini_get('max_file_uploads');
            for ($i = 0; isset($server['symfony file '.$i]); ++$i) {
                [$start, $length] = explode(' ', $server['symfony file '.$i]);
                // An input without a selection has an empty name.
                $file = ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => \UPLOAD_ERR_NO_FILE, 'size' => 0];
                if ('' !== $name = $server['symfony name '.$i]) {
                    if (--$limit < 0) {
                        break;
                    }
                    // PHP deletes the file with its handle, even after exit().
                    $handles[] = $handle = tmpfile();
                    $path = stream_get_meta_data($handle)['uri'];
                    if ((int) $length !== file_put_contents($path, substr($body, (int) $start, (int) $length))) {
                        fwrite(\STDERR, "Unable to store an uploaded file.\n");
                        exit(1);
                    }
                    // Only PHP's own SAPIs can register an upload. "test" skips that check.
                    $file = new UploadedFile($path, $name, $server['symfony type '.$i] ?: null, null, true);
                }
                $uploads[$i] = $file;
                $names .= $server['symfony field '.$i].'='.$i.'&';
            }
            parse_str($names, $files);
            array_walk_recursive($files, static function (&$value) use (&$uploads) { $value = $uploads[$value]; });
            $server = array_filter($server, static fn ($key) => !str_starts_with($key, 'symfony '), \ARRAY_FILTER_USE_KEY);
            $body = '';
        }

        $_SERVER = $server + ['SCRIPT_NAME' => '/index.php', 'PHP_SELF' => '/index.php', 'SCRIPT_FILENAME' => $script, 'REQUEST_TIME_FLOAT' => $now = microtime(true), 'REQUEST_TIME' => (int) $now] + $base;
        $_GET = $_POST = $_COOKIE = $_FILES = [];
        parse_str($server['QUERY_STRING'], $_GET);
        if (str_starts_with(strtolower($server['CONTENT_TYPE'] ?? ''), 'application/x-www-form-urlencoded')) {
            parse_str($body, $_POST);
        } elseif (null !== $form) {
            parse_str($form, $_POST);
        }
        if ('' !== $cookies = $server['HTTP_COOKIE'] ?? '') {
            // As in PHP, the first cookie of a name wins and "+" is literal.
            $pairs = [];
            foreach (explode(';', $cookies) as $cookie) {
                $cookie = strtr(ltrim($cookie), ['&' => '%26', '+' => '%2B']);
                $pairs[strstr($cookie, '=', true) ?: $cookie] ??= $cookie;
            }
            parse_str(implode('&', $pairs), $_COOKIE);
        }
        $_REQUEST = $_POST + $_GET;

        try {
            $request = new Request($_GET, $_POST, [], $_COOKIE, $files, $_SERVER, $body);
            $response = $kernel->handle($request);
            $final = null;
            $mode = $ways[$response::class] ??= $way($response);
            if ('stored' !== $mode || false === $content = $response->getContent()) {
                // Its own send() can still change the headers before the first data.
                $waits = 'send' === $mode;
                $waits || $send('H', $head($response));
                // Server-sent events must leave at once. Group other writes.
                ob_start(static function (string $data) use ($send, $head, $response, &$waits): string {
                    if ('' !== $data) {
                        $waits && $send('H', $head($response));
                        $waits = false;
                        $send('D', $data);
                    }

                    return '';
                }, $response instanceof EventStreamResponse ? 1 : 16384);
                $waits ? $response->send() : $response->sendContent();
                while (ob_get_level() > $level) {
                    ob_end_flush();
                }
                $waits && $send('H', $head($response));
                $send('E');
            } else {
                $lines = $head($response);
                $final = pack('V', strlen($lines)).$lines.$content;
                if (!$dispatcher instanceof EventDispatcherInterface || $dispatcher->hasListeners(KernelEvents::TERMINATE)) {
                    $send('F', $final);
                    $final = null;
                }
            }
        } catch (Throwable $e) {
            // State may be inconsistent. The server starts another worker.
            fwrite(\STDERR, 'Uncaught '.$e."\n");
            exit(1);
        }

        if ($kernel instanceof TerminableInterface) {
            $kernel->terminate($request, $response);
        }
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
        ob_clean();
        header_remove();
        $request = $response = $content = $body = $lines = $files = $file = $uploads = $handle = $handles = null;
        null === $final ? $send('I') : $send('G', $final);
    }
})($argv[1], $argv[2], $argv[3] ?? null);
