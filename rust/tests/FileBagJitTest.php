<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;

final class FileBagJitTest extends TestCase
{
    /**
     * The function JIT of PHP never leaves a foreach whose body is only a break.
     */
    public function testUploadsEndWithTheFunctionJit()
    {
        $script = <<<'PHP'
            require $argv[1];
            $empty = ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0];
            $sent = ['name' => 'a.php', 'type' => 'text/plain', 'tmp_name' => $argv[1], 'error' => 0, 'size' => 1];
            foreach ([[], ['a' => $empty], ['a' => $sent, 'b' => $empty], ['a' => $empty, 'b' => $sent]] as $files) {
                echo json_encode(array_map(static fn ($file) => $file?->getClientOriginalName(), (new Symfony\Component\HttpFoundation\FileBag($files))->all()));
            }
            PHP;
        $command = [\PHP_BINARY, '-n'];
        if (extension_loaded('symfony_rust')) {
            $command = [...$command, '-d', 'extension='.getenv('SYMFONY_RUST_TEST_EXTENSION')];
        }
        $command = [...$command, '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0', '-d', 'opcache.jit_buffer_size=16M', '-d', 'opcache.jit=function', '-r', $script, __DIR__.'/../test-runtime/vendor/autoload.php'];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($process);
        $read = [$pipes[1]];
        $write = $except = null;
        stream_set_blocking($pipes[1], false);
        $output = '';
        for ($end = microtime(true) + 10; !feof($pipes[1]) && microtime(true) < $end; $read = [$pipes[1]]) {
            stream_select($read, $write, $except, 1);
            $output .= stream_get_contents($pipes[1]);
        }
        $ended = feof($pipes[1]);
        if (!$ended) {
            proc_terminate($process, 9);
        }
        fclose($pipes[1]);
        proc_close($process);
        self::assertTrue($ended, 'The process must end.');
        self::assertSame('[]{"a":null}{"a":"a.php","b":null}{"a":null,"b":"a.php"}', $output);
    }
}
