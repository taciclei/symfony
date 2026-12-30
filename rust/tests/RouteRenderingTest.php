<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Tests\Rust;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Exception\MissingMandatoryParametersException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\Matcher\RedirectableUrlMatcher;
use Symfony\Component\Routing\Matcher\RedirectableUrlMatcherInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

class RouteRenderingTest extends TestCase
{
    #[DataProvider('provideUrls')]
    public function testEveryGeneratorWritesTheSameUrl(string $expected, string $name, array $parameters = [], int $type = UrlGeneratorInterface::ABSOLUTE_PATH)
    {
        foreach (self::generators() as $generator) {
            // PHP generates the first URL of each kind.
            $first = $generator->generate($name, $parameters, $type);
            self::assertSame($expected, $first);
            self::assertSame($expected, $generator->generate($name, $parameters, $type));
        }
    }

    public static function provideUrls(): iterable
    {
        yield 'text' => ['/app.php/', 'home'];
        yield 'number' => ['/app.php/post/12', 'post', ['id' => 12]];
        yield 'number with decimals' => ['/app.php/?a=1.5&b=1.0E%2B25', 'home', ['a' => 1.5, 'b' => 1e25]];
        yield 'default value' => ['/app.php/list', 'list', ['page' => '1']];
        yield 'other value' => ['/app.php/list/2', 'list', ['page' => 2]];
        yield 'encoded slash' => ['/app.php/file/a%2Fb', 'file', ['path' => 'a%2Fb']];
        yield 'nested query' => ['/app.php/?a%5Bb%5D%5B0%5D=1&a%5Bb%5D%5B1%5D=2', 'home', ['a' => ['b' => [1, 2]]]];
        yield 'object in the query' => ['/app.php/?o%5Ba%5D=1&o%5Bb%5D%5Bc%5D=x', 'home', ['o' => (object) ['a' => 1, 'b' => (object) ['c' => 'x']]]];
        yield 'object without properties' => ['/app.php/', 'home', ['o' => new \stdClass()]];
        yield 'text object' => ['/app.php/file/a?q=b', 'file', ['path' => new Text('a'), 'q' => new Text('b')]];
        yield 'query and fragment' => ['/app.php/?a=1&b=2#x%20y', 'home', ['a' => 1, '_query' => ['b' => 2], '_fragment' => 'x y']];
        yield 'fragment object' => ['/app.php/#end', 'home', ['_fragment' => new Text('end')]];
        yield 'relative path' => ['../post/12', 'post', ['id' => 12], UrlGeneratorInterface::RELATIVE_PATH];
        yield 'absolute URL' => ['http://localhost:8080/app.php/post/12', 'post', ['id' => 12], UrlGeneratorInterface::ABSOLUTE_URL];
        yield 'host' => ['//fr.example.org:8080/app.php/host', 'host', ['sub' => 'fr']];
        yield 'date' => ['/app.php/date/2026-12-31', 'date', ['date' => '2026-12-31']];
        // The generator ignores the assertion that February has fewer days.
        yield 'date without assertion' => ['/app.php/date/2026-02-31', 'date', ['date' => '2026-02-31']];
        yield 'case of a long requirement' => ['/app.php/code/ABC-def', 'code', ['code' => 'ABC-def']];
    }

    #[DataProvider('provideErrors')]
    public function testEveryGeneratorReportsTheSameError(string $class, string $message, string $name, array $parameters = [])
    {
        foreach (self::generators() as $generator) {
            $generator->generate('home');
            for ($i = 0; $i < 3; ++$i) {
                try {
                    $generator->generate($name, $parameters);
                    self::fail('An exception was expected.');
                } catch (ExceptionInterface $e) {
                    self::assertSame([$class, $message], [$e::class, $e->getMessage()]);
                    self::assertSame(UrlGenerator::class, $e->getTrace()[0]['class'] ?? null);
                    self::assertStringContainsString('doGenerate', $e->getTrace()[0]['function']);
                }
            }
        }
    }

