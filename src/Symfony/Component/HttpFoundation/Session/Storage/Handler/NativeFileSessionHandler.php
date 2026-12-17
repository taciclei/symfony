<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage\Handler;

/**
 * Native session handler using PHP's built in file storage.
 *
 * @author Drak <drak@zikula.org>
 */
class NativeFileSessionHandler extends \SessionHandler implements ClearableSessionHandlerInterface
{
    // the prefix is hardcoded by PHP's files save handler; session.name only renames the cookie
    private const SESSION_FILE_PREFIX = 'sess_';

    /**
     * @param string|null $savePath Path of directory to save session files
     *                              Default null will leave setting as defined by PHP.
     *                              '/path', 'N;/path', or 'N;octal-mode;/path
     *
     * @see https://php.net/session.configuration#ini.session.save-path for further details.
     *
     * @throws \InvalidArgumentException On invalid $savePath
     * @throws \RuntimeException         When failing to create the save directory
     */
    public function __construct(?string $savePath = null)
    {
        if (\extension_loaded('symfony_rust')) {
            static $native = [null, null, null];
            $baseDir = $count = null;
            $state = [&$savePath, &$baseDir, &$count];
            $modes = [&$native[0], &$native[1], &$native[2]];
            $calls = [
                'initialize' => static function () use (&$baseDir, &$savePath) { $baseDir = $savePath ??= \ini_get('session.save_path'); },
                'count' => static function () use (&$count, &$savePath) { $count = substr_count($savePath, ';'); },
                'count_global' => static function () use (&$count, &$savePath) { $count = ('substr_count')($savePath, ';'); },
                'too_many' => static function () use (&$count) { return $count > 2; },
                'invalid' => static function () use (&$savePath) { throw new \InvalidArgumentException(\sprintf('Invalid argument $savePath \'%s\'.', $savePath)); },
                'tail' => static function () use (&$savePath) { return ltrim(strrchr($savePath, ';'), ';'); },
                'tail_outer_global' => static function () use (&$savePath) { return ('ltrim')(strrchr($savePath, ';'), ';'); },
                'tail_inner_global' => static function () use (&$savePath) { return ltrim(('strrchr')($savePath, ';'), ';'); },
                'tail_global' => static function () use (&$savePath) { return ('ltrim')(('strrchr')($savePath, ';'), ';'); },
                'directory' => static function () use (&$baseDir) { return is_dir($baseDir); },
                'mkdir' => static function () use (&$baseDir) { return @mkdir($baseDir, 0o777, true); },
                'directory_error' => static function () use (&$baseDir) { throw new \RuntimeException(\sprintf('Session Storage was not able to create directory "%s".', $baseDir)); },
                'path_ini' => static fn () => \ini_get('session.save_path'),
                'path_write' => static function () use (&$savePath) { ini_set('session.save_path', $savePath); },
                'handler_ini' => static fn () => \ini_get('session.save_handler'),
                'handler_write' => static function () { ini_set('session.save_handler', 'files'); },
            ];
            try {
                symfony_rust_native_file_construct([&$calls, &$state, &$modes]);
            } finally {
                $calls = [];
                $state = [];
                $modes = [];
                try {
                    unset($savePath);
                } finally {
                    try {
                        unset($baseDir);
                    } finally {
                        unset($count);
                    }
                }
            }

            return;
        }

        $baseDir = $savePath ??= \ini_get('session.save_path');

        if ($count = substr_count($savePath, ';')) {
            if ($count > 2) {
                throw new \InvalidArgumentException(\sprintf('Invalid argument $savePath \'%s\'.', $savePath));
            }

            // characters after last ';' are the path
            $baseDir = ltrim(strrchr($savePath, ';'), ';');
        }

        if ($baseDir && !is_dir($baseDir) && !@mkdir($baseDir, 0o777, true) && !is_dir($baseDir)) {
            throw new \RuntimeException(\sprintf('Session Storage was not able to create directory "%s".', $baseDir));
        }

        if ($savePath !== \ini_get('session.save_path')) {
            ini_set('session.save_path', $savePath);
        }
        if ('files' !== \ini_get('session.save_handler')) {
            ini_set('session.save_handler', 'files');
        }
    }

    public function clear(): void
    {
        if (\extension_loaded('symfony_rust')) {
            static $native = [null, null, null, null];
            $savePath = null;
            $files = null;
            /** @var \SplFileInfo|null $file */
            $file = null;
            $state = [&$savePath, &$files, &$file];
            $modes = [&$native[0], &$native[1], &$native[2], &$native[3]];
            $calls = [
                'initialize' => static function () use (&$savePath) { $savePath = \ini_get('session.save_path'); },
                'contains' => static function () use (&$savePath) { return str_contains($savePath, ';'); },
                'contains_global' => static function () use (&$savePath) { return ('str_contains')($savePath, ';'); },
                'tail' => static function () use (&$savePath) { return ltrim(strrchr($savePath, ';'), ';'); },
                'tail_outer_global' => static function () use (&$savePath) { return ('ltrim')(strrchr($savePath, ';'), ';'); },
                'tail_inner_global' => static function () use (&$savePath) { return ltrim(('strrchr')($savePath, ';'), ';'); },
                'tail_global' => static function () use (&$savePath) { return ('ltrim')(('strrchr')($savePath, ';'), ';'); },
                'files' => static function () use (&$files, &$savePath) { $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($savePath, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::LEAVES_ONLY); },
                'filename' => static function () use (&$file) { return $file->getFilename(); },
                'prefix' => static function () use (&$file) { return str_starts_with($file->getFilename(), self::SESSION_FILE_PREFIX); },
                'prefix_global' => static function () use (&$file) { return ('str_starts_with')($file->getFilename(), self::SESSION_FILE_PREFIX); },
                'unlink' => static function () use (&$file) { unlink($file->getRealPath()); },
            ];
            try {
                symfony_rust_native_file_clear([&$calls, &$state, &$modes]);
            } finally {
                $calls = [];
                $state = [];
                $modes = [];
                try {
                    unset($savePath);
                } finally {
                    try {
                        unset($files);
                    } finally {
                        unset($file);
                    }
                }
            }

            return;
        }

        $savePath = \ini_get('session.save_path');
        if (str_contains($savePath, ';')) {
            $savePath = ltrim(strrchr($savePath, ';'), ';');
        }

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($savePath, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::LEAVES_ONLY);
        foreach ($files as $file) {
            if (str_starts_with($file->getFilename(), self::SESSION_FILE_PREFIX)) {
                unlink($file->getRealPath());
            }
        }
    }
}
