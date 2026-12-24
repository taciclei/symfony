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

function uploadProbe(string $name, mixed $value = null): void
{
    $GLOBALS['calls'][] = [$name, $value];
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if ($GLOBALS['target'] === $frame['function']) {
            $GLOBALS['observed'] = true;
        }
    }
}
function move_uploaded_file(string $source, string $target): bool
{
    uploadProbe('move', [$source, $target]);
    if ('move-throw' === $GLOBALS['mode']) {
        throw new \RuntimeException('Upload transfer failed.');
    }
    if ('move-false' === $GLOBALS['mode']) {
        trigger_error('<b>Upload denied</b>', \E_USER_WARNING);

        return false;
    }

    return true;
}
function is_uploaded_file(string $path): bool
{
    uploadProbe('uploaded', $path);

    return 'valid-registered' === $GLOBALS['mode'];
}
function umask(): int
{
    uploadProbe('mask', (bool) (error_reporting() & \E_USER_WARNING));

    return 0o027;
}
function chmod(string $path, int $permissions): bool
{
    uploadProbe('permissions', [$path, $permissions, (bool) (error_reporting() & \E_USER_WARNING)]);
    trigger_error('chmod failed', \E_USER_WARNING);

    return false;
}
function strip_tags(string $message): string
{
    uploadProbe('strip', $message);

    return ('strip_tags')($message);
}
function min(mixed $post, mixed $upload): mixed
{
    uploadProbe('limits', [[get_debug_type($post), $post], [get_debug_type($upload), $upload]]);

    return ('min')($post, $upload);
}
function class_exists(string $class): bool
{
    uploadProbe('available', $class);

    return 'extension-missing' !== $GLOBALS['mode'];
}

require \dirname(__DIR__, 2).'/vendor/autoload.php';
$mode = $argv[1];
$calls = $warnings = [];
$observed = false;
$target = 'symfony_rust_upload_'.match (true) {
    str_starts_with($mode, 'move-') => 'move',
    str_starts_with($mode, 'valid-') => 'valid',
    str_starts_with($mode, 'error-') => 'message',
    str_starts_with($mode, 'extension-') => 'extension',
    default => 'max_size',
};
set_error_handler(static function ($level, $message) use (&$warnings): bool {
    $warnings[] = [$message, (bool) (error_reporting() & $level)];

    return true;
});
$result = $error = null;
try {
    if (str_starts_with($mode, 'move-')) {
        $file = new class(__FILE__, 'name', null, 0, false) extends UploadedFile {
            public int $reads = 0;

            public function isValid(): bool
            {
                uploadProbe('valid');

                return true;
            }

            public function getPathname(): string
            {
                uploadProbe('pathname');

                return 'source'.++$this->reads;
            }

            protected function getTargetFile(string $directory, ?string $name = null): File
            {
                uploadProbe('target');

                return new File('destination', false);
            }
        };
        $result = $file->move('unused')->getPathname();
    } elseif (str_starts_with($mode, 'valid-')) {
        $file = new class(__FILE__, 'name') extends UploadedFile {
            public function getPathname(): string
            {
                uploadProbe('pathname');

                return 'source';
            }
        };
        $result = $file->isValid();
    } elseif (str_starts_with($mode, 'error-')) {
        $file = new class('', 'name', null, (int) substr($mode, 6)) extends UploadedFile {
            public function getClientOriginalName(): string
            {
                uploadProbe('filename');

                return 'client';
            }
        };
        $result = $file->getErrorMessage();
    } elseif (str_starts_with($mode, 'extension-')) {
        $file = new class(__FILE__, 'name') extends UploadedFile {
            public function getClientMimeType(): string
            {
                uploadProbe('mime');

                return 'extension-unknown' === $GLOBALS['mode'] ? 'unknown/type' : 'application/json';
            }
        };
        $result = $file->guessClientExtension();
    } else {
        $maximum = UploadedFile::getMaxFilesize();
        $result = [get_debug_type($maximum), $maximum];
    }
} catch (\Throwable $exception) {
    $error = [$exception::class, $exception->getMessage()];
}
trigger_error('outer handler', \E_USER_NOTICE);
restore_error_handler();
echo json_encode(['native' => \extension_loaded('symfony_rust'), 'observed' => $observed, 'result' => $result, 'error' => $error, 'calls' => $calls, 'warnings' => $warnings], \JSON_THROW_ON_ERROR);