    public static function provideErrors(): iterable
    {
        yield 'missing' => [MissingMandatoryParametersException::class, 'Some mandatory parameters are missing ("id") to generate a URL for route "post".', 'post'];
        yield 'invalid' => [InvalidParameterException::class, 'Parameter "id" for route "post" must match "\d+" ("a" given) to generate a corresponding URL.', 'post', ['id' => 'a']];
        yield 'invalid object' => [InvalidParameterException::class, 'Parameter "id" for route "post" must match "\d+" ("{route}" given) to generate a corresponding URL.', 'post', ['id' => new Text('{route}')]];
        yield 'invalid encoded slash' => [InvalidParameterException::class, 'Parameter "id" for route "post" must match "\d+" ("1%2F2" given) to generate a corresponding URL.', 'post', ['id' => '1%2F2']];
        yield 'invalid date' => [InvalidParameterException::class, 'Parameter "date" for route "date" must match "'.Requirement::DATE_YMD.'" ("2026-13-01" given) to generate a corresponding URL.', 'date', ['date' => '2026-13-01']];
        yield 'dot segments' => [InvalidParameterException::class, 'Parameter "path" for route "file" must not add "." or ".." segments to the path ("a/../b" given) to generate a corresponding URL.', 'file', ['path' => 'a/../b']];
        yield 'query that is not an array' => [InvalidParameterException::class, 'Parameter "_query" must be an array of query parameters.', 'home', ['_query' => 'a']];
    }

    public function testUnknownRoute()
    {
        foreach (self::generators() as $generator) {
            $generator->generate('home');
            for ($i = 0; $i < 3; ++$i) {
                try {
                    $generator->generate('nothing', ['_locale' => 'fr_BE']);
                    self::fail('An exception was expected.');
                } catch (RouteNotFoundException $e) {
                    self::assertSame('Unable to generate a URL for the named route "nothing" as such route does not exist.', $e->getMessage());
                    self::assertSame('generate', $e->getTrace()[0]['function']);
                }
            }
        }
    }

    public function testObjectsAreReadTheSameNumberOfTimes()
    {
        foreach (self::generators() as $generator) {
            $counts = [];
            for ($i = 0; $i < 3; ++$i) {
                $calls = new \ArrayObject();
                $generator->generate('file', ['path' => new Text('a', $calls), 'x' => new Text('b', $calls), '_fragment' => new Text('c', $calls)]);
                $counts[] = implode($calls->getArrayCopy());
            }
            // PHP does the first one.
            self::assertSame('aabc', $counts[0]);
            self::assertSame(array_fill(0, 3, $counts[0]), $counts);
        }
    }

    public function testAnObjectThatThrowsIsReadOnce()
    {
        foreach (self::generators() as $generator) {
            $generator->generate('home', ['a' => 1]);
            $generator->generate('file', ['path' => 'a']);
            for ($i = 0; $i < 3; ++$i) {
                $calls = new \ArrayObject();
                foreach ([['path' => new Text(null, $calls)], ['path' => 'a', 'q' => ['r' => new Text(null, $calls)]]] as $parameters) {
                    try {
                        $generator->generate('file', $parameters);
                        self::fail('An exception was expected.');
                    } catch (\DomainException $e) {
                        self::assertSame('No text.', $e->getMessage());
                    }
                }
                self::assertCount(2, $calls);
            }
        }
    }

    public function testCircularReference()
    {
        $object = new \stdClass();
        $object->child = (object) ['parent' => $object];
        foreach (self::generators() as $generator) {
            for ($i = 0; $i < 3; ++$i) {
                try {
                    $generator->generate('home', ['o' => $object]);
                    self::fail('An exception was expected.');
                } catch (InvalidParameterException $e) {
                    self::assertSame('Parameters for route "home" cannot contain a circular reference (in object of class "stdClass").', $e->getMessage());
                }
            }
        }
    }

    public function testErrorsAreLogged()
    {
        $given = new Text('a');
        foreach (self::generators($logger = new ErrorLogger()) as $generator) {
            $generator->setStrictRequirements(false);
            $logger->errors = [];
            $generator->generate('home');
            for ($i = 0; $i < 3; ++$i) {
                self::assertSame('', $generator->generate('post', ['id' => $given]));
                self::assertSame('', $generator->generate('file', ['path' => '../a']));
            }
            $message = 'Parameter "{parameter}" for route "{route}" must match "{expected}" ("{given}" given) to generate a corresponding URL.';
            self::assertCount(6, $logger->errors);
            foreach ($logger->errors as $i => $error) {
                self::assertSame($i % 2 ? '../a' : $given, $error[1]['given']);
                if (!($i % 2)) {
                    self::assertSame([$message, ['parameter' => 'id', 'route' => 'post', 'expected' => '\d+', 'given' => $given]], $error);
                }
            }
        }
    }

    public function testAContextWithItsOwnMethodsIsCalledInTheSameOrder()
    {
        $calls = [];
        foreach (self::generators(null, $context = new JournalContext('/app.php')) as $generator) {
            $generator->generate('home');
            for ($i = 0; $i < 3; ++$i) {
                $context->calls = [];
                self::assertSame('/app.php/post/1', $generator->generate('post', ['id' => 1]));
                $calls[] = $context->calls;
            }
        }
        self::assertCount(12, $calls);
        foreach ($calls as $list) {
            self::assertSame(['getHost', 'getBaseUrl'], $list);
        }
    }

