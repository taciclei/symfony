<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\File\File;

/**
 * BinaryFileResponse represents an HTTP response delivering a file.
 *
 * @author Niklas Fiekas <niklas.fiekas@tu-clausthal.de>
 * @author stealth35 <stealth35-php@live.fr>
 * @author Igor Wiedler <igor@wiedler.ch>
 * @author Jordan Alliot <jordan.alliot@gmail.com>
 * @author Sergey Linnik <linniksa@gmail.com>
 */
class BinaryFileResponse extends Response
{
    // Values accepted for the "X-Sendfile-Type" header, mapped to the response header to send
    private const SENDFILE_TYPES = [
        'x-sendfile' => 'X-Sendfile',
        'x-accel-redirect' => 'X-Accel-Redirect',
        'x-lighttpd-send-file' => 'X-LIGHTTPD-send-file',
    ];

    protected static bool $trustXSendfileTypeHeader = false;

    protected File $file;
    protected ?\SplTempFileObject $tempFileObject = null;
    protected int $offset = 0;
    protected int $maxlen = -1;
    protected bool $deleteFileAfterSend = false;
    protected int $chunkSize = 16 * 1024;

    /**
     * @param \SplFileInfo|string $file               The file to stream
     * @param int                 $status             The response status code (200 "OK" by default)
     * @param array               $headers            An array of response headers
     * @param bool                $public             Files are public by default
     * @param string|null         $contentDisposition The type of Content-Disposition to set automatically with the filename
     * @param bool                $autoEtag           Whether the ETag header should be automatically set
     * @param bool                $autoLastModified   Whether the Last-Modified header should be automatically set
     *
     * @throws FileNotFoundException If the given path is not a file
     * @throws FileException         If the file is not readable
     */
    public function __construct(\SplFileInfo|string $file, int $status = 200, array $headers = [], bool $public = true, ?string $contentDisposition = null, bool $autoEtag = false, bool $autoLastModified = true)
    {
        parent::__construct(null, $status, $headers);

        if (\extension_loaded('symfony_rust')) {
            symfony_rust_http_binary_initialize($this, $file, $contentDisposition, $autoEtag, $autoLastModified, $public);

            return;
        }

        $this->setFile($file, $contentDisposition, $autoEtag, $autoLastModified);

        if ($public) {
            $this->setPublic();
        }
    }

    /**
     * Sets the file to stream.
     *
     * @return $this
     *
     * @throws FileNotFoundException If the given path is not a file
     * @throws FileException         If the file is not readable
     */
    public function setFile(\SplFileInfo|string $file, ?string $contentDisposition = null, bool $autoEtag = false, bool $autoLastModified = true): static
    {
        if (\extension_loaded('symfony_rust')) {
            symfony_rust_http_binary_file($this, [&$file], $contentDisposition, $autoEtag, $autoLastModified, [
                'temporary' => function (?\SplTempFileObject $temporary): void { $this->tempFileObject = $temporary; },
                'info' => static function (bool $checkPath) use (&$file) { return new File($file->getPathname(), $checkPath); },
                'path' => static function () use (&$file) { return new File($file); },
                'unreadable' => static fn () => throw new FileException('File must be readable.'),
                'publish' => function () use (&$file): void {
                    \assert($file instanceof File);
                    $this->file = $file;
                },
            ]);

            return $this;
        }

        $isTemporaryFile = $file instanceof \SplTempFileObject;
        $this->tempFileObject = $isTemporaryFile ? $file : null;

        if (!$file instanceof File) {
            if ($file instanceof \SplFileInfo) {
                $file = new File($file->getPathname(), !$isTemporaryFile);
            } else {
                $file = new File($file);
            }
        }

        if (!$file->isReadable() && !$isTemporaryFile) {
            throw new FileException('File must be readable.');
        }

        $this->file = $file;

        if ($autoEtag) {
            $this->setAutoEtag();
        }

        if ($autoLastModified && !$isTemporaryFile) {
            $this->setAutoLastModified();
        }

        if ($contentDisposition) {
            $this->setContentDisposition($contentDisposition);
        }

        return $this;
    }

    /**
     * Gets the file.
     */
    public function getFile(): File
    {
        return $this->file;
    }

