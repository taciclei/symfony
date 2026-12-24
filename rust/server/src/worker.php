<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

// The server embeds this program and runs it with "php -r". Standard input
// is a socket: requests come in and responses go out as framed messages.
(static function (string $app): void {
    $socket = fopen('php://fd/0', 'r+');
    stream_set_read_buffer($socket, 0);
    $send = static function (string $type, string $payload = '') use ($socket): void {
        $frame = pack('V', 1 + strlen($payload)).$type.$payload;
        for ($sent = 0, $size = strlen($frame); $sent < $size; $sent += $written) {
            if (!$written = fwrite($socket, $sent ? substr($frame, $sent) : $frame)) {
                exit(1);
            }
        }
    };
    $read = static function (int $size) use ($socket): string {
        for ($data = ''; strlen($data) < $size; $data .= $part) {
            if ('' === $part = (string) fread($socket, $size - strlen($data))) {
                // The server closed the socket: stop without an error.
                exit(0);
            }
        }

        return $data;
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
    $base = array_diff_key($_SERVER, ['argv' => 1, 'argc' => 1]);
    $script = dirname(realpath($app)).'/index.php';
    $level = ob_get_level();
    $send('R');

    while (true) {
        [, $size, $bodySize] = unpack('V2', $read(8));
        $server = unserialize($read($size), ['allowed_classes' => false]);
        $body = $bodySize ? $read($bodySize) : '';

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
            $head = $response->getStatusCode()."\0";
            foreach ($response->headers->allPreserveCase() as $name => $values) {
                foreach ($values as $value) {
                    $head .= $name."\0".$value."\0";
                }
            }
            if ($response instanceof StreamedResponse || false === $content = $response->getContent()) {
                $send('H', $head);
                // Server-sent events must leave at once. Group other writes.
                ob_start(static function (string $data) use ($send): string {
                    '' === $data || $send('D', $data);

                    return '';
                }, $response instanceof EventStreamResponse ? 1 : 16384);
                $response->sendContent();
                while (ob_get_level() > $level) {
                    ob_end_flush();
                }
                $send('E');
            } else {
                $send('F', pack('V', strlen($head)).$head.$content);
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
        $request = $response = $content = $body = $head = $files = $file = $uploads = $handle = $handles = null;
        $send('I');
    }
})($argv[1]);
