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
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedJsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';

final class StreamFpmRecorder
{
    public static array $frames = [];
    public static array $steps = [];

    public static function record(): void
    {
        self::$frames = array_merge(self::$frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
    }
}

class StreamFpmHeaders extends ResponseHeaderBag
{
    public function get(string $key, ?string $default = null): ?string
    {
        StreamFpmRecorder::record();

        return parent::get($key, $default);
    }
}

trait StreamFpmState
{
    protected bool $streamed = false {
        get {
            StreamFpmRecorder::record();

            return $this->streamed;
        }
        set {
            StreamFpmRecorder::record();
            $this->streamed = $value;
        }
    }
    protected string $statusText {
        get {
            StreamFpmRecorder::record();

            return $this->statusText;
        }
    }

    public function setProtocolVersion(string $version): static
    {
        parent::setProtocolVersion($version);
        $this->headers = new StreamFpmHeaders($this->headers->allPreserveCase());

        return $this;
    }
}

class StreamFpmResponse extends StreamedResponse
{
    use StreamFpmState;
}

class StreamFpmJsonResponse extends StreamedJsonResponse
{
    use StreamFpmState;
}

$mode = $_SERVER['HTTP_X_CASE'];
$json = str_contains($mode, 'json');
$head = str_starts_with($mode, 'head-');
$acknowledgment = $_SERVER['SYMFONY_STREAM_ACK'];
$data = (static function () use ($mode, $json, $acknowledgment): Generator {
    StreamFpmRecorder::record();
    if ('recovery' === $mode) {
        StreamFpmRecorder::$steps[] = 'recovery';
        yield 'recovered';
        StreamFpmRecorder::$steps[] = 'done';

        return;
    }
    StreamFpmRecorder::$steps[] = 'first';
    if ('json-map' === $mode) {
        yield '12' => '12';
    } else {
        yield 0 => $json ? ['part' => 1] : 'first';
    }
    if ($json) {
        @ob_flush();
        flush();
    }
    $deadline = microtime(true) + 3;
    while (!is_file($acknowledgment)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('The first chunk was not received before advancing.');
        }
        usleep(1000);
        clearstatcache(true, $acknowledgment);
    }
    StreamFpmRecorder::$steps[] = 'ack';
    if ('chunks-error' === $mode) {
        throw new RuntimeException('Stream failed.');
    }
    StreamFpmRecorder::$steps[] = 'second';
    if ('json-error' === $mode) {
        yield 1 => \INF;
    } elseif ('json-map' === $mode) {
        yield 0 => 'value';
    } else {
        yield 1 => $json ? ['part' => 2] : '|second';
    }
    StreamFpmRecorder::$steps[] = 'done';
})();
$headers = ['Date' => 'Wed, 21 Oct 2015 07:28:00 GMT'];
if (!$json) {
    $headers['Content-Type'] = 'text/plain';
}
$response = $json
    ? new StreamFpmJsonResponse('json-nested' === $mode ? ['items' => $data] : $data, 200, $headers, 'json-map' === $mode ? \JSON_NUMERIC_CHECK : 15)
    : new StreamFpmResponse($data, 200, $headers);
if ($head) {
    $response->headers->set('Content-Length', $json ? '23' : '12');
    $response->prepare(Request::create('/', 'HEAD'));
} elseif ('empty-json' === $mode) {
    $response->setStatusCode(204)->prepare(Request::create('/'));
}
$error = null;
try {
    $response->send(false);
} catch (Throwable $caught) {
    $error = [$caught::class, $caught->getMessage()];
}
$response->sendContent();
$response->sendHeaders();
$paths = [];
foreach (['initialize', 'headers', 'content', 'set_content', 'chunks', 'json_type', 'json_start', 'json_data', 'json_array', 'json_iterable'] as $operation) {
    $paths[$operation] = in_array('symfony_rust_http_stream_'.$operation, StreamFpmRecorder::$frames, true);
}
file_put_contents($_SERVER['SYMFONY_STREAM_FILE'], json_encode([
    'pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(),
    'paths' => $paths, 'steps' => StreamFpmRecorder::$steps, 'error' => $error, 'ack' => is_file($acknowledgment),
], \JSON_THROW_ON_ERROR));
