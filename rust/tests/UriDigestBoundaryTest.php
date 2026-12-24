<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\UriSigner;

final class UriDigestBoundaryTest extends TestCase
{
    public static function providePayloads(): iterable
    {
        yield 'empty payload' => ['', '', null];
        yield 'empty version' => ['s', '', ''];
        yield 'no version' => ['s', '', null];
        yield 'zero version' => ['s', '', '0'];
        yield 'binary' => ["k\0\xff", "/a\0\xfe", "\xff\0\x80"];
        yield 'long' => [str_repeat("\xff", 1024), str_repeat('/a', 8192), str_repeat("\0", 257)];
        foreach ([1, 63, 64, 65, 128] as $length) {
            foreach ([55, 56, 63, 64, 65] as $size) {
                yield "key $length, message $size" => [str_repeat("\x80", $length), str_repeat('x', $size), null];
            }
        }
    }

    #[DataProvider('providePayloads')]
    public function testDigest(string $secret, string $uri, ?string $version)
    {
        $message = $uri.(null === $version ? '' : "\0".$version);
        $expected = strtr(rtrim(base64_encode(hash_hmac('sha256', $message, $secret, true)), '='), '+/', '-_');
        $method = new ReflectionMethod(UriSigner::class, 'computeHash');
        $actual = $method->invoke(new UriSigner('valid'), $secret, $uri, $version);

        self::assertSame($expected, $actual);
        self::assertSame($expected, extension_loaded('symfony_rust') ? symfony_rust_uri_digest($secret, $uri, $version) : $actual);
    }

    public function testKnownDigest()
    {
        $method = new ReflectionMethod(UriSigner::class, 'computeHash');
        $actual = $method->invoke(new UriSigner('valid'), str_repeat("\x0b", 20), 'Hi There');
        self::assertSame('b0344c61d8db38535ca8afceaf0bf12b881dc200c9833da726e9376c2e32cff7', bin2hex(base64_decode(strtr($actual, '-_', '+/'), true)));
    }

    public function testExtensionContract()
    {
        $native = extension_loaded('symfony_rust');
        self::assertSame($native, function_exists('symfony_rust_uri_builtin_digest'));
        self::assertSame($native, function_exists('symfony_rust_uri_digest'));
        self::assertSame($native, $native && symfony_rust_uri_builtin_digest());
        $sensitive = [];
        if ($native) {
            foreach ((new ReflectionFunction('symfony_rust_uri_digest'))->getParameters() as $parameter) {
                if ($parameter->getAttributes(SensitiveParameter::class)) {
                    $sensitive[] = $parameter->getName();
                }
            }
        }
        self::assertSame($native ? ['secret', 'uri', 'version'] : [], $sensitive);
    }

    public static function provideDisabledFunctions(): iterable
    {
        foreach (['hash_hmac', 'base64_encode', 'rtrim', 'strtr'] as $name) {
            yield $name => [$name];
        }
    }

    public function testQueryReferenceSurvivesCanonicalization()
    {
        $result = $this->runInChild(<<<'PHP'
            namespace Symfony\Component\HttpFoundation;
            require $argv[1];

            $signer = new UriSigner('key');
            $signer->check('https://host/path');
            function installParser() {
                function parse_str(&$query, &$params) {
                    \parse_str($query, $params);
                    $GLOBALS['query'] = &$query;
                }
            }
            installParser();
            $signer->check('https://host/path?z=a&_hash=abc&a=b');
            echo $GLOBALS['query'];
            PHP);
        self::assertSame('a=b&z=a', $result);
    }

    #[DataProvider('provideDisabledFunctions')]
    public function testDisabledFunctionKeepsPhpError(string $name)
    {
        $result = $this->runInChild(<<<'PHP'
            require $argv[1];
            if (extension_loaded('symfony_rust') && symfony_rust_uri_builtin_digest()) {
                exit(1);
            }
            try {
                (new Symfony\Component\HttpFoundation\UriSigner('key'))->sign('/path', 200);
            } catch (Error $e) {
                echo $e->getMessage();
            }
            PHP, $name);
        self::assertSame('Call to undefined function Symfony\Component\HttpFoundation\\'.$name.'()', $result);
    }

    private function runInChild(string $code, string $disabled = ''): string
    {
        $command = [\PHP_BINARY, '-n', '-d', 'disable_functions='.$disabled];
        if (extension_loaded('symfony_rust')) {
            $command = [...$command, '-d', 'extension='.getenv('SYMFONY_RUST_TEST_EXTENSION')];
        }
        $process = proc_open([...$command, '-r', $code, __DIR__.'/../../src/Symfony/Component/HttpFoundation/UriSigner.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors.$output);
        self::assertSame('', $errors);

        return $output;
    }
}
