<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation {
    function fopen(string $filename, string $mode): mixed
    {
        \BinaryCli::mark();
        \BinaryCli::$calls[] = ['open', $filename, $mode];

        return 'open-false' === \BinaryCli::$mode ? false : \BinaryCli::$out = ('fopen')('php://memory', 'w+');
    }
    function ignore_user_abort(?bool $enable = null): int
    {
        \BinaryCli::mark();
        \BinaryCli::$calls[] = ['ignore', $enable];

        return 0;
    }
    function fwrite(mixed $stream, string $data): int|false
    {
        \BinaryCli::mark();
        \BinaryCli::$calls[] = ['write', $data];
        if (\in_array(\BinaryCli::$mode, ['write-error', 'delete-error'], true)) {
            throw new \RuntimeException('Write failed.');
        }
        if ('write-false' === \BinaryCli::$mode) {
            return false;
        }
        if ('zero' === \BinaryCli::$mode && 0 === \BinaryCli::$writes++) {
            return 0;
        }
        $written = ('fwrite')($stream, $data, 2);
        \BinaryCli::$wire .= substr($data, 0, $written);

        return $written;
    }
    function connection_aborted(): int
    {
        \BinaryCli::mark();
        \BinaryCli::$calls[] = ['aborted'];
        if ('connection-error' === \BinaryCli::$mode) {
            throw new \RuntimeException('Connection failed.');
        }

        return 'aborted' === \BinaryCli::$mode ? 1 : 0;
    }
    function fclose(mixed $stream): bool
    {
        \BinaryCli::mark();
        \BinaryCli::$calls[] = ['close'];

        return ('fclose')($stream);
    }
    function is_file(string $path): bool
    {
        \BinaryCli::mark();
        \BinaryCli::$calls[] = ['exists', \BinaryCli::name($path)];
        if ('replace' === \BinaryCli::$mode) {
            \BinaryCli::$response->setFile(\BinaryCli::$replacement, null, false, false);
        }

        return ('is_file')($path);
    }
    function unlink(string $path): bool
    {
        \BinaryCli::mark();
        \BinaryCli::$calls[] = ['unlink', \BinaryCli::name($path)];
        if ('delete-error' === \BinaryCli::$mode) {
            throw new \RuntimeException('Delete failed.');
        }

        return ('unlink')($path);
    }
}

namespace {
    use Symfony\Component\HttpFoundation\BinaryFileResponse;

    require dirname(__DIR__, 2).'/vendor/autoload.php';

    final class BinaryCli
    {
        public static string $mode;
        public static string $source;
        public static string $replacement;
        public static BinaryFileResponse $response;
        public static mixed $out = null;
        public static array $calls = [];
        public static array $frames = [];
        public static string $wire = '';
        public static int $writes = 0;

        public static function mark(): void
        {
            self::$frames = array_merge(self::$frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
        }

        public static function name(string $path): string
        {
            return self::$source === $path ? 'source' : (self::$replacement === $path ? 'replacement' : $path);
        }
    }
    BinaryCli::$mode = $argv[1];
    BinaryCli::$source = tempnam(sys_get_temp_dir(), 'sf-binary-cli-');
    BinaryCli::$replacement = tempnam(sys_get_temp_dir(), 'sf-binary-cli-');
    file_put_contents(BinaryCli::$source, 'abcdef');
    file_put_contents(BinaryCli::$replacement, 'other');
    try {
        $file = BinaryCli::$source;
        if ('temporary' === BinaryCli::$mode) {
            $file = new SplTempFileObject();
            $file->fwrite('abcdef');
        }
        $response = BinaryCli::$response = new class($file, 'failed' === BinaryCli::$mode ? 404 : 200, [], false, null, false, false) extends BinaryFileResponse {
            public function select(int $maximum): void
            {
                $this->offset = 1;
                $this->maxlen = $maximum;
            }
        };
        $response->select('zero-length' === BinaryCli::$mode ? 0 : 4);
        $response->setChunkSize(3)->deleteFileAfterSend();
        if ('missing' === BinaryCli::$mode) {
            unlink(BinaryCli::$source);
        }
        $error = null;
        try {
            $response->sendContent();
        } catch (Throwable $caught) {
            $error = [$caught::class, $caught instanceof TypeError ? 'type' : ('missing' === BinaryCli::$mode ? 'open' : $caught->getMessage()), $caught->getPrevious()?->getMessage()];
        }
        $result = ['native' => extension_loaded('symfony_rust'), 'paths' => [
            'send' => in_array('symfony_rust_http_binary_send', BinaryCli::$frames, true),
            'delete' => in_array('symfony_rust_http_binary_delete', BinaryCli::$frames, true),
        ], 'calls' => BinaryCli::$calls, 'wire' => BinaryCli::$wire, 'error' => $error, 'open' => is_resource(BinaryCli::$out), 'source' => is_file(BinaryCli::$source), 'replacement' => is_file(BinaryCli::$replacement)];
        echo json_encode($result, \JSON_THROW_ON_ERROR);
    } finally {
        if (is_resource(BinaryCli::$out)) {
            fclose(BinaryCli::$out);
        }
        foreach ([BinaryCli::$source, BinaryCli::$replacement] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
