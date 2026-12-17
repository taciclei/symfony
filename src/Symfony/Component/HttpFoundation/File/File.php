<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\File;

use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\Exception\FileNotFoundException;
use Symfony\Component\Mime\MimeTypes;

/**
 * A file in the file system.
 *
 * @author Bernhard Schussek <bschussek@gmail.com>
 */
class File extends \SplFileInfo
{
    /**
     * Constructs a new file from the given path.
     *
     * @param string $path      The path to the file
     * @param bool   $checkPath Whether to check the path or not
     *
     * @throws FileNotFoundException If the given path is not a file
     */
    public function __construct(string $path, bool $checkPath = true)
    {
        if (\extension_loaded('symfony_rust')) {
            symfony_rust_file_init($checkPath, [
                'exists' => static fn () => is_file($path),
                'missing' => static fn () => throw new FileNotFoundException($path),
                'construct' => function () use ($path): void { parent::__construct($path); },
            ]);

            return;
        }

        if ($checkPath && !is_file($path)) {
            throw new FileNotFoundException($path);
        }

        parent::__construct($path);
    }

    /**
     * Returns the extension based on the mime type.
     *
     * If the mime type is unknown, returns null.
     *
     * This method uses the mime type as guessed by getMimeType()
     * to guess the file extension.
     *
     * @see MimeTypes
     * @see getMimeType()
     */
    public function guessExtension(): ?string
    {
        if (\extension_loaded('symfony_rust')) {
            $mimeType = null;
            try {
                return symfony_rust_file_extension([
                    'available' => static fn () => class_exists(MimeTypes::class),
                    'missing' => static fn () => throw new \LogicException('You cannot guess the extension as the Mime component is not installed. Try running "composer require symfony/mime".'),
                    'mime' => function () use (&$mimeType) { return $mimeType = $this->getMimeType(); },
                    'resolve' => static function () use (&$mimeType) { return MimeTypes::getDefault()->getExtensions($mimeType)[0] ?? null; },
                ]);
            } finally {
                $mimeType = null;
            }
        }

        if (!class_exists(MimeTypes::class)) {
            throw new \LogicException('You cannot guess the extension as the Mime component is not installed. Try running "composer require symfony/mime".');
        }

        if (null === $mimeType = $this->getMimeType()) {
            return null;
        }

        return MimeTypes::getDefault()->getExtensions($mimeType)[0] ?? null;
    }

    /**
     * Returns the mime type of the file.
     *
     * The mime type is guessed using a MimeTypeGuesserInterface instance,
     * which uses finfo_file() then the "file" system binary,
     * depending on which of those are available.
     *
     * @see MimeTypes
     */
    public function getMimeType(): ?string
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_file_mime([
                'available' => static fn () => class_exists(MimeTypes::class),
                'missing' => static fn () => throw new \LogicException('You cannot guess the mime type as the Mime component is not installed. Try running "composer require symfony/mime".'),
                'resolve' => fn () => MimeTypes::getDefault()->guessMimeType($this->getPathname()),
            ]);
        }

        if (!class_exists(MimeTypes::class)) {
            throw new \LogicException('You cannot guess the mime type as the Mime component is not installed. Try running "composer require symfony/mime".');
        }

        return MimeTypes::getDefault()->guessMimeType($this->getPathname());
    }

    /**
     * Moves the file to a new location.
     *
     * @throws FileException if the target file could not be created
     */
    public function move(string $directory, ?string $name = null): self
    {
        if (\extension_loaded('symfony_rust')) {
            $target = $error = null;
            try {
                return symfony_rust_file_move([
                    'target' => function () use ($directory, $name, &$target): void { $target = $this->getTargetFile($directory, $name); },
                    'transfer' => function () use (&$target, &$error) {
                        self::captureMoveError($error);
                        try {
                            return rename($this->getPathname(), $target);
                        } finally {
                            restore_error_handler();
                        }
                    },
                    'failed' => function () use (&$target, &$error) { throw new FileException(\sprintf('Could not move the file "%s" to "%s" (%s).', $this->getPathname(), $target, strip_tags($error))); },
                    'permissions' => static function () use (&$target): void { @chmod($target, 0o666 & ~umask()); },
                    'result' => static function () use (&$target) { return $target; },
                ]);
            } finally {
                $target = $error = null;
            }
        }

        $target = $this->getTargetFile($directory, $name);

        self::captureMoveError($error);
        try {
            $renamed = rename($this->getPathname(), $target);
        } finally {
            restore_error_handler();
        }
        if (!$renamed) {
            throw new FileException(\sprintf('Could not move the file "%s" to "%s" (%s).', $this->getPathname(), $target, strip_tags($error)));
        }

        @chmod($target, 0o666 & ~umask());

        return $target;
    }

    private static function captureMoveError(&$error): void
    {
        set_error_handler(static function ($type, $msg) use (&$error) { $error = $msg; });
    }

    public function getContent(): string
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_file_content([
                'read' => fn () => file_get_contents($this->getPathname()),
                'failed' => fn () => throw new FileException(\sprintf('Could not get the content of the file "%s".', $this->getPathname())),
            ]);
        }

        $content = file_get_contents($this->getPathname());

        if (false === $content) {
            throw new FileException(\sprintf('Could not get the content of the file "%s".', $this->getPathname()));
        }

        return $content;
    }

    protected function getTargetFile(string $directory, ?string $name = null): self
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_file_target($directory, $name, \DIRECTORY_SEPARATOR, [
                'directory' => static fn () => is_dir($directory),
                'create' => static fn () => @mkdir($directory, 0o777, true),
                'file' => static fn () => is_file($directory),
                'collision' => static fn () => throw new FileException(\sprintf('Unable to create the "%s" directory: a similarly-named file exists.', $directory)),
                'failed' => static fn () => throw new FileException(\sprintf('Unable to create the "%s" directory.', $directory)),
                'writable' => static fn () => is_writable($directory),
                'denied' => static fn () => throw new FileException(\sprintf('Unable to write in the "%s" directory.', $directory)),
                'basename' => fn () => $this->getBasename(),
                'name' => fn () => $this->getName($name),
                'construct' => static fn ($target) => new self($target, false),
            ]);
        }

        if (!is_dir($directory) && !@mkdir($directory, 0o777, true) && !is_dir($directory)) {
            if (is_file($directory)) {
                throw new FileException(\sprintf('Unable to create the "%s" directory: a similarly-named file exists.', $directory));
            }
            throw new FileException(\sprintf('Unable to create the "%s" directory.', $directory));
        } elseif (!is_writable($directory)) {
            throw new FileException(\sprintf('Unable to write in the "%s" directory.', $directory));
        }

        $target = rtrim($directory, '/\\').\DIRECTORY_SEPARATOR.(null === $name ? $this->getBasename() : $this->getName($name));

        return new self($target, false);
    }

    /**
     * Returns locale independent base name of the given path.
     */
    protected function getName(string $name): string
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_file_name($name);
        }

        $originalName = str_replace('\\', '/', $name);
        $pos = strrpos($originalName, '/');

        return false === $pos ? $originalName : substr($originalName, $pos + 1);
    }
}
