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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\Response\CurlResponse;

#[RequiresPhpExtension('curl')]
final class CurlResponseStateTest extends TestCase
{
    /** @var resource */
    private $process;
    private string $url;

    protected function setUp(): void
    {
        $script = <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0');
            echo stream_socket_get_name($server, false), "\n";
            while ($client = stream_socket_accept($server, 30)) {
                $head = '';
                while (!str_contains($head, "\r\n\r\n") && '' !== $line = (string) fgets($client)) {
                    $head .= $line;
                }
                fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 4\r\nConnection: close\r\n\r\nbody");
                fclose($client);
            }
            PHP;
        $this->process = proc_open([\PHP_BINARY, '-n', '-r', $script], [1 => ['pipe', 'w']], $pipes);
        $this->url = 'http://'.trim(fgets($pipes[1])).'/';
    }

    protected function tearDown(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }

    public function testSentHeadersStayInTheirOwnResponse()
    {
        $client = new CurlHttpClient();
        $client->setLogger(new NullLogger());
        $traced = $client->request('GET', $this->url, ['extra' => ['curl' => [\CURLINFO_HEADER_OUT => true]]]);
        foreach ($client->stream($traced) as $chunk) {
            $chunk->getContent();
        }
        self::assertStringStartsWith("GET / HTTP/1.1\r\n", $traced->getInfo('request_header'));
        self::assertSame(['request_header', 'debug', 'trailers'], array_values(array_intersect(array_keys($traced->getInfo()), ['trailers', 'request_header', 'debug'])));

        $response = $client->request('GET', $this->url);
        self::assertSame('body', $response->getContent());
        self::assertArrayNotHasKey('request_header', $response->getInfo());
    }

    #[DataProvider('fields')]
    public function testAReadForgetsTheStatusOfAnAbandonedAttempt(?string $field)
    {
        $response = (new CurlHttpClient())->request('GET', $this->url);
        // What a first attempt leaves when its connection breaks after the status line
        $info = new ReflectionProperty(CurlResponse::class, 'info');
        $info->setValue($response, ['http_code' => 404] + $info->getValue($response));
        $response->getInfo($field);
        self::assertSame(0, $info->getValue($response)['http_code']);
        self::assertSame(200, $response->getStatusCode());
    }

    public static function fields(): iterable
    {
        yield ['error'];
        yield ['http_code'];
        yield ['url'];
        yield [null];
    }
}
