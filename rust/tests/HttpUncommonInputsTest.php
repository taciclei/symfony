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
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Exception\LogicException;
use Symfony\Component\HttpFoundation\FileBag;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ServerBag;
use Symfony\Component\HttpFoundation\UriSigner;

final class HttpUncommonInputsTest extends TestCase
{
    #[DataProvider('credentials')]
    public function testBasicCredentialsUseTheLenientDecoder(string $text, ?array $expected)
    {
        $headers = (new ServerBag(['HTTP_AUTHORIZATION' => 'Basic '.$text]))->getHeaders();
        self::assertSame($expected, isset($headers['PHP_AUTH_USER']) ? [$headers['PHP_AUTH_USER'], $headers['PHP_AUTH_PW']] : null);
        self::assertSame('Basic '.$text, $headers['AUTHORIZATION']);
    }

    public static function credentials(): iterable
    {
        yield 'padded' => ['dTpwdw==', ['u', 'pw']];
        yield 'without padding' => ['dTpwdw', ['u', 'pw']];
        yield 'spaces' => ["d T\tp w d w", ['u', 'pw']];
        yield 'padding inside' => ['dTpw=dTpw', ['u', 'pu:p']];
        yield 'other bytes' => ["\xff!dTpw", ['u', 'p']];
        yield 'last character alone' => ['dTpwd', ['u', 'p']];
        yield 'no colon' => ['dXNlcg==', null];
        yield 'nothing' => ['!!', null];
    }

    public function testCredentialsOfTheServer()
    {
        self::assertSame(['A' => '1', 'PHP_AUTH_USER' => 'u', 'PHP_AUTH_PW' => '', 'AUTHORIZATION' => 'Basic dTo='], (new ServerBag(['PHP_AUTH_PW' => null, 'HTTP_A' => '1', 'PHP_AUTH_USER' => 'u']))->getHeaders());
        self::assertSame(['PHP_AUTH_USER' => 'u', 'PHP_AUTH_PW' => 'é', 'AUTHORIZATION' => 'Basic '.base64_encode('u:é')], (new ServerBag(['PHP_AUTH_PW' => 'é', 'PHP_AUTH_USER' => 'u']))->getHeaders());
        self::assertSame([], (new ServerBag(['PHP_AUTH_PW' => 'p']))->getHeaders());
    }

    #[DataProvider('uploads')]
    public function testUploadsWithoutAFile(array $files, array $expected)
    {
        self::assertSame($expected, (new FileBag($files))->all());
    }

    public static function uploads(): iterable
    {
        $row = ['name' => '', 'full_path' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0];
        $old = array_diff_key($row, ['full_path' => 1]);
        yield 'one' => [['a' => $row], ['a' => null]];
        yield 'both formats' => [['a' => $row, 3 => $old], ['a' => null, 3 => null]];
        yield 'another order' => [['a' => array_reverse($row)], ['a' => null]];
        yield 'nested' => [['a' => $row, 'b' => ['c' => $old]], ['a' => null, 'b' => ['c' => null]]];
        yield 'another key' => [['a' => $row + ['z' => 1]], ['a' => $row + ['z' => 1]]];
        yield 'list' => [['a' => [$row, $old]], ['a' => []]];
    }

    public function testTheEntityTagKeepsTheComputedDirectives()
    {
        $response = new Response();
        $response->setEtag('a');
        self::assertSame(['"a"', 'no-cache, private'], [$response->getEtag(), $response->headers->get('Cache-Control')]);
        $response->setLastModified(new DateTimeImmutable('@0'));
        self::assertSame('private, must-revalidate', $response->headers->get('Cache-Control'));
        $response->setEtag('b', true);
        self::assertSame(['W/"b"', 'private, must-revalidate'], [$response->getEtag(), $response->headers->get('Cache-Control')]);
        self::assertTrue($response->headers->hasCacheControlDirective('must-revalidate'));
        $response->headers->remove('Last-Modified');
        $response->setEtag('"c"');
        self::assertSame(['"c"', 'no-cache, private'], [$response->getEtag(), $response->headers->get('Cache-Control')]);
        $response->setPublic();
        $response->setEtag(null);
        self::assertSame([null, 'public'], [$response->getEtag(), $response->headers->get('Cache-Control')]);
        self::assertSame('public', $response->setCache([])->headers->get('Cache-Control'));
        self::assertFalse((new Response('', 204))->isCacheable());
    }

    public function testInvalidParametersNameTheirType()
    {
        $bag = new class extends ParameterBag {
            protected array $parameters {
                get => ['object' => new stdClass(), 'anonymous' => new class extends ArrayObject {}, 'list' => [1]];
            }
        };
        self::assertSame([1], $bag->all('list'));
        foreach (['object' => 'stdClass', 'anonymous' => 'ArrayObject@anonymous'] as $key => $type) {
            try {
                $bag->all($key);
                self::fail('The value is not an array.');
            } catch (BadRequestException $exception) {
                self::assertSame(sprintf('Unexpected value for parameter "%s": expecting "array", got "%s".', $key, $type), $exception->getMessage());
            }
        }
    }

    public function testStringsOfAnInput()
    {
        $input = new InputBag(['list' => ['a'], 'number' => 3, 'empty' => null]);
        self::assertSame(['3', '', 'd'], [$input->getString('number'), $input->getString('empty', 'd'), $input->getString('absent', 'd')]);
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Input value "list" contains a non-scalar value.');
        $input->getString('list');
    }

    public function testHeadersOfASubclassAndEmptyValues()
    {
        $headers = new class extends HeaderBag {
            public array $written = [];

            public function set(string $key, string|array|null $values, bool $replace = true): void
            {
                $this->written[] = $key;
                parent::set($key, $values, $replace);
            }
        };
        $headers->addCacheControlDirective('max-age', '3');
        $headers->removeCacheControlDirective('max-age');
        self::assertSame(['Cache-Control', 'Cache-Control'], $headers->written);
        self::assertSame('', HeaderUtils::toString([], ';'));
        self::assertSame([], HeaderUtils::combine([]));
        self::assertSame([['a'], ['b', 'c']], HeaderUtils::split('a; b=c', ';='));
        self::assertSame('a"b', HeaderUtils::unquote('"a\\"b"'));
    }

    public function testTheFirstSignatureMatchesTheNextOnes()
    {
        $signer = new UriSigner('secret');
        $links = [];
        for ($i = 0; $i < 3; ++$i) {
            $links[] = $signer->sign('https://host/p?b=2&a=1', 99999999999);
        }
        self::assertCount(1, array_unique($links));
        self::assertTrue($signer->check($links[0]));
        self::assertTrue($signer->check($links[0]));
        self::assertFalse($signer->check($links[0].'&c=1'));
        self::assertFalse($signer->check($signer->sign('/p', 1)));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('URI query parameter conflict: parameter name "_hash" is reserved.');
        $signer->sign('/p?_hash=1', 1);
    }
}
