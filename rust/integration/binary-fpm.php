<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';

final class BinaryFpm
{
    public static array $frames = [];

    public static function mark(): void
    {
        self::$frames = array_merge(self::$frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
    }
}
class BinaryFpmFile extends File
{
    public function getMTime(): int
    {
        BinaryFpm::mark();

        return 946684800;
    }

    public function getMimeType(): ?string
    {
        BinaryFpm::mark();

        return 'application/octet-stream';
    }
}
class BinaryFpmHeaders extends ResponseHeaderBag
{
    public function makeDisposition(string $disposition, string $filename, string $filenameFallback = ''): string
    {
        BinaryFpm::mark();

        return parent::makeDisposition($disposition, $filename, $filenameFallback);
    }
}
class BinaryFpmResponse extends BinaryFileResponse
{
    protected ?SplTempFileObject $tempFileObject = null { set { BinaryFpm::mark(); $this->tempFileObject = $value; } }
    protected bool $deleteFileAfterSend = false {
        get {
            BinaryFpm::mark();

            return $this->deleteFileAfterSend;
        }
    }

    public function setProtocolVersion(string $version): static
    {
        parent::setProtocolVersion($version);
        $this->headers = new BinaryFpmHeaders($this->headers->allPreserveCase());

        return $this;
    }

    public function setFile(SplFileInfo|string $file, ?string $contentDisposition = null, bool $autoEtag = false, bool $autoLastModified = true): static
    {
        BinaryFpm::mark();

        return parent::setFile($file, $contentDisposition, $autoEtag, $autoLastModified);
    }

    public function isSuccessful(): bool
    {
        BinaryFpm::mark();

        return parent::isSuccessful();
    }

    public function getEtag(): ?string
    {
        BinaryFpm::mark();

        return parent::getEtag();
    }

    public function state(): array
    {
        return [$this->offset, $this->maxlen];
    }
}
$mode = $_SERVER['HTTP_X_CASE'];
$directory = realpath(dirname($_SERVER['SYMFONY_BINARY_FILE']));
$path = $directory.'/binary-'.$mode.'.bin';
$data = "\0A0B\xff\n";
file_put_contents($path, $data);
try {
    $file = new BinaryFpmFile($path);
    if ('temporary' === $mode) {
        $file = new SplTempFileObject();
        $file->fwrite($data);
    }
    $headers = ['Date' => 'Wed, 21 Oct 2015 07:28:00 GMT', 'Cache-Control' => 'private, max-age=0', 'Content-Type' => 'application/octet-stream'];
    $response = new BinaryFpmResponse($file, 'failed' === $mode ? 404 : ('empty' === $mode ? 204 : 200), $headers, false, null, false, 'full' === $mode);
    $response->setChunkSize(2)->setContentDisposition('attachment', 'föö%.bin')->setEtag('binary');
    if ('full' === $mode) {
        $response->headers->remove('Content-Type');
    }
    if ('delete' === $mode || 'temporary' === $mode) {
        $response->deleteFileAfterSend();
    }
    $request = Request::create('/', 'head' === $mode ? 'HEAD' : 'GET');
    if ('range' === $mode) {
        $request->headers->set('Range', 'bytes=1-3');
        $request->headers->set('If-Range', '"binary"');
    } elseif ('suffix' === $mode) {
        $request->headers->set('Range', 'bytes=-2');
    } elseif ('invalid' === $mode) {
        $request->headers->set('Range', 'bytes=99-100');
    }
    if (in_array($mode, ['sendfile', 'accel', 'unmapped'], true)) {
        BinaryFileResponse::trustXSendfileTypeHeader();
        $request->headers->set('X-Sendfile-Type', 'sendfile' === $mode ? 'X-Sendfile' : 'X-Accel-Redirect');
        if ('sendfile' !== $mode) {
            $request->headers->set('X-Accel-Mapping', 'unmapped' === $mode ? '/missing=/private' : $directory.'=/protected');
        }
        $request->headers->set('Range', 'bytes=1-2');
    }
    if ('recovery' === $mode) {
        $request->headers->set('X-Sendfile-Type', 'X-Sendfile');
    }
    $response->prepare($request);
    if ('missing' === $mode) {
        unlink($path);
    }
    $error = null;
    try {
        $response->send(false);
    } catch (Throwable $caught) {
        $error = [$caught::class, 'missing' === $mode ? 'open' : $caught->getMessage()];
    }
    $paths = [];
    foreach (['initialize', 'file', 'modified', 'disposition', 'prepare', 'if_range', 'send', 'delete'] as $operation) {
        $paths[$operation] = in_array('symfony_rust_http_binary_'.$operation, BinaryFpm::$frames, true);
    }
    file_put_contents($_SERVER['SYMFONY_BINARY_FILE'], json_encode([
        'pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'paths' => $paths,
        'state' => $response->state(), 'exists' => is_file($path), 'error' => $error, 'position' => $file instanceof SplTempFileObject ? $file->ftell() : null,
        'trust' => (new ReflectionProperty(BinaryFileResponse::class, 'trustXSendfileTypeHeader'))->getValue(),
    ], \JSON_THROW_ON_ERROR));
} finally {
    if (is_file($path)) {
        unlink($path);
    }
}
