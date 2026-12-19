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

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

function uploadFrames(array $frames): void
{
    foreach ($frames as $frame) {
        foreach (['init', 'valid', 'move', 'extension'] as $name) {
            if ('symfony_rust_upload_'.$name === $frame['function']) {
                $GLOBALS['observed'][$name] = true;
            }
        }
    }
}
function is_file(string $path): bool
{
    uploadFrames(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS));

    return ('is_file')($path);
}
function is_uploaded_file(string $path): bool
{
    uploadFrames(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS));

    return ('is_uploaded_file')($path);
}
function move_uploaded_file(string $source, string $target): bool
{
    uploadFrames(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS));

    return ('move_uploaded_file')($source, $target);
}
function class_exists(string $name): bool
{
    uploadFrames(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS));

    return ('class_exists')($name);
}

$loader = require \dirname(__DIR__, 2).'/vendor/autoload.php';
$mode = $_SERVER['HTTP_X_CASE'];
$directory = $_SERVER['SYMFONY_UPLOAD_DIRECTORY'];
$observed = array_fill_keys(['init', 'valid', 'move', 'extension'], false);
$error = null;
try {
    $request = Request::createFromGlobals();
    if ('upload' === $mode || 'form-size' === $mode) {
        $file = $request->files->get('document');
        $result = [$file->getClientOriginalName(), $file->getClientOriginalPath(), $file->getClientMimeType(), $file->getError(), $file->isValid(), $file->getErrorMessage()];
        try {
            $target = $file->move($directory.'/nested', '..\\0');
            array_push($result, $target::class, $target->getFilename(), bin2hex($target->getContent()), $file->isValid());
        } catch (Exception\FileException $exception) {
            uploadFrames($exception->getTrace());
            $error = $exception::class;
            $result[] = $error;
        }
    } elseif ('mime' === $mode) {
        $file = new UploadedFile(__FILE__, 'name', 'application/json', null, true);
        $result = [$file->guessClientExtension(), $file->isValid(), $file->getErrorMessage()];
    } elseif ('local-test' === $mode) {
        file_put_contents($directory.'/source', "a\0\xff");
        $file = new class($directory.'/source', 'name', null, null, true) extends UploadedFile {
            public function isValid(): bool
            {
                uploadFrames(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS));

                return parent::isValid();
            }
        };
        $target = $file->move($directory.'/nested', '..\\0');
        $result = [$target::class, $target->getFilename(), bin2hex($target->getContent()), file_exists($directory.'/source')];
    } else {
        $code = 'empty-field' === $mode ? 4 : ('unknown' === $mode ? 5 : 0);
        $file = new UploadedFile($code ? '' : __FILE__, 'client', null, $code);
        $result = [$file->isValid(), $file->getErrorMessage()];
        if ('empty-field' === $mode) {
            array_unshift($result, $request->files->get('document'), $_FILES['document']['error']);
        }
        try {
            $file->move($directory.'/nested');
        } catch (Exception\FileException $exception) {
            uploadFrames($exception->getTrace());
            $error = $exception::class;
            $result[] = [$error, $exception->getMessage()];
        }
    }
} finally {
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
}
$response = new Response(json_encode($result, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES), 200, ['Date' => 'Wed, 21 Oct 2015 07:28:00 GMT', 'Cache-Control' => 'private, max-age=0', 'Content-Type' => 'application/json']);
$response->send(false);
file_put_contents($_SERVER['SYMFONY_UPLOAD_RESULT'], json_encode(['pid' => getmypid(), 'native' => \extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'observed' => $observed, 'error' => $error], \JSON_THROW_ON_ERROR));
