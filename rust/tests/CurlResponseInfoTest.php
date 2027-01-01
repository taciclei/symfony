<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\Exception\TransportException;

#[RequiresPhpExtension('curl')]
final class CurlResponseInfoTest extends TestCase
{
    /** @var resource */
    private static $process;
    private static string $script;
    private static string $url;

    public static function setUpBeforeClass(): void
    {
        self::$script = tempnam(sys_get_temp_dir(), 'curl').'.php';
        file_put_contents(self::$script, <<<'PHP'
            <?php
            http_response_code((int) substr($_SERVER['REQUEST_URI'], 1, 3));
            header('Content-Type: text/plain');
            echo 'body';
            if (str_ends_with($_SERVER['REQUEST_URI'], '/slow')) {
                echo str_repeat('.', 70000);
                flush();
                usleep(50000);
                echo 'end';
            }
            PHP);
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($server, false);
        fclose($server);
        self::$url = 'http://'.$address;
        self::$process = proc_open([\PHP_BINARY, '-n', '-S', $address, self::$script], [1 => ['file', \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], 2 => ['file', \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 250 && !$socket = @fsockopen(...explode(':', $address)); ++$i) {
            usleep(20000);
        }
        fclose($socket);
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$process);
        proc_close(self::$process);
        unlink(self::$script);
        unlink(substr(self::$script, 0, -4));
    }

    public function testFieldsAgreeWithTheFullInfoAtEveryStage()
    {
        $response = (new CurlHttpClient())->request('GET', self::$url.'/200/slow', ['user_data' => 'mine']);
        self::assertNull($response->getInfo('error'));
        self::assertSame(0, $response->getInfo('http_code'));
        self::assertSame(200, $response->getStatusCode());
        foreach (['http_code' => 200, 'error' => null, 'url' => self::$url.'/200/slow', 'user_data' => 'mine', 'canceled' => false] as $name => $value) {
            self::assertSame($value, $response->getInfo($name));
            self::assertSame($value, $response->getInfo()[$name]);
        }
        self::assertStringEndsWith('.end', $response->getContent());
        self::assertSame(200, $response->getInfo('http_code'));
        self::assertStringContainsString('GET /200/slow HTTP/1.1', $response->getInfo('debug'));
        self::assertSame($response->getInfo(), $response->getInfo());
    }

    public function testFieldsKeepTheirOrder()
    {
        $client = new CurlHttpClient();
        $first = $client->request('GET', self::$url.'/200');
        $first->getInfo();
        $first->getContent();
        $second = $client->request('GET', self::$url.'/200');
        $second->getContent();
        $keys = array_keys($second->getInfo());
        self::assertSame(array_keys($first->getInfo()), $keys);
        self::assertSame(['debug', 'trailers'], \array_slice($keys, -2));

        $empty = $client->request('GET', self::$url.'/204');
        self::assertSame(0, $empty->getInfo('http_code'));
        self::assertSame(204, $empty->getStatusCode());
        self::assertSame(['debug', 'trailers'], \array_slice(array_keys($empty->getInfo()), -2));
    }

    public function testACanceledResponseKeepsTheStateOfItsLastRead()
    {
        $response = (new CurlHttpClient())->request('GET', self::$url.'/404/slow');
        self::assertSame(404, $response->getStatusCode());
        try {
            $response->getHeaders();
            self::fail('The status code must be refused.');
        } catch (ClientException $e) {
            self::assertStringContainsString('HTTP/1.1 404 Not Found returned for', $e->getMessage());
        }
        $response->cancel();
        self::assertSame('Response has been canceled.', $response->getInfo('error'));
        self::assertTrue($response->getInfo('canceled'));
        self::assertSame(404, $response->getInfo('http_code'));
    }

    public function testTheLoggerReceivesTheSameFields()
    {
        $logger = new class extends AbstractLogger {
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
        $client = new CurlHttpClient();
        $client->setLogger($logger);
        foreach (['/200/slow', '/204', '/500'] as $i => $path) {
            $client->request('GET', self::$url.$path)->getContent(false);
            [$level, $message, $context] = $logger->records[2 * $i + 1];
            self::assertSame(['info', 'Response: "{http_code} {url}" {total_time} seconds'], [$level, $message]);
            self::assertIsFloat($context['total_time']);
            self::assertSame(['http_code' => (int) substr($path, 1), 'url' => self::$url.$path], array_diff_key($context, ['total_time' => 0]));
        }
    }

    public function testAFailedConnectionKeepsItsError()
    {
        $response = (new CurlHttpClient())->request('GET', 'http://127.0.0.1:1/');
        self::assertNull($response->getInfo('error'));
        try {
            $response->getStatusCode();
            self::fail('The connection must fail.');
        } catch (TransportException $e) {
            self::assertSame($e->getMessage(), $response->getInfo('error'));
        }
        self::assertSame(0, $response->getInfo('http_code'));
    }
}
