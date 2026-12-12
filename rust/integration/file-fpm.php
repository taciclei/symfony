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

function is_file(string $path): bool
{
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if ('symfony_rust_file_init' === $frame['function']) {
            $GLOBALS['observed'] = true;
        }
    }

    return ('is_file')($path);
}

$loader = require \dirname(__DIR__, 2).'/vendor/autoload.php';
$mode = $_SERVER['HTTP_X_CASE'];
$directory = $_SERVER['SYMFONY_FILE_DIRECTORY'];
$observed = false;
$error = null;
try {
    $request = Request::createFromGlobals();
    if (str_starts_with($mode, 'upload-')) {
        $file = $request->files->get('document');
        $result = [$file::class, $file->isValid(), $file->getClientOriginalName(), $file->getClientOriginalPath(), $file->getClientMimeType(), $file->getError(), $file->getSize(), bin2hex($file->getContent())];
        $path = $file->getPathname();
        $moved = $file->move($directory.'/nested', '..\\0');
        array_push($result, $moved::class, $moved->getFilename(), bin2hex($moved->getContent()), file_exists($path), $file->isValid());
    } elseif ('collision' === $mode) {
        file_put_contents($directory.'/collision', 'x');
        try {
            (new File(__FILE__))->move($directory.'/collision', 'name');
        } catch (Exception\FileException $exception) {
            $error = $exception::class;
            $result = [str_contains($exception->getMessage(), 'a similarly-named file exists.'), file_get_contents($directory.'/collision')];
        }
    } elseif ('missing' === $mode) {
        try {
            new File($directory.'/missing');
        } catch (Exception\FileNotFoundException $exception) {
            $error = $exception::class;
            $result = [str_ends_with($exception->getMessage(), '/missing" does not exist')];
        }
    } else {
        file_put_contents($directory.'/source', 'local-test' === $mode ? "a\0\xff" : '0');
        $file = 'local-test' === $mode ? new UploadedFile($directory.'/source', 'name', null, null, true) : new File($directory.'/source');
        $target = $file->move($directory.'/nested', '..\\0');
        $result = [$target::class, $target->getFilename(), bin2hex($target->getContent()), file_exists($directory.'/source')];
    }
} finally {
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
}
$response = new Response(json_encode($result, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES), 200, ['Date' => 'Wed, 21 Oct 2015 07:28:00 GMT', 'Cache-Control' => 'private, max-age=0', 'Content-Type' => 'application/json']);
$response->send(false);
file_put_contents($_SERVER['SYMFONY_FILE_RESULT'], json_encode(['pid' => getmypid(), 'native' => \extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'observed' => $observed, 'error' => $error], \JSON_THROW_ON_ERROR));