    /**
     * Sets the response stream chunk size.
     *
     * @return $this
     */
    public function setChunkSize(int $chunkSize): static
    {
        if (\extension_loaded('symfony_rust')) {
            symfony_rust_http_binary_chunk($chunkSize, [
                'invalid' => static fn () => throw new \InvalidArgumentException('The chunk size of a BinaryFileResponse cannot be less than 1.'),
                'write' => function () use ($chunkSize): void { $this->chunkSize = $chunkSize; },
            ]);

            return $this;
        }

        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('The chunk size of a BinaryFileResponse cannot be less than 1.');
        }

        $this->chunkSize = $chunkSize;

        return $this;
    }

    /**
     * Automatically sets the Last-Modified header according the file modification date.
     *
     * @return $this
     */
    public function setAutoLastModified(): static
    {
        if (\extension_loaded('symfony_rust')) {
            symfony_rust_http_binary_modified([
                'temporary' => fn () => $this->tempFileObject,
                'time' => static fn () => time(),
                'mtime' => fn () => $this->file->getMTime(),
                'write' => function ($timestamp): void { $this->setLastModified(\DateTimeImmutable::createFromTimestamp($timestamp)); },
            ]);

            return $this;
        }

        $this->setLastModified(\DateTimeImmutable::createFromTimestamp($this->tempFileObject ? time() : $this->file->getMTime()));

        return $this;
    }

    /**
     * Automatically sets the ETag header according to the checksum of the file.
     *
     * @return $this
     */
    public function setAutoEtag(): static
    {
        $this->setEtag(base64_encode(hash_file('xxh128', $this->file->getPathname(), true)));

        return $this;
    }

    /**
     * Sets the Content-Disposition header with the given filename.
     *
     * @param string $disposition      ResponseHeaderBag::DISPOSITION_INLINE or ResponseHeaderBag::DISPOSITION_ATTACHMENT
     * @param string $filename         Optionally use this UTF-8 encoded filename instead of the real name of the file
     * @param string $filenameFallback A fallback filename, containing only ASCII characters. Defaults to an automatically encoded filename
     *
     * @return $this
     */
    public function setContentDisposition(string $disposition, string $filename = '', string $filenameFallback = ''): static
    {
        if (\extension_loaded('symfony_rust')) {
            symfony_rust_http_binary_disposition([&$filename, &$filenameFallback], [
                'filename' => fn () => $this->file->getFilename(),
                'ascii' => static function () use (&$filename) { return preg_match('/^[\x20-\x7e]*$/D', $filename); },
                'percent' => static function () use (&$filename) { return str_contains($filename, '%'); },
                'detect' => static function () use (&$filename) { return mb_detect_encoding($filename, null, true); },
                'length' => static function ($encoding) use (&$filename) { return mb_strlen($filename, $encoding); },
                'char' => static function ($index, $encoding) use (&$filename) { return mb_substr($filename, $index, 1, $encoding); },
                'ordinal' => static fn ($char) => \ord($char[0]),
                'make' => function () use ($disposition, &$filename, &$filenameFallback) { return $this->headers->makeDisposition($disposition, $filename, $filenameFallback); },
                'headers' => fn () => $this->headers,
            ]);

            return $this;
        }

        if ('' === $filename) {
            $filename = $this->file->getFilename();
        }

        if ('' === $filenameFallback && (!preg_match('/^[\x20-\x7e]*$/D', $filename) || str_contains($filename, '%'))) {
            $encoding = mb_detect_encoding($filename, null, true) ?: '8bit';

            for ($i = 0, $filenameLength = mb_strlen($filename, $encoding); $i < $filenameLength; ++$i) {
                $char = mb_substr($filename, $i, 1, $encoding);

                if ('%' === $char || \ord($char[0]) < 32 || \ord($char[0]) > 126) {
                    $filenameFallback .= '_';
                } else {
                    $filenameFallback .= $char;
                }
            }
        }

        $dispositionHeader = $this->headers->makeDisposition($disposition, $filename, $filenameFallback);
        $this->headers->set('Content-Disposition', $dispositionHeader);

        return $this;
    }

    public function prepare(Request $request): static
    {
        if (\extension_loaded('symfony_rust')) {
            $fileSize = null;
            /** @var string|null $path */
            $path = null;
            /** @var array|null $part */
            $part = null;
            /** @var string|null $pathPrefix */
            $pathPrefix = null;
            $location = null;
            $range = null;
            $matches = null;
            $start = null;
            $end = null;
            try {
                symfony_rust_http_binary_prepare($this, $request, [&$fileSize, &$path, &$part, &$start, &$end], [
                    'headers' => fn () => $this->headers,
                    'request_headers' => static fn () => $request->headers,
                    'temporary' => fn () => $this->tempFileObject,
                    'mime' => fn () => $this->file->getMimeType(),
                    'parent' => fn () => parent::prepare($request),
                    'offset' => function ($value): void { $this->offset = $value; },
                    'maxlen' => function ($value): void { $this->maxlen = $value; },
                    'stat' => fn () => $this->tempFileObject->fstat()['size'],
                    'size' => fn () => $this->file->getSize(),
                    'trust' => static fn () => self::$trustXSendfileTypeHeader,
                    'realpath' => fn () => $this->file->getRealPath(),
                    'pathname' => fn () => $this->file->getPathname(),
                    'missing_mapping' => static fn () => throw new \LogicException('The "X-Accel-Mapping" header must be set when "X-Sendfile-Type" is set to "X-Accel-Redirect".'),
                    'mappings' => static fn () => HeaderUtils::split($request->headers->get('X-Accel-Mapping'), ',='),
                    'unpack' => static function () use (&$part, &$pathPrefix, &$location): void { [$pathPrefix, $location] = $part; },
                    'prefix' => static function () use (&$path, &$pathPrefix) { return str_starts_with($path, $pathPrefix); },
                    'mapped' => static function () use (&$path, &$pathPrefix, &$location): void { $path = $location.substr($path, \strlen($pathPrefix)); },
                    'accel' => static function () use (&$path) { return rawurlencode($path); },
                    'sendfile' => static function () use (&$path) { return strtr(rawurlencode($path), ['%2F' => '/', '%5C' => '\\']); },
                    'if_range' => fn () => $this->hasValidIfRangeHeader($request->headers->get('If-Range')),
                    'parse_range' => static function () use ($request, &$range, &$matches) {
                        $range = $request->headers->get('Range');

                        return preg_match('/^bytes=(\d*)-(\d*)$/i', $range, $matches);
                    },
                    'start' => static function () use (&$matches) { return $matches[1]; },
                    'end' => static function () use (&$matches) { return $matches[2]; },
                    'unsatisfied' => function () use (&$fileSize): void { $this->headers->set('Content-Range', \sprintf('bytes */%s', $fileSize)); },
                    'partial' => function () use (&$start, &$end, &$fileSize): void { $this->headers->set('Content-Range', \sprintf('bytes %s-%s/%s', $start, $end, $fileSize)); },
                    'lt' => static fn ($left, $right) => $left < $right,
                    'le' => static fn ($left, $right) => $left <= $right,
                    'gt' => static fn ($left, $right) => $left > $right,
                    'sub' => static fn ($left, $right) => $left - $right,
                    'add' => static fn ($left, $right) => $left + $right,
                    'min' => static fn ($left, $right) => min($left, $right),
                    'max' => static fn ($left, $right) => max($left, $right),
                ]);
            } finally {
                $fileSize = null;
                $path = $part = $pathPrefix = $location = $range = $matches = $start = $end = null;
            }

            return $this;
        }

        if (!$this->isSuccessful() || $this->isEmpty()) {
            parent::prepare($request);

            $this->maxlen = 0;

            return $this;
        }

        if (!$this->headers->has('Content-Type')) {
            $mimeType = null;
            if (!$this->tempFileObject) {
                $mimeType = $this->file->getMimeType();
            }

            $this->headers->set('Content-Type', $mimeType ?: 'application/octet-stream');
        }

        parent::prepare($request);

        $this->offset = 0;
        $this->maxlen = -1;

        if ($this->tempFileObject) {
            $fileSize = $this->tempFileObject->fstat()['size'];
        } elseif (false === $fileSize = $this->file->getSize()) {
            return $this;
        }
        $this->headers->remove('Transfer-Encoding');
        $this->headers->set('Content-Length', $fileSize);

        if (!$this->headers->has('Accept-Ranges')) {
            // Only accept ranges on safe HTTP methods
            $this->headers->set('Accept-Ranges', $request->isMethodSafe() ? 'bytes' : 'none');
        }

        $sendfileType = self::$trustXSendfileTypeHeader ? $request->headers->get('X-Sendfile-Type') : null;
        $type = self::SENDFILE_TYPES[strtolower($sendfileType ?? '')] ?? null;

        if (null !== $type) {
            // Use X-Sendfile, do not send any content.
            $path = $this->file->getRealPath();
            // Fall back to scheme://path for stream wrapped locations.
            if (false === $path) {
                $path = $this->file->getPathname();
            }
            if ('X-Accel-Redirect' === $type) {
                // Do X-Accel-Mapping substitutions.
                // @link https://github.com/rack/rack/blob/main/lib/rack/sendfile.rb
                // @link https://mattbrictson.com/blog/accelerated-rails-downloads
                if (!$request->headers->has('X-Accel-Mapping')) {
                    throw new \LogicException('The "X-Accel-Mapping" header must be set when "X-Sendfile-Type" is set to "X-Accel-Redirect".');
                }
                $parts = HeaderUtils::split($request->headers->get('X-Accel-Mapping'), ',=');
                foreach ($parts as $part) {
                    [$pathPrefix, $location] = $part;
                    if (str_starts_with($path, $pathPrefix)) {
                        $path = $location.substr($path, \strlen($pathPrefix));
                        // Only set X-Accel-Redirect header if a valid URI can be produced
                        // as nginx does not serve arbitrary file paths.
                        $this->headers->set($type, rawurlencode($path));
                        $this->maxlen = 0;
                        break;
                    }
                }
            } else {
                // mod_xsendfile and lighttpd URL-decode the path
                $this->headers->set($type, strtr(rawurlencode($path), ['%2F' => '/', '%5C' => '\\']));
                $this->maxlen = 0;
            }
        } elseif ($request->headers->has('Range') && $request->isMethod('GET')) {
            // Process the range headers.
            if (!$request->headers->has('If-Range') || $this->hasValidIfRangeHeader($request->headers->get('If-Range'))) {
                $range = $request->headers->get('Range');

                if (preg_match('/^bytes=(\d*)-(\d*)$/i', $range, $matches) && ('' !== $matches[1] || '' !== $matches[2])) {
                    $start = $matches[1];
                    $end = $matches[2];

                    $end = ('' === $end) ? $fileSize - 1 : (int) $end;

                    if ('' === $start) {
                        // a suffix longer than the file selects the whole file, see RFC 9110 section 14.1.2
                        $start = max(0, $fileSize - $end);
                        $end = $fileSize - 1;
                    } else {
                        $start = (int) $start;
                    }

                    if ($start <= $end) {
                        $end = min($end, $fileSize - 1);
                        if ($start < 0 || $start > $end) {
                            $this->setStatusCode(416);
                            $this->headers->set('Content-Range', \sprintf('bytes */%s', $fileSize));
                        } else {
                            $this->maxlen = $end < $fileSize ? $end - $start + 1 : -1;
                            $this->offset = $start;

                            $this->setStatusCode(206);
                            $this->headers->set('Content-Range', \sprintf('bytes %s-%s/%s', $start, $end, $fileSize));
                            $this->headers->set('Content-Length', $end - $start + 1);
                        }
                    }
                }
            }
        }

        if ($request->isMethod('HEAD')) {
            $this->maxlen = 0;
        }

        return $this;
    }

    private function hasValidIfRangeHeader(?string $header): bool
    {
        if (\extension_loaded('symfony_rust')) {
            /** @var \DateTimeImmutable|null $lastModified */
            $lastModified = null;
            try {
                return symfony_rust_http_binary_if_range($this, $header, [&$lastModified], [
                    'format' => static function () use (&$lastModified) { return $lastModified->format('D, d M Y H:i:s').' GMT'; },
                ]);
            } finally {
                $lastModified = null;
            }
        }

        if ($this->getEtag() === $header) {
            return true;
        }

        if (null === $lastModified = $this->getLastModified()) {
            return false;
        }

        return $lastModified->format('D, d M Y H:i:s').' GMT' === $header;
    }

    public function sendContent(): static
    {
        if (\extension_loaded('symfony_rust')) {
            /** @var resource|false|null $out */
            $out = null;
            /** @var \SplFileObject|null $file */
            $file = null;
            $length = null;
            /** @var int|false|null $read */
            $read = null;
            /** @var string|false|null $data */
            $data = null;
            try {
                symfony_rust_http_binary_send($this, [&$length, &$read, &$data], [
                    'maximum' => fn () => $this->maxlen,
                    'out' => static function () use (&$out): void { $out = fopen('php://output', 'w'); },
                    'temporary' => fn () => $this->tempFileObject,
                    'rewind' => function () use (&$file): void {
                        $file = $this->tempFileObject;
                        $file->rewind();
                    },
                    'open' => function () use (&$file): void { $file = new \SplFileObject($this->file->getPathname(), 'r'); },
                    'ignore' => static fn () => ignore_user_abort(true),
                    'offset' => fn () => $this->offset,
                    'seek' => function () use (&$file): void { $file->fseek($this->offset); },
                    'eof' => static function () use (&$file) { return $file->eof(); },
                    'chunk' => fn () => $this->chunkSize,
                    'read' => static function () use (&$file, &$read) { return $file->fread($read); },
                    'write' => static function () use (&$out, &$data) { return fwrite($out, $data); },
                    'aborted' => static fn () => connection_aborted(),
                    'slice' => static function () use (&$data, &$read) { return substr($data, $read); },
                    'close' => static function () use (&$out): void { fclose($out); },
                    'lt' => static fn ($left, $right) => $left < $right,
                    'gt' => static fn ($left, $right) => $left > $right,
                    'sub' => static fn ($left, $right) => $left - $right,
                ]);
            } finally {
                try {
                    symfony_rust_http_binary_delete([
                        'temporary_null' => fn () => null === $this->tempFileObject,
                        'enabled' => fn () => $this->deleteFileAfterSend,
                        'exists' => fn () => is_file($this->file->getPathname()),
                        'unlink' => fn () => unlink($this->file->getPathname()),
                    ]);
                } finally {
                    $out = null;
                    $file = null;
                    $length = $read = $data = null;
                }
            }

            return $this;
        }

        try {
            if (!$this->isSuccessful()) {
                return $this;
            }

            if (0 === $this->maxlen) {
                return $this;
            }

            $out = fopen('php://output', 'w');

            if ($this->tempFileObject) {
                $file = $this->tempFileObject;
                $file->rewind();
            } else {
                $file = new \SplFileObject($this->file->getPathname(), 'r');
            }

            ignore_user_abort(true);

            if (0 !== $this->offset) {
                $file->fseek($this->offset);
            }

            $length = $this->maxlen;
            while ($length && !$file->eof()) {
                $read = $length > $this->chunkSize || 0 > $length ? $this->chunkSize : $length;

                if (false === $data = $file->fread($read)) {
                    break;
                }
                while ('' !== $data) {
                    $read = fwrite($out, $data);
                    if (false === $read || connection_aborted()) {
                        break 2;
                    }
                    if (0 < $length) {
                        $length -= $read;
                    }
                    $data = substr($data, $read);
                }
            }

            fclose($out);
        } finally {
            if (null === $this->tempFileObject && $this->deleteFileAfterSend && is_file($this->file->getPathname())) {
                unlink($this->file->getPathname());
            }
        }

        return $this;
    }

    /**
     * @throws \LogicException when the content is not null
     */
    public function setContent(?string $content): static
    {
        if (\extension_loaded('symfony_rust')) {
            symfony_rust_http_binary_content($content, static fn () => throw new \LogicException('The content cannot be set on a BinaryFileResponse instance.'));

            return $this;
        }

        if (null !== $content) {
            throw new \LogicException('The content cannot be set on a BinaryFileResponse instance.');
        }

        return $this;
    }

    public function getContent(): string|false
    {
        return false;
    }

    /**
     * Trust X-Sendfile-Type header.
     */
    public static function trustXSendfileTypeHeader(): void
    {
        self::$trustXSendfileTypeHeader = true;
    }

    /**
     * If this is set to true, the file will be unlinked after the request is sent
     * Note: If the X-Sendfile header is used, the deleteFileAfterSend setting will not be used.
     *
     * @return $this
     */
    public function deleteFileAfterSend(bool $shouldDelete = true): static
    {
        $this->deleteFileAfterSend = $shouldDelete;

        return $this;
    }

    /**
     * Returns whether the file will be unlinked after the request is sent.
     */
    public function shouldDeleteFileAfterSend(): bool
    {
        return $this->deleteFileAfterSend;
    }
}
