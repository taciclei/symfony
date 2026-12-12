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

function fileProbe(string $name, mixed $value = null): void
{
    $GLOBALS['calls'][] = [$name, $value];
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if ($GLOBALS['target'] === $frame['function']) {
            $GLOBALS['observed'] = true;
        }
    }
}
function is_dir(string $directory): bool
{
    fileProbe('directory', $directory);

    return \in_array($GLOBALS['mode'], ['target-existing', 'target-denied'], true) || ('target-race' === $GLOBALS['mode'] && 2 === ++$GLOBALS['directories']);
}
function mkdir(string $directory, int $permissions, bool $recursive): bool
{
    fileProbe('create', [$directory, $permissions, $recursive, (bool) (error_reporting() & \E_USER_WARNING)]);
    if ('target-create' === $GLOBALS['mode']) {
        return true;
    }
    trigger_error('mkdir failed', \E_USER_WARNING);

    return false;
}
function is_file(string $path): bool
{
    fileProbe('file', $path);

    return 'target-collision' === $GLOBALS['mode'];
}
function is_writable(string $directory): bool
{
    fileProbe('writable', $directory);

    return 'target-denied' !== $GLOBALS['mode'];
}
function rename(string $source, string $target): bool
{
    fileProbe('rename', [$source, $target]);
    if ('move-throw' === $GLOBALS['mode']) {
        throw new \RuntimeException('Transfer failed.');
    }
    if ('move-false' === $GLOBALS['mode']) {
        trigger_error('<b>Transfer denied</b>', \E_USER_WARNING);

        return false;
    }

    return true;
}
function umask(): int
{
    fileProbe('mask', (bool) (error_reporting() & \E_USER_WARNING));

    return 0o027;
}
function chmod(string $path, int $permissions): bool
{
    fileProbe('permissions', [$path, $permissions, (bool) (error_reporting() & \E_USER_WARNING)]);
    trigger_error('chmod failed', \E_USER_WARNING);

    return false;
}
function strip_tags(string $message): string
{
    fileProbe('strip', $message);

    return ('strip_tags')($message);
}
function file_get_contents(string $path): string|false
{
    fileProbe('read', $path);

    return match ($GLOBALS['mode']) {
        'read-zero' => '0',
        'read-empty' => '',
        'read-binary' => "a\0\xff",
        default => false,
    };
}
function class_exists(string $class): bool
{
    fileProbe('available', $class);

    return !str_ends_with($GLOBALS['mode'], '-missing');
}

require \dirname(__DIR__, 2).'/vendor/autoload.php';
$mode = $argv[1];
$calls = $warnings = [];
$directories = 0;
$observed = false;
$target = 'symfony_rust_file_'.match (true) {
    str_starts_with($mode, 'target-') => 'target',
    str_starts_with($mode, 'move-') => 'move',
    str_starts_with($mode, 'read-') => 'content',
    str_starts_with($mode, 'extension-') => 'extension',
    default => 'mime',
};
set_error_handler(static function ($level, $message) use (&$warnings): bool {
    $warnings[] = [$message, (bool) (error_reporting() & $level)];

    return true;
});
$result = $error = null;
try {
    if (str_starts_with($mode, 'target-')) {
        $file = new class('source', false) extends File {
            public function getBasename(string $suffix = ''): string
            {
                fileProbe('basename');

                return 'base';
            }

            protected function getName(string $name): string
            {
                fileProbe('name', $name);

                return parent::getName($name);
            }
        };
        $result = (new \ReflectionMethod(File::class, 'getTargetFile'))->invoke($file, 'destination///\\', 'target-existing' === $mode ? null : '..\\name')->getPathname();
    } elseif (str_starts_with($mode, 'move-') || str_starts_with($mode, 'read-')) {
        $file = new class('source', false) extends File {
            public int $reads = 0;

            public function getPathname(): string
            {
                fileProbe('pathname');

                return 'source'.++$this->reads;
            }

            protected function getTargetFile(string $directory, ?string $name = null): File
            {
                fileProbe('target');

                return new File('destination', false);
            }
        };
        $result = str_starts_with($mode, 'move-') ? $file->move('unused')->getPathname() : bin2hex($file->getContent());
    } else {
        $file = new class('source', false) extends File {
            public function getMimeType(): ?string
            {
                fileProbe('mime');

                return 'extension-null' === $GLOBALS['mode'] ? null : 'text/plain';
            }
        };
        $result = str_starts_with($mode, 'extension-') ? $file->guessExtension() : (new \ReflectionMethod(File::class, 'getMimeType'))->invoke($file);
    }
} catch (\Throwable $exception) {
    $error = [$exception::class, $exception->getMessage()];
}
trigger_error('outer handler', \E_USER_NOTICE);
restore_error_handler();
echo json_encode(['native' => \extension_loaded('symfony_rust'), 'observed' => $observed, 'result' => $result, 'error' => $error, 'calls' => $calls, 'warnings' => $warnings], \JSON_THROW_ON_ERROR);