    public function testMatchersOnlyNeedTheMethodsThatTheyCall()
    {
        $routes = new RouteCollection();
        $routes->add('home', new Route('/'));
        $routes->add('post', new Route('/post/{id}', [], ['id' => '\d+']));
        $routes->add('secure', new Route('/secure/', [], [], [], '', ['https']));
        $tables = (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();

        $context = new JournalContext();
        $matchers = [new RedirectingMatcher($tables, $context), new RedirectingRouteMatcher($routes, $context)];
        foreach ($matchers as $matcher) {
            for ($i = 0; $i < 3; ++$i) {
                $context->calls = [];
                self::assertSame(['_route' => 'home'], $matcher->match('/'));
                self::assertEquals(['_route' => 'post', 'id' => '12'], $matcher->match('/post/12'));
                self::assertSame([], $context->calls);
                self::assertSame(['to' => '/secure/', 'scheme' => 'https', '_route' => 'secure'], array_diff_key($matcher->match('/secure'), ['_scheme_redirect' => true]));
                self::assertSame(['setScheme https', 'setScheme http'], $context->calls);
            }
        }
    }

    /**
     * @return iterable<UrlGenerator>
     */
    private static function generators(?ErrorLogger $logger = null, ?RequestContext $context = null): iterable
    {
        $routes = new RouteCollection();
        $routes->add('home', new Route('/'));
        $routes->add('post', new Route('/post/{id}', [], ['id' => '\d+']));
        $routes->add('list', new Route('/list/{page}', ['page' => 1]));
        $routes->add('file', new Route('/file/{path}', [], ['path' => '.+']));
        $routes->add('date', new Route('/date/{date}', [], ['date' => Requirement::DATE_YMD]));
        $routes->add('code', new Route('/code/{code}', [], ['code' => '(?!x-)[a-z]{3}-(?:abc|def|ghi|jkl|mno)(?:-[0-9]+)?']));
        $routes->add('host', new Route('/host', [], ['sub' => '[a-z]+'], [], '{sub}.example.org'));
        $tables = (new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes();
        $context ??= new RequestContext('/app.php', 'GET', 'localhost', 'http', 8080, 443, '/list/3');

        yield new CompiledUrlGenerator($tables, $context, $logger);
        yield new ExtendedCompiledGenerator($tables, $context, $logger);
        yield new UrlGenerator($routes, $context, $logger);
        yield new CustomGenerator($routes, $context, $logger);
    }
}

class Text implements \Stringable
{
    public function __construct(
        private ?string $text,
        private ?\ArrayObject $calls = null,
    ) {
    }

    public function __toString(): string
    {
        $this->calls?->append($this->text ?? '-');

        return $this->text ?? throw new \DomainException('No text.');
    }
}

class ExtendedCompiledGenerator extends CompiledUrlGenerator
{
    private string $locale = 'none';
}

class CustomGenerator extends UrlGenerator
{
    protected function doGenerate(array $variables, array $defaults, array $requirements, array $tokens, array $parameters, string $name, int $referenceType, array $hostTokens, array $requiredSchemes = []): string
    {
        return parent::doGenerate($variables, $defaults, $requirements, $tokens, $parameters, $name, $referenceType, $hostTokens, $requiredSchemes);
    }
}

class ErrorLogger extends AbstractLogger
{
    public array $errors = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->errors[] = [$message, $context];
    }
}

class JournalContext extends RequestContext
{
    public array $calls = [];

    public function getHost(): string
    {
        $this->calls[] = 'getHost';

        return parent::getHost();
    }

    public function getBaseUrl(): string
    {
        $this->calls[] = 'getBaseUrl';

        return parent::getBaseUrl();
    }

    public function setScheme(string $scheme): static
    {
        $this->calls[] = 'setScheme '.$scheme;

        return parent::setScheme($scheme);
    }
}

class RedirectingMatcher extends CompiledUrlMatcher implements RedirectableUrlMatcherInterface
{
    public function redirect(string $path, string $route, ?string $scheme = null): array
    {
        return ['to' => $path, 'scheme' => $scheme];
    }
}

class RedirectingRouteMatcher extends RedirectableUrlMatcher
{
    public function redirect(string $path, string $route, ?string $scheme = null): array
    {
        return ['to' => $path, 'scheme' => $scheme];
    }
}
