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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpCache\Store;

final class HttpCacheEntriesTest extends TestCase
{
    private Store $store;
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/sf-cache-entries-'.bin2hex(random_bytes(6));
        $this->store = new Store($this->root);
    }

    protected function tearDown(): void
    {
        $this->store->clear();
        rmdir($this->root);
    }

    #[DataProvider('provideVariants')]
    public function testTheNewestMatchingVariantIsRestored(array $headers, ?string $expected)
    {
        foreach ([
            ['any', ['Accept' => 'text/html'], 'Accept, X-Missing'],
            ['french', ['Accept-Language' => 'fr'], 'accept_language'],
            ['quoted', ['X-Value' => "a\";}\0b"], "X-Value ,\tAccept"],
            ['both', ['Accept-Language' => 'en', 'X-Value' => 'b'], ['Accept-Language', 'X-Value']],
        ] as [$content, $request, $vary]) {
            $this->store->write($this->request($request), (new Response($content))->setVary($vary));
        }

        $response = $this->store->lookup($this->request($headers));
        self::assertSame($expected, $response ? file_get_contents($response->headers->get('X-Body-File')) : null);
        self::assertSame($expected ? 200 : null, $response?->getStatusCode());
    }

    public static function provideVariants(): iterable
    {
        yield [['Accept-Language' => 'en', 'X-Value' => 'b'], 'both'];
        yield [['X-Value' => "a\";}\0b"], 'quoted'];
        yield [['Accept-Language' => 'fr', 'X-Value' => 'c'], 'french'];
        yield [['Accept' => 'text/html'], 'any'];
        yield [['Accept' => 'text/html', 'X-Missing' => ''], null];
        yield [['Accept-Language' => 'de'], null];
        yield [[], null];
    }

    public function testDamagedMetadataIsAMiss()
    {
        $request = $this->request([]);
        $path = $this->store->getPath($this->store->write($request, new Response('a')));
        self::assertNotNull($this->store->lookup($request));

        $entries = file_get_contents($path);
        foreach ([substr($entries, 0, -1), substr($entries, 1), '', 'a:0:{}'] as $damaged) {
            file_put_contents($path, $damaged);
            self::assertNull(@$this->store->lookup($this->request([])));
        }
    }

    public function testUnusualMetadataIsLeftToPhp()
    {
        $request = $this->request([]);
        $request->headers->set('1', 'one');
        $response = new Response('numeric');
        $response->setVary('1');
        $this->store->write($request, $response);

        self::assertNotNull($this->store->lookup(clone $request));
        self::assertNull($this->store->lookup($this->request([])));
    }

    private function request(array $headers): Request
    {
        $request = Request::create('https://example.com/page');
        $request->headers->replace($headers);

        return $request;
    }
}
