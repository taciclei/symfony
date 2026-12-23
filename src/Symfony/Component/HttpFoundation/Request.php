<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Exception\ConflictingHeadersException;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Internal\RequestDataMethods;
use Symfony\Component\HttpFoundation\Internal\RequestFormatMethods;
use Symfony\Component\HttpFoundation\Internal\RequestLocaleMethods;
use Symfony\Component\HttpFoundation\Internal\RequestReadMethods;
use Symfony\Component\HttpFoundation\Internal\RequestSessionMethods;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

use function class_exists as isClassLoaded;
use function get_debug_type as debugType;
use function json_decode as decodeJson;
use function preg_split as splitTags;
use function str_starts_with as startsWith;
use function strpos as positionOf;
use function strrchr as fromLastOccurrence;
use function substr as sliceString;
use function symfony_rust_accept_bound as acceptBound;
use function symfony_rust_accept_read as readAccept;
use function symfony_rust_body_decode as decodeBody;
use function symfony_rust_etag_split_builtin as builtinETagSplit;
use function symfony_rust_format_read as readFormat;
use function symfony_rust_format_subtype as readFormatWithSubtype;
use function symfony_rust_http_disallowed as httpDisallowed;
use function symfony_rust_http_method as readHttpMethod;
use function symfony_rust_http_method_test as testHttpMethod;
use function symfony_rust_language_read as readLanguage;
use function symfony_rust_mime_all as readMimeTypes;
use function symfony_rust_mime_first as readMimeType;
use function symfony_rust_mime_list as readMimeList;
use function symfony_rust_mime_row as formatMimeTypes;
use function symfony_rust_mime_write as writeMimeTypes;
use function symfony_rust_network_read as readNetwork;
use function symfony_rust_parse_globals as parseGlobals;
use function symfony_rust_path_read as readPath;
use function symfony_rust_preference_read as readPreference;
use function symfony_rust_query_normalize as normalizeQuery;
use function symfony_rust_render_text as renderText;
use function symfony_rust_request_clone_bags as cloneRequestBags;
use function symfony_rust_request_etags as readETags;
use function symfony_rust_request_inherit_format as inheritRequestFormat;
use function symfony_rust_request_replacements as replaceRequestBags;
use function symfony_rust_route_format as readRouteFormat;
use function symfony_rust_session_cookies as sessionCookies;
use function symfony_rust_session_present as sessionPresent;
use function symfony_rust_session_ready as readySession;
use function symfony_rust_session_target as sessionTarget;
use function trim as trimString;

// Help opcache.preload discover always-needed symbols
class_exists(AcceptHeader::class);
class_exists(FileBag::class);
class_exists(HeaderBag::class);
class_exists(HeaderUtils::class);
class_exists(InputBag::class);
class_exists(ParameterBag::class);
class_exists(ServerBag::class);

if (!\defined('SYMFONY_RUST_ABI_1') || !trait_exists(RequestDataMethods::class, false)) {
    require_once __DIR__.'/Internal/RequestDataMethods.php';
}
if (!\defined('SYMFONY_RUST_ABI_1') || !trait_exists(RequestFormatMethods::class, false)) {
    require_once __DIR__.'/Internal/RequestFormatMethods.php';
}
if (!\defined('SYMFONY_RUST_ABI_1') || !trait_exists(RequestLocaleMethods::class, false)) {
    require_once __DIR__.'/Internal/RequestLocaleMethods.php';
}
if (!\defined('SYMFONY_RUST_ABI_1') || !trait_exists(RequestReadMethods::class, false)) {
    require_once __DIR__.'/Internal/RequestReadMethods.php';
}
if (!\defined('SYMFONY_RUST_ABI_1') || !trait_exists(RequestSessionMethods::class, false)) {
    require_once __DIR__.'/Internal/RequestSessionMethods.php';
}

/**
 * Request represents an HTTP request.
 *
 * The methods dealing with URL accept / return a raw path (% encoded):
 *   * getBasePath
 *   * getBaseUrl
 *   * getPathInfo
 *   * getRequestUri
 *   * getUri
 *   * getUriForPath
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class Request
{
    use RequestDataMethods;
    use RequestFormatMethods;
    use RequestLocaleMethods;
    use RequestReadMethods;
    use RequestSessionMethods;

    public const HEADER_FORWARDED = 0b000001; // When using RFC 7239
    public const HEADER_X_FORWARDED_FOR = 0b000010;
    public const HEADER_X_FORWARDED_HOST = 0b000100;
    public const HEADER_X_FORWARDED_PROTO = 0b001000;
    public const HEADER_X_FORWARDED_PORT = 0b010000;
    public const HEADER_X_FORWARDED_PREFIX = 0b100000;

    public const HEADER_X_FORWARDED_AWS_ELB = 0b0011010; // AWS ELB doesn't send X-Forwarded-Host
    public const HEADER_X_FORWARDED_TRAEFIK = 0b0111110; // All "X-Forwarded-*" headers sent by Traefik reverse proxy

    public const SUB_REQUEST_TRUSTED_HEADER_SET = 'SYMFONY_SUB_REQUEST_TRUSTED_HEADER_SET';

    public const METHOD_HEAD = 'HEAD';
    public const METHOD_GET = 'GET';
    public const METHOD_POST = 'POST';
    public const METHOD_PUT = 'PUT';
    public const METHOD_PATCH = 'PATCH';
    public const METHOD_DELETE = 'DELETE';
    public const METHOD_PURGE = 'PURGE';
    public const METHOD_OPTIONS = 'OPTIONS';
    public const METHOD_TRACE = 'TRACE';
    public const METHOD_CONNECT = 'CONNECT';
    public const METHOD_QUERY = 'QUERY';

    private const FORWARDED_PARAMS = [
        self::HEADER_X_FORWARDED_FOR => 'for',
        self::HEADER_X_FORWARDED_HOST => 'host',
        self::HEADER_X_FORWARDED_PROTO => 'proto',
        self::HEADER_X_FORWARDED_PORT => 'host',
    ];

    /**
     * Names for headers that can be trusted when
     * using trusted proxies.
     *
     * The FORWARDED header is the standard as of rfc7239.
     *
     * The other headers are non-standard, but widely used
     * by popular reverse proxies (like Apache mod_proxy or Amazon EC2).
     */
    private const TRUSTED_HEADERS = [
        self::HEADER_FORWARDED => 'FORWARDED',
        self::HEADER_X_FORWARDED_FOR => 'X_FORWARDED_FOR',
        self::HEADER_X_FORWARDED_HOST => 'X_FORWARDED_HOST',
        self::HEADER_X_FORWARDED_PROTO => 'X_FORWARDED_PROTO',
        self::HEADER_X_FORWARDED_PORT => 'X_FORWARDED_PORT',
        self::HEADER_X_FORWARDED_PREFIX => 'X_FORWARDED_PREFIX',
    ];

    /**
     * This mapping is used when no exact MIME match is found in $formats.
     *
     * It enables mappings like application/soap+xml -> xml.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc6839
     * @see https://datatracker.ietf.org/doc/html/rfc7303
     * @see https://www.iana.org/assignments/media-types/media-types.xhtml
     */
    private const STRUCTURED_SUFFIX_FORMATS = [
        'json' => 'json',
        'xml' => 'xml',
        'xhtml' => 'html',
        'cbor' => 'cbor',
        'zip' => 'zip',
        'ber' => 'asn1',
        'der' => 'asn1',
        'tlv' => 'tlv',
        'wbxml' => 'xml',
        'yaml' => 'yaml',
    ];

    /**
     * Custom parameters.
     */
    public ParameterBag $attributes {
        set {
            if (!self::$writingBags) {
                trigger_deprecation('symfony/http-foundation', '8.1', 'Directly setting property "attributes" of "%s" is deprecated; pass attributes as a constructor argument or call "initialize()" instead.', static::class);
            }

            $this->attributes = $value;
        }
    }

    /**
     * Request body parameters ($_POST).
     *
     * @see getPayload() for portability between content types
     */
    public InputBag $request {
        set {
            if (!self::$writingBags) {
                trigger_deprecation('symfony/http-foundation', '8.1', 'Directly setting property "request" of "%s" is deprecated; pass the POST data as a constructor argument or call "initialize()" instead.', static::class);
            }

            $this->request = $value;
        }
    }

    /**
     * Query string parameters ($_GET).
     *
     * @var InputBag<string>
     */
    public InputBag $query {
        set {
            if (!self::$writingBags) {
                trigger_deprecation('symfony/http-foundation', '8.1', 'Directly setting property "query" of "%s" is deprecated; pass query parameters as a constructor argument or call "initialize()" instead.', static::class);
            }

            $this->query = $value;
        }
    }

    /**
     * Server and execution environment parameters ($_SERVER).
     */
    public ServerBag $server {
        set {
            if (!self::$writingBags) {
                trigger_deprecation('symfony/http-foundation', '8.1', 'Directly setting property "server" of "%s" is deprecated; pass server parameters as a constructor argument or call "initialize()" instead.', static::class);
            }

            $this->server = $value;
        }
    }

    /**
     * Uploaded files ($_FILES).
     */
    public FileBag $files {
        set {
            if (!self::$writingBags) {
                trigger_deprecation('symfony/http-foundation', '8.1', 'Directly setting property "files" of "%s" is deprecated; pass files as a constructor argument or call "initialize()" instead.', static::class);
            }

            $this->files = $value;
        }
    }

    /**
     * Cookies ($_COOKIE).
     *
     * @var InputBag<string>
     */
    public InputBag $cookies {
        set {
            if (!self::$writingBags) {
                trigger_deprecation('symfony/http-foundation', '8.1', 'Directly setting property "cookies" of "%s" is deprecated; pass cookies as a constructor argument or call "initialize()" instead.', static::class);
            }

            $this->cookies = $value;
        }
    }

    /**
     * Headers (taken from the $_SERVER).
     */
    public HeaderBag $headers {
        set {
            if (!self::$writingBags) {
                trigger_deprecation('symfony/http-foundation', '8.1', 'Directly setting property "headers" of "%s" is deprecated; pass header parameters as a constructor argument or call "initialize()" instead.', static::class);
            }

            $this->headers = $value;
        }
    }

    /**
     * @var string|resource|false|null
     */
    protected $content;

    /**
     * @var string[]|null
     */
    protected ?array $languages = null;

    /**
     * @var string[]|null
     */
    protected ?array $charsets = null;

    /**
     * @var string[]|null
     */
    protected ?array $encodings = null;

    /**
     * @var string[]|null
     */
    protected ?array $acceptableContentTypes = null;

    protected ?string $pathInfo = null;
    protected ?string $requestUri = null;
    protected ?string $baseUrl = null;
    protected ?string $basePath = null;
    protected ?string $method = null;
    protected ?string $format = null;
    protected SessionInterface|\Closure|null $session = null;
    protected ?string $locale = null;
    protected string $defaultLocale = 'en';

    /**
     * @var array<string, string[]>|null
     */
    protected static ?array $formats = null;

    /**
     * @var string[]
     */
    protected static array $trustedProxies = [];

    /**
     * @var string[]
     */
    protected static array $trustedHostPatterns = [];

    /**
     * @var string[]
     *
     * @deprecated since Symfony 8.2, this property is never populated anymore
     */
    protected static array $trustedHosts = [];

    protected static bool $httpMethodParameterOverride = false;

    /**
     * The HTTP methods that can be overridden.
     *
     * @var uppercase-string[]|null
     */
    protected static ?array $allowedHttpMethodOverride = null;

    protected static ?\Closure $requestFactory = null;

    private ?string $preferredFormat = null;

    private bool $isHostValid = true;
    private bool $isForwardedValid = true;
    private bool $isSafeContentPreferred;

    private array $trustedValuesCache = [];

    private static int $trustedHeaderSet = -1;

    /**
     * @var array<string, true>
     */
    private static array $trustedHostsLiterals = [];

    /**
     * @var string[]
     */
    private static array $trustedHostsRegexps = [];

    private bool $isIisRewrite = false;

    private static bool $writingBags = false;

    /**
     * @param array                $query      The GET parameters
     * @param array                $request    The POST parameters
     * @param array                $attributes The request attributes (parameters parsed from the PATH_INFO, ...)
     * @param array                $cookies    The COOKIE parameters
     * @param array                $files      The FILES parameters
     * @param array                $server     The SERVER parameters
     * @param string|resource|null $content    The raw body data
     */
    public function __construct(array $query = [], array $request = [], array $attributes = [], array $cookies = [], array $files = [], array $server = [], $content = null)
    {
        $this->initialize($query, $request, $attributes, $cookies, $files, $server, $content);
    }

    /**
     * Sets the parameters for this request.
     *
     * This method also re-initializes all properties.
     *
     * @param array                $query      The GET parameters
     * @param array                $request    The POST parameters
     * @param array                $attributes The request attributes (parameters parsed from the PATH_INFO, ...)
     * @param array                $cookies    The COOKIE parameters
     * @param array                $files      The FILES parameters
     * @param array                $server     The SERVER parameters
     * @param string|resource|null $content    The raw body data
     */
    public function initialize(array $query = [], array $request = [], array $attributes = [], array $cookies = [], array $files = [], array $server = [], $content = null): void
    {
        self::$writingBags = true;
        try {
            if (\defined('SYMFONY_RUST_ABI_1')) {
                if (symfony_rust_request_bags($this, $request, $query, $attributes, $cookies, $files, $server)) {
                    $this->headers = new HeaderBag($this->server->getHeaders());
                } else {
                    symfony_rust_request_initialize([
                        'request' => fn () => $this->request = new InputBag($request),
                        'query' => fn () => $this->query = new InputBag($query),
                        'attributes' => fn () => $this->attributes = new ParameterBag($attributes),
                        'cookies' => fn () => $this->cookies = new InputBag($cookies),
                        'files' => fn () => $this->files = new FileBag($files),
                        'server' => fn () => $this->server = new ServerBag($server),
                        'headers' => fn () => $this->headers = new HeaderBag($this->server->getHeaders()),
                    ]);
                }
            } else {
                $this->request = new InputBag($request);
                $this->query = new InputBag($query);
                $this->attributes = new ParameterBag($attributes);
                $this->cookies = new InputBag($cookies);
                $this->files = new FileBag($files);
                $this->server = new ServerBag($server);
                $this->headers = new HeaderBag($this->server->getHeaders());
            }
        } finally {
            self::$writingBags = false;
        }

        $this->content = $content;
        $this->languages = null;
        $this->charsets = null;
        $this->encodings = null;
        $this->acceptableContentTypes = null;
        $this->pathInfo = null;
        $this->requestUri = null;
        $this->baseUrl = null;
        $this->basePath = null;
        $this->method = null;
        $this->format = null;
    }

    /**
     * Creates a new request with values from PHP's super globals.
     */
    public static function createFromGlobals(): static
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $parse = \function_exists('symfony_rust_parse_globals') ? parseGlobals($GLOBALS['_SERVER'] ?? null) : null;
            if (false === $parse) {
                if (null === self::$requestFactory) {
                    return self::createRequestFromFactory($_GET, $_POST, [], $_COOKIE, $_FILES, $_SERVER);
                }

                // Cache only the base scope. The callback reads live globals
                // and never retains an application factory.
                if (self::class === static::class) {
                    static $direct = ['globals' => static fn () => self::createRequestFromFactory($_GET, $_POST, [], $_COOKIE, $_FILES, $_SERVER)];

                    return symfony_rust_request_globals($direct);
                }
            }

            // Both paths must resolve request_parse_body at the same call site.
            $readBody = static function (): array {
                try {
                    return @request_parse_body();
                } catch (\RequestParseBodyException) {
                    return [$_POST, $_FILES];
                }
            };
            if ($parse && null === self::$requestFactory) {
                [$post, $files] = $readBody();

                return self::createRequestFromFactory($_GET, $post, [], $_COOKIE, $files, $_SERVER);
            }

            return symfony_rust_request_globals([
                'method' => static fn () => $_SERVER['REQUEST_METHOD'] ?? null,
                'globals' => static fn () => self::createRequestFromFactory($_GET, $_POST, [], $_COOKIE, $_FILES, $_SERVER),
                'parse' => $readBody,
                'factory' => static fn (array $post, array $files) => self::createRequestFromFactory($_GET, $post, [], $_COOKIE, $files, $_SERVER),
            ]);
        }

        if (!\in_array($_SERVER['REQUEST_METHOD'] ?? null, ['PUT', 'DELETE', 'PATCH', 'QUERY'], true)) {
            return self::createRequestFromFactory($_GET, $_POST, [], $_COOKIE, $_FILES, $_SERVER);
        }

        try {
            [$post, $files] = @request_parse_body();
        } catch (\RequestParseBodyException) {
            $post = $_POST;
            $files = $_FILES;
        }

        return self::createRequestFromFactory($_GET, $post, [], $_COOKIE, $files, $_SERVER);
    }

    /**
     * Creates a Request based on a given URI and configuration.
     *
     * The information contained in the URI always take precedence
     * over the other information (server and parameters).
     *
     * @param string               $uri        The URI
     * @param string               $method     The HTTP method
     * @param array                $parameters The query (GET) or request (POST) parameters
     * @param array                $cookies    The request cookies ($_COOKIE)
     * @param array                $files      The request files ($_FILES)
     * @param array                $server     The server parameters ($_SERVER)
     * @param string|resource|null $content    The raw body data
     *
     * @throws BadRequestException When the URI is invalid
     */
    public static function create(string $uri, string $method = 'GET', array $parameters = [], array $cookies = [], array $files = [], array $server = [], $content = null): static
    {
        $server = array_replace([
            'SERVER_NAME' => 'localhost',
            'SERVER_PORT' => 80,
            'HTTP_HOST' => 'localhost',
            'HTTP_USER_AGENT' => 'Symfony',
            'HTTP_ACCEPT' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'HTTP_ACCEPT_LANGUAGE' => 'en-us,en;q=0.5',
            'HTTP_ACCEPT_CHARSET' => 'ISO-8859-1,utf-8;q=0.7,*;q=0.7',
            'REMOTE_ADDR' => '127.0.0.1',
            'SCRIPT_NAME' => '',
            'SCRIPT_FILENAME' => '',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'REQUEST_TIME' => time(),
            'REQUEST_TIME_FLOAT' => microtime(true),
        ], $server);

        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (self::class === static::class && null !== $prepared = symfony_rust_request_prepare($uri, $method, $parameters, $server, self::$requestFactory, $parameters ? self::parseRequestQuery(...) : null)) {
                [$server, $query, $request] = $prepared;
                if (\is_string($query)) {
                    $query = self::parseRequestQuery($query);
                }
                $query ??= [];
                if (null !== self::$requestFactory) {
                    return self::createRequestFromFactory($query, $request, [], $cookies, $files, $server, $content);
                }

                return self::newRequest($query, $request, [], $cookies, $files, $server, $content);
            }

            return symfony_rust_request_create($uri, $method, $parameters, [
                'put' => static function (string $key, mixed $value) use (&$server): void { $server[$key] = $value; },
                'remove_https' => static function () use (&$server): void { unset($server['HTTPS']); },
                'append_port' => static function (int $port) use (&$server): void { $server['HTTP_HOST'] .= ':'.$port; },
                'content_type' => static function () use (&$server): bool { return isset($server['CONTENT_TYPE']); },
                'host' => self::isHostValid(...),
                'invalid' => static fn (string $message) => throw new BadRequestException($message),
                'parse_query' => self::parseRequestQuery(...),
                'factory' => static function (array $query, array $request) use ($cookies, $files, &$server, $content): static {
                    return self::createRequestFromFactory($query, $request, [], $cookies, $files, $server, $content);
                },
            ]);
        }

        $server['PATH_INFO'] = '';
        $server['REQUEST_METHOD'] = strtoupper($method);

        if (($i = strcspn($uri, ':/?#')) && ':' === ($uri[$i] ?? null) && (strspn($uri, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789+-.') !== $i || strcspn($uri, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ'))) {
            throw new BadRequestException('Invalid URI: Scheme is malformed.');
        }
        if (false === $components = parse_url(\strlen($uri) !== strcspn($uri, '?#') ? $uri : $uri.'#')) {
            throw new BadRequestException('Invalid URI.');
        }

        $part = ($components['user'] ?? '').':'.($components['pass'] ?? '');

        if (':' !== $part && \strlen($part) !== strcspn($part, '[]')) {
            throw new BadRequestException('Invalid URI: Userinfo is malformed.');
        }
        if (($part = $components['host'] ?? '') && !self::isHostValid($part)) {
            throw new BadRequestException('Invalid URI: Host is malformed.');
        }
        if (false !== ($i = strpos($uri, '\\')) && $i < strcspn($uri, '?#')) {
            throw new BadRequestException('Invalid URI: A URI cannot contain a backslash.');
        }
        if (\strlen($uri) !== strcspn($uri, "\r\n\t")) {
            throw new BadRequestException('Invalid URI: A URI cannot contain CR/LF/TAB characters.');
        }
        if ('' !== $uri && (\ord($uri[0]) <= 32 || \ord($uri[-1]) <= 32)) {
            throw new BadRequestException('Invalid URI: A URI must not start nor end with ASCII control characters or spaces.');
        }

        if (isset($components['host'])) {
            $server['SERVER_NAME'] = $components['host'];
            $server['HTTP_HOST'] = $components['host'];
        }

        if (isset($components['scheme'])) {
            if ('https' === $components['scheme']) {
                $server['HTTPS'] = 'on';
                $server['SERVER_PORT'] = 443;
            } else {
                unset($server['HTTPS']);
                $server['SERVER_PORT'] = 80;
            }
        }

        if (isset($components['port'])) {
            $server['SERVER_PORT'] = $components['port'];
            $server['HTTP_HOST'] .= ':'.$components['port'];
        }

        if (isset($components['user'])) {
            $server['PHP_AUTH_USER'] = $components['user'];
        }

        if (isset($components['pass'])) {
            $server['PHP_AUTH_PW'] = $components['pass'];
        }

        if ('' === $path = $components['path'] ?? '') {
            $components['path'] = '/';
        } elseif (!isset($components['scheme']) && !isset($components['host']) && '/' !== $path[0]) {
            if (false !== $pos = strpos($path, '/')) {
                $path = substr($path, 0, $pos);
            }

            if (str_contains($path, ':')) {
                throw new BadRequestException('Invalid URI: Path is malformed.');
            }
        }

        switch (strtoupper($method)) {
            case 'POST':
            case 'PUT':
            case 'DELETE':
            case 'QUERY':
                if (!isset($server['CONTENT_TYPE'])) {
                    $server['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
                }
                // no break
            case 'PATCH':
                $request = $parameters;
                $query = [];
                break;
            default:
                $request = [];
                $query = $parameters;
                break;
        }

        $queryString = '';
        if (isset($components['query'])) {
            @parse_str(html_entity_decode($components['query']), $qs);

            if ($query) {
                $query = array_replace($qs, $query);
                $queryString = http_build_query($query, '', '&');
            } else {
                $query = $qs;
                $queryString = $components['query'];
            }
        } elseif ($query) {
            $queryString = http_build_query($query, '', '&');
        }

        $server['REQUEST_URI'] = $components['path'].('' !== $queryString ? '?'.$queryString : '');
        $server['QUERY_STRING'] = $queryString;

        return self::createRequestFromFactory($query, $request, [], $cookies, $files, $server, $content);
    }

    /**
     * Sets a callable able to create a Request instance.
     *
     * This is mainly useful when you need to override the Request class
     * to keep BC with an existing system. It should not be used for any
     * other purpose.
     */
    public static function setFactory(?callable $callable): void
    {
        self::$requestFactory = null === $callable ? null : $callable(...);
    }

    /**
     * Clones a request and overrides some of its parameters.
     *
     * @param array|null $query      The GET parameters
     * @param array|null $request    The POST parameters
     * @param array|null $attributes The request attributes (parameters parsed from the PATH_INFO, ...)
     * @param array|null $cookies    The COOKIE parameters
     * @param array|null $files      The FILES parameters
     * @param array|null $server     The SERVER parameters
     */
    public function duplicate(?array $query = null, ?array $request = null, ?array $attributes = null, ?array $cookies = null, ?array $files = null, ?array $server = null): static
    {
        $dup = clone $this;
        self::$writingBags = true;
        try {
            if (\defined('SYMFONY_RUST_SCOPED_DUPLICATE')) {
                if (null !== ($query ?? $request ?? $attributes ?? $cookies)
                    && (!\function_exists('symfony_rust_request_replacements') || !replaceRequestBags($dup, $request, $query, $attributes, $cookies, null, null))
                ) {
                    // An exception trace can outlive the call and keep its callback.
                    $target = $dup;
                    try {
                        symfony_rust_request_duplicate_bags([
                            'query' => $query,
                            'request' => $request,
                            'attributes' => $attributes,
                            'cookies' => $cookies,
                        ], ['replace' => static function (string $name, array $values) use (&$target): void {
                            match ($name) {
                                'query' => $target->query = self::duplicateStringBag($values),
                                'request' => $target->request = new InputBag($values),
                                'attributes' => $target->attributes = new ParameterBag($values),
                                'cookies' => $target->cookies = self::duplicateStringBag($values),
                                default => throw new \LogicException('Unexpected request bag.'),
                            };
                        }]);
                    } finally {
                        $target = null;
                    }
                }
            } else {
                if (null !== $query) {
                    $dup->query = self::duplicateStringBag($query);
                }
                if (null !== $request) {
                    $dup->request = new InputBag($request);
                }
                if (null !== $attributes) {
                    $dup->attributes = new ParameterBag($attributes);
                }
                if (null !== $cookies) {
                    $dup->cookies = self::duplicateStringBag($cookies);
                }
            }
            // File validation can throw. Keep the clone out of its call arguments.
            if (null !== $files) {
                $dup->files = new FileBag($files);
            }
            if (null !== $server) {
                $dup->server = new ServerBag($server);
                $dup->headers = new HeaderBag($dup->server->getHeaders());
            }
        } finally {
            self::$writingBags = false;
        }
        $dup->languages = null;
        $dup->charsets = null;
        $dup->encodings = null;
        $dup->acceptableContentTypes = null;
        $dup->pathInfo = null;
        $dup->requestUri = null;
        $dup->baseUrl = null;
        $dup->basePath = null;
        $dup->method = null;
        $dup->format = null;

        if (\defined('SYMFONY_RUST_SCOPED_DUPLICATE')) {
            $inherit = \function_exists('symfony_rust_request_inherit_format') ? inheritRequestFormat($this, $dup) : null;
            if (null === $inherit) {
                $source = $this;
                $target = $dup;
                try {
                    // Let Rust borrow both requests without recording them as positional arguments.
                    symfony_rust_request_duplicate_format(null, null, [
                        'original' => &$source,
                        'copy' => &$target,
                        'source' => static function () use (&$source) { return $source->attributes; },
                        'duplicate' => static function () use (&$target) { return $target->attributes; },
                    ]);
                } finally {
                    $source = $target = null;
                }

                return $dup;
            }
        } else {
            $inherit = !$dup->attributes->has('_format') && $this->attributes->has('_format');
        }

        if ($inherit) {
            $dup->attributes->set('_format', $this->attributes->get('_format'));
        }

        if (!$dup->getRequestFormat(null)) {
            $dup->setRequestFormat($this->getRequestFormat(null));
        }

        return $dup;
    }

    /**
     * @return InputBag<string>
     */
    private static function duplicateStringBag(array $values): InputBag
    {
        /** @var InputBag<string> $bag */
        $bag = new InputBag($values);

        return $bag;
    }

    /**
     * Clones the current request.
     *
     * Note that the session is not cloned as duplicated requests
     * are most of the time sub-requests of the main one.
     */
    public function __clone()
    {
        self::$writingBags = true;
        try {
            if (\defined('SYMFONY_RUST_ABI_1') && \function_exists('symfony_rust_request_clone_bags') && cloneRequestBags()) {
                return;
            }

            $this->query = clone $this->query;
            $this->request = clone $this->request;
            $this->attributes = clone $this->attributes;
            $this->cookies = clone $this->cookies;
            $this->files = clone $this->files;
            $this->server = clone $this->server;
            $this->headers = clone $this->headers;
        } finally {
            self::$writingBags = false;
        }
    }

    public function __toString(): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (null !== $text = renderText($this, 'request')) {
                return $text;
            }

            $content = $k = $v = null;
            try {
                // On first use, let the getters publish their caches in order.
                // A custom cookie iterator can change the method or the URI.
                if (self::class === $this::class) {
                    $content = $this->getContent();
                    if (null !== $cookies = renderText($this->cookies, 'cookies')) {
                        return \sprintf('%s %s %s', $this->getMethod(), $this->getRequestUri(), $this->server->get('SERVER_PROTOCOL'))."\r\n".
                            $this->headers.$cookies."\r\n".$content;
                    }
                }

                return symfony_rust_request_render($this, [
                    'content' => self::class === $this::class ? static fn () => null : function () use (&$content): void { $content = $this->getContent(); },
                    'cookies' => fn () => $this->cookies,
                    'row' => static function ($key, $value) use (&$k, &$v): void {
                        $v = $value;
                        $k = $key;
                    },
                    'encode' => static function () use (&$k, &$v) { return http_build_query([$k => $v], '', '; ', \PHP_QUERY_RFC3986); },
                    'scalar' => static function () use (&$k, &$v) { return "$k=$v"; },
                    'protocol' => fn () => $this->server->get('SERVER_PROTOCOL'),
                    'headers' => fn () => (string) $this->headers,
                    'body' => static function () use (&$content) { return (string) $content; },
                ]);
            } finally {
                $content = null;
                $k = null;
                $v = null;
            }
        }

        $content = $this->getContent();

        $cookieHeader = '';
        $cookies = [];

        foreach ($this->cookies as $k => $v) {
            $cookies[] = \is_array($v) ? http_build_query([$k => $v], '', '; ', \PHP_QUERY_RFC3986) : "$k=$v";
        }

        if ($cookies) {
            $cookieHeader = 'Cookie: '.implode('; ', $cookies)."\r\n";
        }

        return
            \sprintf('%s %s %s', $this->getMethod(), $this->getRequestUri(), $this->server->get('SERVER_PROTOCOL'))."\r\n".
            $this->headers.
            $cookieHeader."\r\n".
            $content;
    }

    /**
     * Overrides the PHP global variables according to this request instance.
     *
     * It overrides $_GET, $_POST, $_REQUEST, $_SERVER, $_COOKIE.
     * $_FILES is never overridden, see rfc1867
     */
    public function overrideGlobals(): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $headers = $value = $request = null;
            try {
                symfony_rust_request_publish([
                    'query_string' => function (): void { $this->server->set('QUERY_STRING', static::normalizeQueryString(http_build_query($this->query->all(), '', '&'))); },
                    'get' => function (): void { $_GET = $this->query->all(); },
                    'post' => function (): void { $_POST = $this->request->all(); },
                    'server' => function (): void { $_SERVER = $this->server->all(); },
                    'cookie' => function (): void { $_COOKIE = $this->cookies->all(); },
                    'headers' => function () use (&$headers) { return $headers = $this->headers->all(); },
                    'row' => static function ($row) use (&$value): void { $value = $row; },
                    'join' => static function () use (&$value): string { return implode(', ', $value); },
                    'header' => static function (string $key, string $header): void { $_SERVER[$key] = $header; },
                    'finish_headers' => static function () use (&$headers): void { $headers = null; },
                    'snapshot' => static function () use (&$request): void { $request = ['g' => $_GET, 'p' => $_POST, 'c' => $_COOKIE]; },
                    'start' => static function (): void { $_REQUEST = [[]]; },
                    'append' => static function (string $key) use (&$request): void { $_REQUEST[] = $request[$key]; },
                    'merge' => static function (): void {
                        /** @var list<array> $sources Built by start and append above. */
                        $sources = $_REQUEST;
                        $_REQUEST = array_merge(...$sources);
                    },
                ]);
            } finally {
                $headers = null;
                $value = null;
                $request = null;
            }

            return;
        }

        $this->server->set('QUERY_STRING', static::normalizeQueryString(http_build_query($this->query->all(), '', '&')));

        $_GET = $this->query->all();
        $_POST = $this->request->all();
        $_SERVER = $this->server->all();
        $_COOKIE = $this->cookies->all();

        foreach ($this->headers->all() as $key => $value) {
            $key = strtoupper(str_replace('-', '_', $key));
            if (\in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5'], true)) {
                $_SERVER[$key] = implode(', ', $value);
            } else {
                $_SERVER['HTTP_'.$key] = implode(', ', $value);
            }
        }

        $request = ['g' => $_GET, 'p' => $_POST, 'c' => $_COOKIE];

        $requestOrder = \ini_get('request_order') ?: \ini_get('variables_order');
        $requestOrder = preg_replace('#[^cgp]#', '', strtolower($requestOrder)) ?: 'gp';

        $_REQUEST = [[]];

        foreach (str_split($requestOrder) as $order) {
            $_REQUEST[] = $request[$order];
        }

        $_REQUEST = array_merge(...$_REQUEST);
    }

    /**
     * Sets a list of trusted proxies.
     *
     * You should only list the reverse proxies that you manage directly.
     *
     * @param array                          $proxies          A list of trusted proxies, the string 'REMOTE_ADDR' will be replaced with $_SERVER['REMOTE_ADDR'], and 'private_ranges' or 'PRIVATE_SUBNETS' by IpUtils::PRIVATE_RANGES
     * @param int-mask-of<Request::HEADER_*> $trustedHeaderSet A bit field to set which headers to trust from your proxies
     */
    public static function setTrustedProxies(array $proxies, int $trustedHeaderSet): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            symfony_rust_request_proxies([
                'read' => static function () use (&$proxies) { return $proxies; },
                'remote_isset' => static fn () => isset($_SERVER['REMOTE_ADDR']),
                'remote' => static function ($key) use (&$proxies): void { $proxies[$key] = $_SERVER['REMOTE_ADDR']; },
                'remove' => static function ($key) use (&$proxies): void { unset($proxies[$key]); },
                'reindex' => static function () use (&$proxies): void { $proxies = array_values($proxies); },
                'expand' => static function () use (&$proxies): void { $proxies = array_merge($proxies, IpUtils::PRIVATE_RANGES); },
                'publish' => static function () use (&$proxies): void { self::$trustedProxies = $proxies; },
                'mask' => static function () use ($trustedHeaderSet): void { self::$trustedHeaderSet = $trustedHeaderSet; },
            ]);

            return;
        }

        if (false !== $i = array_search('REMOTE_ADDR', $proxies, true)) {
            if (isset($_SERVER['REMOTE_ADDR'])) {
                $proxies[$i] = $_SERVER['REMOTE_ADDR'];
            } else {
                unset($proxies[$i]);
                $proxies = array_values($proxies);
            }
        }

        if (false !== ($i = array_search('PRIVATE_SUBNETS', $proxies, true)) || false !== ($i = array_search('private_ranges', $proxies, true))) {
            unset($proxies[$i]);
            $proxies = array_merge($proxies, IpUtils::PRIVATE_RANGES);
        }

        self::$trustedProxies = $proxies;
        self::$trustedHeaderSet = $trustedHeaderSet;
    }

    /**
     * Gets the list of trusted proxies.
     *
     * @return string[]
     */
    public static function getTrustedProxies(): array
    {
        return self::$trustedProxies;
    }

    /**
     * Gets the set of trusted headers from trusted proxies.
     *
     * @return int A bit field of Request::HEADER_* that defines which headers are trusted from your proxies
     */
    public static function getTrustedHeaderSet(): int
    {
        return self::$trustedHeaderSet;
    }

    /**
     * Sets a list of trusted host patterns.
     *
     * You should only list the hosts you manage using regexs.
     *
     * @param array $hostPatterns A list of trusted host patterns
     */
    public static function setTrustedHosts(array $hostPatterns): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $hostPattern = null;
            try {
                symfony_rust_request_hosts($hostPatterns, [
                    'format' => static function () use ($hostPatterns): void { self::$trustedHostPatterns = array_map(static fn ($pattern) => \sprintf('{%s}i', $pattern), $hostPatterns); },
                    'reset' => static function (): void { self::$trustedHostsLiterals = []; },
                    'row' => static function ($pattern) use (&$hostPattern): void { $hostPattern = $pattern; },
                    'current' => static function () use (&$hostPattern) { return $hostPattern; },
                    'match' => static function () use (&$hostPattern) { return preg_match('{^\^((?:[a-z0-9_:-]|\\\\[^a-z0-9])++)\$$}Di', $hostPattern, $m) ? $m : []; },
                    'literal' => static function (string $host): void { self::$trustedHostsLiterals[$host] = true; },
                    'publish' => static function (array $patterns): void { self::$trustedHostsRegexps = self::compileHostPatterns($patterns); },
                ]);
            } finally {
                $hostPattern = null;
            }

            return;
        }

        self::$trustedHostPatterns = array_map(static fn ($hostPattern) => \sprintf('{%s}i', $hostPattern), $hostPatterns);
        self::$trustedHostsLiterals = [];
        $regexpPatterns = [];

        foreach ($hostPatterns as $hostPattern) {
            // constant patterns are matched by a hash lookup in getHost(), where the host is lowercase and free of newlines
            if (preg_match('{^\^((?:[a-z0-9_:-]|\\\\[^a-z0-9])++)\$$}Di', $hostPattern, $m)) {
                self::$trustedHostsLiterals[strtolower(preg_replace('{\\\\(.)}s', '$1', $m[1]))] = true;
            } else {
                $regexpPatterns[] = $hostPattern;
            }
        }

        self::$trustedHostsRegexps = self::compileHostPatterns($regexpPatterns);
    }

    /**
     * Gets the list of trusted host patterns.
     *
     * @return string[]
     */
    public static function getTrustedHosts(): array
    {
        return self::$trustedHostPatterns;
    }

    /**
     * Normalizes a query string.
     *
     * It builds a normalized query string, where keys/value pairs are alphabetized,
     * have consistent escaping and unneeded delimiters are removed.
     */
    public static function normalizeQueryString(?string $qs): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (false !== $value = normalizeQuery($qs, false)) {
                return $value;
            }

            return symfony_rust_request_normalize_query($qs, [
                'parse' => HeaderUtils::parseQuery(...),
                'build' => static fn (array $values) => http_build_query($values, '', '&', \PHP_QUERY_RFC3986),
            ]);
        }

        if ('' === ($qs ?? '')) {
            return '';
        }

        $qs = HeaderUtils::parseQuery($qs);
        ksort($qs);

        return http_build_query($qs, '', '&', \PHP_QUERY_RFC3986);
    }

    /**
     * Enables support for the _method request parameter to determine the intended HTTP method.
     *
     * Be warned that enabling this feature might lead to CSRF issues in your code.
     * Check that you are using CSRF tokens when required.
     * If the HTTP method parameter override is enabled, an html-form with method "POST" can be altered
     * and used to send a "PUT" or "DELETE" request via the _method request parameter.
     * If these methods are not protected against CSRF, this presents a possible vulnerability.
     *
     * The HTTP method can only be overridden when the real HTTP method is POST.
     */
    public static function enableHttpMethodParameterOverride(): void
    {
        self::$httpMethodParameterOverride = true;
    }

    /**
     * Checks whether support for the _method request parameter is enabled.
     */
    public static function getHttpMethodParameterOverride(): bool
    {
        return self::$httpMethodParameterOverride;
    }

    /**
     * Sets the list of HTTP methods that can be overridden.
     *
     * Set to null to allow all methods to be overridden (default). Set to an
     * empty array to disallow overrides entirely. Otherwise, provide the list
     * of uppercased method names that are allowed.
     *
     * @param uppercase-string[]|null $methods
     */
    public static function setAllowedHttpMethodOverride(?array $methods): void
    {
        static $native;
        if ($native ??= \defined('SYMFONY_RUST_ABI_1') && \function_exists('symfony_rust_http_disallowed')
            && \function_exists('array_intersect') && !\function_exists(__NAMESPACE__.'\array_intersect')
        ) {
            $rejected = httpDisallowed($methods);
            if (null === $rejected) {
                // PHP conversions can invoke user code or raise a warning.
                symfony_rust_request_allowed_methods($methods, static fn () => throw new \InvalidArgumentException('The HTTP methods "GET", "HEAD", "CONNECT", and "TRACE" cannot be overridden.'));
            }
        } else {
            $rejected = (bool) array_intersect($methods ?? [], ['GET', 'HEAD', 'CONNECT', 'TRACE']);
        }

        if ($rejected) {
            throw new \InvalidArgumentException('The HTTP methods "GET", "HEAD", "CONNECT", and "TRACE" cannot be overridden.');
        }

        self::$allowedHttpMethodOverride = $methods;
    }

    /**
     * Gets the list of HTTP methods that can be overridden.
     *
     * @return uppercase-string[]|null
     */
    public static function getAllowedHttpMethodOverride(): ?array
    {
        return self::$allowedHttpMethodOverride;
    }

    private function readSessionScoped(): SessionInterface
    {
        if (true === $session = sessionTarget($this)) {
            // Capture the factory before reentry and release it before the typed setter.
            /** @var \Closure $session */
            $session = $this->session;
            $this->setSession($session = $session());

            return $session;
        }
        if (false === $session) {
            throw new SessionNotFoundException('Session has not been set.');
        }
        if (null !== $session) {
            return $session;
        }

        return symfony_rust_request_session($this, [
            'read' => fn () => $this->session,
            'instance' => static fn ($session) => $session instanceof SessionInterface,
            'missing' => static fn () => throw new SessionNotFoundException('Session has not been set.'),
        ]);
    }

    /**
     * Whether the request contains a Session which was started in one of the
     * previous requests.
     */
    public function hasPreviousSession(): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (null !== $present = sessionCookies($this)) {
                return $present && $this->cookies->has((readySession($this) ?? $this->getSession())->getName());
            }

            return symfony_rust_request_previous_session($this, fn () => $this->cookies);
        }

        // the check for $this->session avoids malicious users trying to fake a session cookie with proper name
        // counting cookies first avoids creating the session when the request has no cookie at all
        return $this->hasSession() && $this->cookies->count() && $this->cookies->has($this->getSession()->getName());
    }

    private function readSessionPresenceScoped(bool $skipIfUninitialized): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $present = sessionPresent($this, $skipIfUninitialized);

            return $present ?? symfony_rust_request_has_session($skipIfUninitialized, [
                'read' => fn () => $this->session,
                'instance' => static fn ($session) => $session instanceof SessionInterface,
            ]);
        }

        return null !== $this->session && (!$skipIfUninitialized || $this->session instanceof SessionInterface);
    }

    public function setSession(SessionInterface $session): void
    {
        $this->session = $session;
    }

    /**
     * @internal
     *
     * @param callable(): SessionInterface $factory
     */
    public function setSessionFactory(callable $factory): void
    {
        $this->session = $factory(...);
    }

    private function readClientIpsScoped(): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_request_client_ips([
                'remote' => fn () => $this->server->get('REMOTE_ADDR'),
                'trusted' => $this->isFromTrustedProxy(...),
                'values' => fn ($ip) => $this->getTrustedValues(self::HEADER_X_FORWARDED_FOR, $ip),
            ]);
        }

        $ip = $this->server->get('REMOTE_ADDR');

        if (!$this->isFromTrustedProxy()) {
            return [$ip];
        }

        return $this->getTrustedValues(self::HEADER_X_FORWARDED_FOR, $ip) ?: [$ip];
    }

    /**
     * Returns the client IP address.
     *
     * This method can read the client IP address from the "X-Forwarded-For" header
     * when trusted proxies were set via "setTrustedProxies()". The "X-Forwarded-For"
     * header value is a comma+space separated list of IP addresses, the left-most
     * being the original client, and each successive proxy that passed the request
     * adding the IP address where it received the request from.
     *
     * @see getClientIps()
     * @see https://wikipedia.org/wiki/X-Forwarded-For
     */
    public function getClientIp(): ?string
    {
        if (\defined('SYMFONY_RUST_ABI_1') && $this !== $ip = readNetwork($this, 'client')) {
            return $ip;
        }

        return $this->getClientIps()[0];
    }

    /**
     * Returns current script name.
     */
    public function getScriptName(): string
    {
        return $this->server->get('SCRIPT_NAME', $this->server->get('ORIG_SCRIPT_NAME', ''));
    }

    private function readPathInfoScoped(): mixed
    {
        return $this->pathInfo ??= $this->preparePathInfo();
    }

    private function readBasePathScoped(): mixed
    {
        return $this->basePath ??= $this->prepareBasePath();
    }

    /**
     * Returns the root URL from which this request is executed.
     *
     * The base URL never ends with a /.
     *
     * This is similar to getBasePath(), except that it also includes the
     * script filename (e.g. index.php) if one exists.
     *
     * @return string The raw URL (i.e. not urldecoded)
     */
    public function getBaseUrl(): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (false === readNetwork($this, 'trusted')) {
                return $this->getBaseUrlReal();
            }

            return symfony_rust_request_base_url([
                'trusted' => $this->isFromTrustedProxy(...),
                'prefix' => fn () => $this->getTrustedValues(self::HEADER_X_FORWARDED_PREFIX),
                'valid' => static fn (string $prefix) => preg_match('#^/(?!/)[^\s\\\\?\#]*+$#D', $prefix),
                'real' => $this->getBaseUrlReal(...),
            ]);
        }

        $trustedPrefix = '';

        // the proxy prefix must be prepended to any prefix being needed at the webserver level
        if ($this->isFromTrustedProxy() && $trustedPrefixValues = $this->getTrustedValues(self::HEADER_X_FORWARDED_PREFIX)) {
            $trustedPrefix = rtrim($trustedPrefixValues[0], '/');

            // a prefix that isn't a path could change the host of the URLs built with the base URL
            if ('' !== $trustedPrefix && !preg_match('#^/(?!/)[^\s\\\\?\#]*+$#D', $trustedPrefix)) {
                $trustedPrefix = '';
            }
        }

        return $trustedPrefix.$this->getBaseUrlReal();
    }

    /**
     * Returns the real base URL received by the webserver from which this request is executed.
     * The URL does not include trusted reverse proxy prefix.
     *
     * @return string The raw URL (i.e. not urldecoded)
     */
    private function getBaseUrlReal(): string
    {
        return $this->baseUrl ??= $this->prepareBaseUrl();
    }

    /**
     * Gets the request's scheme.
     */
    public function getScheme(): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if ($this !== $scheme = readNetwork($this, 'scheme')) {
                return $scheme;
            }

            return symfony_rust_request_scheme($this);
        }

        return $this->isSecure() ? 'https' : 'http';
    }

    /**
     * Returns the port on which the request is made.
     *
     * This method can read the client port from the "X-Forwarded-Port" header
     * when trusted proxies were set via "setTrustedProxies()".
     *
     * The "X-Forwarded-Port" header must contain the client port.
     *
     * @return int|string|null Can be a string if fetched from the server bag
     */
    public function getPort(): int|string|null
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if ($this !== $port = readNetwork($this, 'port')) {
                return $port;
            }

            return symfony_rust_request_port([
                'trusted' => $this->isFromTrustedProxy(...),
                'port' => fn () => $this->getTrustedValues(self::HEADER_X_FORWARDED_PORT),
                'forwarded_host' => fn () => $this->getTrustedValues(self::HEADER_X_FORWARDED_HOST),
                'host' => fn () => $this->headers->get('HOST'),
                'server' => fn () => $this->server->get('SERVER_PORT'),
                'scheme' => $this->getScheme(...),
                'integer' => static fn ($port) => (int) $port,
            ]);
        }

        if ($this->isFromTrustedProxy() && $host = $this->getTrustedValues(self::HEADER_X_FORWARDED_PORT)) {
            $host = $host[0];
        } elseif ($this->isFromTrustedProxy() && $host = $this->getTrustedValues(self::HEADER_X_FORWARDED_HOST)) {
            $host = $host[0];
        } elseif (!$host = $this->headers->get('HOST')) {
            return $this->server->get('SERVER_PORT');
        }

        if ('[' === $host[0]) {
            $pos = strpos($host, ':', strrpos($host, ']'));
        } else {
            $pos = strrpos($host, ':');
        }

        if (false !== $pos && $port = substr($host, $pos + 1)) {
            return (int) $port;
        }

        return 'https' === $this->getScheme() ? 443 : 80;
    }

    /**
     * Returns the user.
     */
    public function getUser(): ?string
    {
        return $this->headers->get('PHP_AUTH_USER');
    }

    /**
     * Returns the password.
     */
    public function getPassword(): ?string
    {
        return $this->headers->get('PHP_AUTH_PW');
    }

    /**
     * Gets the user info.
     *
     * @return string|null A user name if any and, optionally, scheme-specific information about how to gain authorization to access the server
     */
    public function getUserInfo(): ?string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_request_user_info($this);
        }

        $userinfo = $this->getUser();

        $pass = $this->getPassword();
        if ('' != $pass) {
            $userinfo .= ":$pass";
        }

        return $userinfo;
    }

    /**
     * Returns the HTTP host being requested.
     *
     * The port name will be appended to the host if it's non-standard.
     */
    public function getHttpHost(): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if ($this !== $host = readNetwork($this, 'httpHost')) {
                return $host;
            }

            return symfony_rust_request_http_host($this, static fn ($expected, $actual) => $expected == $actual);
        }

        $scheme = $this->getScheme();
        $port = $this->getPort();

        if (('http' === $scheme && 80 == $port) || ('https' === $scheme && 443 == $port)) {
            return $this->getHost();
        }

        return $this->getHost().':'.$port;
    }

    private function readRequestUriScoped(): mixed
    {
        return $this->requestUri ??= $this->prepareRequestUri();
    }

    /**
     * Gets the scheme and HTTP host.
     *
     * If the URL was called with basic authentication, the user
     * and the password are not added to the generated string.
     */
    public function getSchemeAndHttpHost(): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if ($this !== $authority = readNetwork($this, 'origin')) {
                return $authority;
            }

            return symfony_rust_request_assemble_uri($this, 'authority', null);
        }

        return $this->getScheme().'://'.$this->getHttpHost();
    }

    /**
     * Generates a normalized URI (URL) for the Request.
     *
     * @see getQueryString()
     */
    public function getUri(): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_request_assemble_uri($this, 'full', null);
        }

        if (null !== $qs = $this->getQueryString()) {
            $qs = '?'.$qs;
        }

        return $this->getSchemeAndHttpHost().$this->getBaseUrl().$this->getPathInfo().$qs;
    }

    /**
     * Generates a normalized URI for the given path.
     *
     * @param string $path A path to use instead of the current one
     */
    public function getUriForPath(string $path): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_request_assemble_uri($this, 'path', $path);
        }

        return $this->getSchemeAndHttpHost().$this->getBaseUrl().$path;
    }

    /**
     * Returns the path as relative reference from the current Request path.
     *
     * Only the URIs path component (no schema, host etc.) is relevant and must be given.
     * Both paths must be absolute and not contain relative parts.
     * Relative URLs from one resource to another are useful when generating self-contained downloadable document archives.
     * Furthermore, they can be used to reduce the link size in documents.
     *
     * Example target paths, given a base path of "/a/b/c/d":
     * - "/a/b/c/d"     -> ""
     * - "/a/b/c/"      -> "./"
     * - "/a/b/"        -> "../"
     * - "/a/b/c/other" -> "other"
     * - "/a/x/y"       -> "../../x/y"
     */
    public function getRelativeUriForPath(string $path): string
    {
        // be sure that we are dealing with an absolute path
        if (!isset($path[0]) || '/' !== $path[0]) {
            return $path;
        }

        if (\defined('SYMFONY_RUST_ABI_1')) {
            return readPath($this, 'relative', $path) ?? symfony_rust_request_relative_uri($this, $path);
        }

        if ($path === $basePath = $this->getPathInfo()) {
            return '';
        }

        $sourceDirs = explode('/', isset($basePath[0]) && '/' === $basePath[0] ? substr($basePath, 1) : $basePath);
        $targetDirs = explode('/', substr($path, 1));
        array_pop($sourceDirs);
        $targetFile = array_pop($targetDirs);

        foreach ($sourceDirs as $i => $dir) {
            if (isset($targetDirs[$i]) && $dir === $targetDirs[$i]) {
                unset($sourceDirs[$i], $targetDirs[$i]);
            } else {
                break;
            }
        }

        $targetDirs[] = $targetFile;
        $path = str_repeat('../', \count($sourceDirs)).implode('/', $targetDirs);

        // A reference to the same base directory or an empty subdirectory must be prefixed with "./".
        // This also applies to a segment with a colon character (e.g., "file:colon") that cannot be used
        // as the first segment of a relative-path reference, as it would be mistaken for a scheme name
        // (see https://tools.ietf.org/html/rfc3986#section-4.2).
        // A leading backslash, space or control character needs the prefix too,
        // since browsers read a backslash as a slash and ignore leading spaces and control characters.
        return !isset($path[0]) || '/' === $path[0] || '\\' === $path[0] || \ord($path[0]) <= 0x20
            || false !== ($colonPos = strpos($path, ':')) && ($colonPos < ($slashPos = strpos($path, '/')) || false === $slashPos)
            ? "./$path" : $path;
    }

    /**
     * Generates the normalized query string for the Request.
     *
     * It builds a normalized query string, where keys/value pairs are alphabetized
     * and have consistent escaping.
     */
    public function getQueryString(): ?string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (false !== $value = normalizeQuery($this, true)) {
                return $value;
            }

            return symfony_rust_request_query(fn () => static::normalizeQueryString($this->server->get('QUERY_STRING')));
        }

        $qs = static::normalizeQueryString($this->server->get('QUERY_STRING'));

        return '' === $qs ? null : $qs;
    }

    /**
     * Checks whether the request is secure or not.
     *
     * This method can read the client protocol from the "X-Forwarded-Proto" header
     * when trusted proxies were set via "setTrustedProxies()".
     *
     * The "X-Forwarded-Proto" header must contain the protocol: "https" or "http".
     */
    public function isSecure(): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if ($this !== $secure = readNetwork($this, 'secure')) {
                return $secure;
            }

            return symfony_rust_request_secure([
                'trusted' => $this->isFromTrustedProxy(...),
                'proto' => fn () => $this->getTrustedValues(self::HEADER_X_FORWARDED_PROTO),
                'https' => fn () => $this->server->get('HTTPS'),
            ]);
        }

        if ($this->isFromTrustedProxy() && $proto = $this->getTrustedValues(self::HEADER_X_FORWARDED_PROTO)) {
            return \in_array(strtolower($proto[0]), ['https', 'on', 'ssl', '1'], true);
        }

        $https = $this->server->get('HTTPS');

        return $https && (!\is_string($https) || 'off' !== strtolower($https));
    }

    /**
     * Returns the host name.
     *
     * This method can read the client host name from the "X-Forwarded-Host" header
     * when trusted proxies were set via "setTrustedProxies()".
     *
     * The "X-Forwarded-Host" header must contain the client host name.
     *
     * @throws SuspiciousOperationException when the host name is invalid or not trusted
     */
    public function getHost(): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if ($this !== $name = readNetwork($this, 'host')) {
                return $name;
            }

            return symfony_rust_request_host([
                'trusted' => $this->isFromTrustedProxy(...),
                'forwarded' => fn () => $this->getTrustedValues(self::HEADER_X_FORWARDED_HOST),
                'host' => fn () => $this->headers->get('HOST'),
                'name' => fn () => $this->server->get('SERVER_NAME'),
                'address' => fn () => $this->server->get('SERVER_ADDR', ''),
                'validate' => self::isHostValid(...),
                'valid' => fn () => $this->isHostValid,
                'invalidate' => function (): void { $this->isHostValid = false; },
                'invalid' => static fn (string $host) => throw new SuspiciousOperationException(\sprintf('Invalid Host "%s".', $host)),
                'literals' => static fn () => self::$trustedHostsLiterals,
                'regexps' => static fn () => self::$trustedHostsRegexps,
                'deprecated' => self::hasDeprecatedTrustedHosts(...),
                'deprecate' => static fn () => trigger_deprecation('symfony/http-foundation', '8.2', 'Populating the "%s::$trustedHosts" property is deprecated; it has no effect anymore.', self::class),
                'literal' => static fn (string $host) => isset(self::$trustedHostsLiterals[$host]),
                'untrusted' => static fn (string $host) => throw new SuspiciousOperationException(\sprintf('Untrusted Host "%s".', $host)),
            ]);
        }

        if ($this->isFromTrustedProxy() && $host = $this->getTrustedValues(self::HEADER_X_FORWARDED_HOST)) {
            $host = $host[0];
        } else {
            $host = $this->headers->get('HOST') ?: $this->server->get('SERVER_NAME') ?: $this->server->get('SERVER_ADDR', '');
        }

        // trim and remove port number from host
        // host is lowercase as per RFC 952/2181
        $host = strtolower(preg_replace('/:\d+$/', '', trim($host)));

        // the host can come from the user (HTTP_HOST and depending on the configuration, SERVER_NAME too can come from the user)
        if ($host && !self::isHostValid($host)) {
            if (!$this->isHostValid) {
                return '';
            }
            $this->isHostValid = false;

            throw new SuspiciousOperationException(\sprintf('Invalid Host "%s".', $host));
        }

        if (self::$trustedHostsLiterals || self::$trustedHostsRegexps) {
            // to avoid host header injection attacks, you should provide a list of trusted host patterns

            if (self::hasDeprecatedTrustedHosts()) {
                trigger_deprecation('symfony/http-foundation', '8.2', 'Populating the "%s::$trustedHosts" property is deprecated; it has no effect anymore.', self::class);
            }

            if (isset(self::$trustedHostsLiterals[$host])) {
                return $host;
            }

            foreach (self::$trustedHostsRegexps as $regexp) {
                if (preg_match($regexp, $host)) {
                    return $host;
                }
            }

            if (!$this->isHostValid) {
                return '';
            }
            $this->isHostValid = false;

            throw new SuspiciousOperationException(\sprintf('Untrusted Host "%s".', $host));
        }

        return $host;
    }

    private static function hasDeprecatedTrustedHosts(): bool
    {
        return (bool) self::$trustedHosts;
    }

    /**
     * Sets the request method.
     */
    public function setMethod(string $method): void
    {
        $this->method = null;
        $this->server->set('REQUEST_METHOD', $method);
    }

    private function readMethodScoped(): mixed
    {
        if (null !== $this->method) {
            return $this->method;
        }

        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (null !== $method = readHttpMethod($this, false)) {
                return $method;
            }

            if (!\function_exists(__NAMESPACE__.'\strtoupper') && !\function_exists(__NAMESPACE__.'\strspn')) {
                return symfony_rust_request_method([
                    'uncached' => true,
                    'read' => fn () => $this->method,
                    'write' => fn (string $value) => $this->method = $value,
                    'real' => fn () => $this->server->get('REQUEST_METHOD', 'GET'),
                    'allowed' => static fn () => self::$allowedHttpMethodOverride,
                    'enabled' => static fn () => self::$httpMethodParameterOverride,
                    'header' => fn () => $this->headers->get('X-HTTP-METHOD-OVERRIDE'),
                    'parameter' => fn () => $this->request->get('_method', $this->query->get('_method', 'POST')),
                    'invalid' => static fn () => throw new SuspiciousOperationException('Invalid HTTP method override.'),
                ]);
            }
        }

        $this->method = strtoupper($this->server->get('REQUEST_METHOD', 'GET'));

        if ('POST' !== $this->method || !(self::$allowedHttpMethodOverride ?? true)) {
            return $this->method;
        }

        $method = $this->headers->get('X-HTTP-METHOD-OVERRIDE');

        if (!$method && self::$httpMethodParameterOverride) {
            $method = $this->request->get('_method', $this->query->get('_method', 'POST'));
        }

        if (!\is_string($method)) {
            return $this->method;
        }

        $method = strtoupper($method);

        if (\in_array($method, ['GET', 'HEAD', 'CONNECT', 'TRACE'], true)) {
            return $this->method;
        }

        if (self::$allowedHttpMethodOverride && !\in_array($method, self::$allowedHttpMethodOverride, true)) {
            return $this->method;
        }

        if (\strlen($method) !== strspn($method, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ')) {
            throw new SuspiciousOperationException('Invalid HTTP method override.');
        }

        return $this->method = $method;
    }

    private function readRealMethodScoped(): mixed
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (null !== $method = readHttpMethod($this, true)) {
                return $method;
            }

            if (!\function_exists(__NAMESPACE__.'\strtoupper')) {
                return symfony_rust_request_real_method(fn () => $this->server->get('REQUEST_METHOD', 'GET'));
            }
        }

        return strtoupper($this->server->get('REQUEST_METHOD', 'GET'));
    }

    /**
     * Gets the mime type associated with the format.
     */
    public function getMimeType(string $format): ?string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (false !== $value = readMimeType(static::$formats, $format)) {
                return $value;
            }

            return symfony_rust_request_mime(false, [
                'uninitialized' => static fn () => null === static::$formats,
                'initialize' => static::initializeFormats(...),
                'isset' => static fn () => isset(static::$formats[$format]),
                'first' => static fn () => static::$formats[$format][0],
            ]);
        }

        if (null === static::$formats) {
            static::initializeFormats();
        }

        return isset(static::$formats[$format]) ? static::$formats[$format][0] : null;
    }

    /**
     * Gets the mime types associated with the format.
     *
     * @return string[]
     */
    public static function getMimeTypes(string $format): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (\function_exists('symfony_rust_mime_list') && false !== $value = readMimeList()) {
                return $value;
            }

            if (false !== $value = readMimeTypes(static::$formats, $format)) {
                return $value;
            }

            return symfony_rust_request_mime(true, [
                'uninitialized' => static fn () => null === static::$formats,
                'initialize' => static::initializeFormats(...),
                'all' => static fn () => static::$formats[$format] ?? [],
            ]);
        }

        if (null === static::$formats) {
            static::initializeFormats();
        }

        return static::$formats[$format] ?? [];
    }

    /**
     * Gets the format associated with the mime type.
     *
     *  Resolution order:
     *   1) Exact match on the full MIME type (e.g. "application/json").
     *   2) Match on the canonical MIME type (i.e. before the first ";" parameter).
     *   3) If the type is "application/*+suffix", use the structured syntax suffix
     *      mapping (e.g. "application/foo+json" → "json"), when available.
     *   4) If $subtypeFallback is true and no match was found:
     *      - return the MIME subtype (without "x-" prefix), provided it does not
     *        contain a "+" (e.g. "application/x-yaml" → "yaml", "text/csv" → "csv").
     *
     * @param string|null $mimeType        The mime type to check
     * @param bool        $subtypeFallback Whether to fall back to the subtype if no exact match is found
     */
    public function getFormat(?string $mimeType, bool $subtypeFallback = false): ?string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (null === static::$formats && self::class === static::class) {
                self::initializeFormats();
            }
            $resolved = $subtypeFallback
                ? readFormatWithSubtype(static::$formats, $mimeType, self::STRUCTURED_SUFFIX_FORMATS)
                : readFormat(static::$formats, $mimeType, self::STRUCTURED_SUFFIX_FORMATS);
            if (false !== $resolved) {
                return $resolved;
            }

            return symfony_rust_request_format($mimeType, $subtypeFallback, [
                'uninitialized' => static fn () => null === static::$formats,
                'initialize' => static::initializeFormats(...),
                'formats' => static fn () => static::$formats,
                'iterate' => static function ($values) {
                    foreach ($values as $key => $value) {
                        yield $key => $value;
                    }
                },
                'suffix' => self::getStructuredSuffixFormat(...),
            ]);
        }

        $canonicalMimeType = null;
        if ($mimeType && false !== $pos = strpos($mimeType, ';')) {
            $canonicalMimeType = trim(substr($mimeType, 0, $pos));
        }

        if (null === static::$formats) {
            static::initializeFormats();
        }

        $exactFormat = null;
        $canonicalFormat = null;

        foreach (static::$formats as $format => $mimeTypes) {
            if (\in_array($mimeType, $mimeTypes, true)) {
                $exactFormat = $format;
            }
            if (null !== $canonicalMimeType && \in_array($canonicalMimeType, $mimeTypes, true)) {
                $canonicalFormat = $format;
            }
        }

        if ($format = $exactFormat ?? $canonicalFormat) {
            return $format;
        }

        if (!$canonicalMimeType ??= $mimeType) {
            return null;
        }

        if (null !== $suffixFormat = self::getStructuredSuffixFormat($canonicalMimeType)) {
            return $suffixFormat;
        }

        if ($subtypeFallback && str_contains($canonicalMimeType, '/')) {
            [, $subtype] = explode('/', $canonicalMimeType, 2);
            if (str_starts_with($subtype, 'x-')) {
                $subtype = substr($subtype, 2);
            }
            if (!str_contains($subtype, '+')) {
                return $subtype;
            }
        }

        return null;
    }

    // Each bit denotes calls already bound to global functions while
    // resolving a previous suffix. Untaken branches still bind in PHP.
    private static function readStructuredSuffixScoped(string $mimeType, int $bound = 0): ?string
    {
        $pos = $bound & 1 ? positionOf($mimeType, ';') : strpos($mimeType, ';');
        if (false !== $pos) {
            $mimeType = $bound & 2 ? trimString(sliceString($mimeType, 0, $pos)) : trim(substr($mimeType, 0, $pos));
        }

        if (!($bound & 1 ? startsWith($mimeType, 'application/') : str_starts_with($mimeType, 'application/'))) {
            return null;
        }
        $suffix = $bound & 4 ? fromLastOccurrence($mimeType, '+') : strrchr($mimeType, '+');
        if (false === $suffix) {
            return null;
        }

        return self::STRUCTURED_SUFFIX_FORMATS[$bound & 8 ? sliceString($suffix, 1) : substr($suffix, 1)] ?? null;
    }

    /**
     * Associates a format with mime types.
     *
     * @param string|string[] $mimeTypes The associated mime types (the preferred one must be the first as it will be used as the content type)
     */
    public function setFormat(string $format, string|array $mimeTypes): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (null === self::$formats && self::class === static::class) {
                self::initializeFormats();
            }
            if (\function_exists('symfony_rust_mime_write') && writeMimeTypes()) {
                return;
            }
            if (self::class === static::class && \function_exists('symfony_rust_mime_row')) {
                self::$formats[$format] = formatMimeTypes($mimeTypes);

                return;
            }

            symfony_rust_request_set_format([
                'uninitialized' => static fn () => null === static::$formats,
                'initialize' => static::initializeFormats(...),
                'write' => static function () use ($format, $mimeTypes): void { static::$formats[$format] = (array) $mimeTypes; },
            ]);

            return;
        }

        if (null === static::$formats) {
            static::initializeFormats();
        }

        static::$formats[$format] = (array) $mimeTypes;
    }

    private function readRequestFormatScoped(?string $default = 'html'): ?string
    {
        $this->format ??= \defined('SYMFONY_RUST_ABI_1') && false !== ($format = readRouteFormat($this))
            ? $format
            : $this->attributes->get('_format');

        return $this->format ?? $default;
    }

    /**
     * Sets the request format.
     */
    public function setRequestFormat(?string $format): void
    {
        $this->format = $format;
    }

    /**
     * Gets the usual name of the format associated with the request's media type (provided in the Content-Type header).
     *
     * @see Request::$formats
     */
    public function getContentTypeFormat(): ?string
    {
        return $this->getFormat($this->headers->get('CONTENT_TYPE', ''));
    }

    private function writeDefaultLocaleScoped(string $locale): void
    {
        if (!\defined('SYMFONY_RUST_ABI_1')) {
            $this->defaultLocale = $locale;

            if (null === $this->locale) {
                $this->setPhpDefaultLocale($locale);
            }

            return;
        }

        symfony_rust_request_default_locale([
            'write' => function () use ($locale): void { $this->defaultLocale = $locale; },
            'read' => fn () => $this->locale,
            'apply' => fn () => $this->setPhpDefaultLocale($locale),
        ]);
    }

    /**
     * Get the default locale.
     */
    public function getDefaultLocale(): string
    {
        return $this->defaultLocale;
    }

    private function writeLocaleScoped(string $locale): void
    {
        $this->setPhpDefaultLocale($this->locale = $locale);
    }

    /**
     * Get the locale.
     */
    public function getLocale(): string
    {
        return $this->locale ?? $this->defaultLocale;
    }

    private function checkMethodScoped(string $method): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (null !== $match = testHttpMethod($this, 'exact', $method)) {
                return $match;
            }

            if (!\function_exists(__NAMESPACE__.'\strtoupper')) {
                return symfony_rust_request_method_matches($this, 'exact', $method);
            }
        }

        return $this->getMethod() === strtoupper($method);
    }

    private function checkMethodSafeScoped(): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return testHttpMethod($this, 'safe', null) ?? symfony_rust_request_method_matches($this, 'safe', null);
        }

        return \in_array($this->getMethod(), ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'QUERY'], true);
    }

    private function checkMethodIdempotentScoped(): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return testHttpMethod($this, 'idempotent', null) ?? symfony_rust_request_method_matches($this, 'idempotent', null);
        }

        return \in_array($this->getMethod(), ['HEAD', 'GET', 'PUT', 'DELETE', 'TRACE', 'OPTIONS', 'PURGE', 'QUERY'], true);
    }

    private function checkMethodCacheableScoped(): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return testHttpMethod($this, 'cacheable', null) ?? symfony_rust_request_method_matches($this, 'cacheable', null);
        }

        return \in_array($this->getMethod(), ['GET', 'HEAD', 'QUERY'], true);
    }

    /**
     * Returns the protocol version.
     *
     * If the application is behind a proxy, the protocol version used in the
     * requests between the client and the proxy and between the proxy and the
     * server might be different. This returns the former (from the "Via" header)
     * if the proxy is trusted (see "setTrustedProxies()"), otherwise it returns
     * the latter (from the "SERVER_PROTOCOL" server parameter).
     */
    public function getProtocolVersion(): ?string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if ($this !== $protocol = readNetwork($this, 'protocol')) {
                return $protocol;
            }

            return symfony_rust_request_protocol([
                'trusted' => $this->isFromTrustedProxy(...),
                'via' => function () {
                    preg_match('~^(HTTP/)?([1-9]\.[0-9])\b~', $this->headers->get('Via') ?? '', $matches);

                    return $matches;
                },
                'server' => fn () => $this->server->get('SERVER_PROTOCOL'),
            ]);
        }

        if ($this->isFromTrustedProxy()) {
            preg_match('~^(HTTP/)?([1-9]\.[0-9])\b~', $this->headers->get('Via') ?? '', $matches);

            if ($matches) {
                return 'HTTP/'.$matches[2];
            }
        }

        return $this->server->get('SERVER_PROTOCOL');
    }

    private function readInputContent(): mixed
    {
        $this->content = file_get_contents('php://input');

        return $this->content;
    }

    private function readContentScoped(bool $asResource): mixed
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_request_content($asResource, [
                'read' => fn () => $this->content,
                'rewind' => fn () => rewind($this->content),
                'write' => fn ($resource) => fwrite($resource, $this->content),
                'stream' => fn () => stream_get_contents($this->content),
                'uncache' => fn () => $this->content = false,
                'cache' => fn () => $this->content = file_get_contents('php://input'),
            ]);
        }

        if ($asResource) {
            if (\is_resource($this->content)) {
                rewind($this->content);

                return $this->content;
            }

            // Content passed in parameter (test)
            if (\is_string($this->content)) {
                $resource = fopen('php://temp', 'r+');
                fwrite($resource, $this->content);
                rewind($resource);

                return $resource;
            }

            $this->content = false;

            return fopen('php://input', 'r');
        }

        if (\is_resource($this->content)) {
            rewind($this->content);

            return stream_get_contents($this->content);
        }

        if (null === $this->content || false === $this->content) {
            $this->content = file_get_contents('php://input');
        }

        return $this->content;
    }

    /**
     * Gets the decoded form or json request body.
     *
     * @throws JsonException When the body cannot be decoded to an array
     */
    public function getPayload(): InputBag
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            try {
                $decoded = decodeBody($this, true);
            } catch (\JsonException $e) {
                throw new JsonException('Could not decode request body.', $e->getCode(), $e);
            }

            if (true === $decoded) {
                return clone $this->request;
            }
            if (\is_array($decoded)) {
                return new InputBag($decoded);
            }
            if (false === $decoded) {
                return new InputBag([]);
            }
            if (null !== $decoded) {
                throw new JsonException(\sprintf('JSON content was expected to decode to an array, "%s" returned.', $decoded));
            }

            $content = null;

            try {
                return symfony_rust_request_payload(true, [
                    'form' => fn () => $this->request,
                    'clone' => fn () => clone $this->request,
                    'read' => function () use (&$content) { return $content = $this->getContent(); },
                    'empty' => static fn () => new InputBag([]),
                    'decode' => static function (bool $builtin) use (&$content): void {
                        try {
                            $content = $builtin
                                ? decodeJson($content, true, 512, \JSON_BIGINT_AS_STRING | \JSON_THROW_ON_ERROR)
                                : json_decode($content, true, 512, \JSON_BIGINT_AS_STRING | \JSON_THROW_ON_ERROR);
                        } catch (\JsonException $e) {
                            throw new JsonException('Could not decode request body.', $e->getCode(), $e);
                        }
                    },
                    'value' => static function () use (&$content) { return $content; },
                    'invalid' => static fn ($value, bool $builtin = false) => throw new JsonException(\sprintf('JSON content was expected to decode to an array, "%s" returned.', $builtin ? debugType($value) : get_debug_type($value))),
                    'bag' => static fn (array $values) => new InputBag($values),
                ]);
            } finally {
                $content = null;
            }
        }

        if ($this->request->count()) {
            return clone $this->request;
        }

        if ('' === $content = $this->getContent()) {
            return new InputBag([]);
        }

        try {
            $content = json_decode($content, true, 512, \JSON_BIGINT_AS_STRING | \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new JsonException('Could not decode request body.', $e->getCode(), $e);
        }

        if (!\is_array($content)) {
            throw new JsonException(\sprintf('JSON content was expected to decode to an array, "%s" returned.', get_debug_type($content)));
        }

        return new InputBag($content);
    }

    /**
     * Gets the request body decoded as array, typically from a JSON payload.
     *
     * @see getPayload() for portability between content types
     *
     * @throws JsonException When the body cannot be decoded to an array
     */
    public function toArray(): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            try {
                $decoded = decodeBody($this, false);
            } catch (\JsonException $e) {
                throw new JsonException('Could not decode request body.', $e->getCode(), $e);
            }

            if (\is_array($decoded)) {
                return $decoded;
            }
            if (false === $decoded) {
                throw new JsonException('Request body is empty.');
            }
            if (null !== $decoded) {
                throw new JsonException(\sprintf('JSON content was expected to decode to an array, "%s" returned.', $decoded));
            }

            $content = null;

            try {
                return symfony_rust_request_payload(false, [
                    'read' => function () use (&$content) { return $content = $this->getContent(); },
                    'empty' => static fn () => throw new JsonException('Request body is empty.'),
                    'decode' => static function (bool $builtin) use (&$content): void {
                        try {
                            $content = $builtin
                                ? decodeJson($content, true, 512, \JSON_BIGINT_AS_STRING | \JSON_THROW_ON_ERROR)
                                : json_decode($content, true, 512, \JSON_BIGINT_AS_STRING | \JSON_THROW_ON_ERROR);
                        } catch (\JsonException $e) {
                            throw new JsonException('Could not decode request body.', $e->getCode(), $e);
                        }
                    },
                    'value' => static function () use (&$content) { return $content; },
                    'invalid' => static fn ($value, bool $builtin = false) => throw new JsonException(\sprintf('JSON content was expected to decode to an array, "%s" returned.', $builtin ? debugType($value) : get_debug_type($value))),
                ]);
            } finally {
                $content = null;
            }
        }

        if ('' === $content = $this->getContent()) {
            throw new JsonException('Request body is empty.');
        }

        try {
            $content = json_decode($content, true, 512, \JSON_BIGINT_AS_STRING | \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new JsonException('Could not decode request body.', $e->getCode(), $e);
        }

        if (!\is_array($content)) {
            throw new JsonException(\sprintf('JSON content was expected to decode to an array, "%s" returned.', get_debug_type($content)));
        }

        return $content;
    }

    /**
     * @return list<string>
     */
    public function getETags(): array
    {
        static $native;
        if ($native ??= \defined('SYMFONY_RUST_ABI_1') && \function_exists('symfony_rust_request_etags')
            && \function_exists('symfony_rust_etag_split_builtin') && builtinETagSplit()
        ) {
            if (null !== $tags = readETags($this)) {
                return $tags;
            }

            // Preserve the return type error and PCRE error state on a failed split.
            $tags = splitTags('/\s*,\s*/', $this->headers->get('If-None-Match', ''), -1, \PREG_SPLIT_NO_EMPTY);
            if (false === $tags) {
                throw new \TypeError(__METHOD__.'(): Return value must be of type array, false returned');
            }

            return $tags;
        }

        return preg_split('/\s*,\s*/', $this->headers->get('If-None-Match', ''), -1, \PREG_SPLIT_NO_EMPTY);
    }

    public function isNoCache(): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (null !== $noCache = readPreference($this, 'no-cache')) {
                return $noCache;
            }

            return symfony_rust_request_no_cache([
                'directive' => fn () => $this->headers->hasCacheControlDirective('no-cache'),
                'pragma' => fn () => 'no-cache' == $this->headers->get('Pragma'),
            ]);
        }

        return $this->headers->hasCacheControlDirective('no-cache') || 'no-cache' == $this->headers->get('Pragma');
    }

    private function readPreferredFormatScoped(?string $default = 'html'): ?string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_request_preferred_format($this, $default, [
                'isset' => fn () => isset($this->preferredFormat),
                'read' => fn () => $this->preferredFormat ?? null,
                'write' => fn ($format) => $this->preferredFormat = $format,
            ]);
        }

        if (!isset($this->preferredFormat) && null !== $preferredFormat = $this->getRequestFormat(null)) {
            $this->preferredFormat = $preferredFormat;
        }

        if ($this->preferredFormat ?? null) {
            return $this->preferredFormat;
        }

        foreach ($this->getAcceptableContentTypes() as $mimeType) {
            if ($this->preferredFormat = $this->getFormat($mimeType)) {
                return $this->preferredFormat;
            }
        }

        return $default;
    }

    /**
     * Returns the preferred language.
     *
     * @param string[] $locales An array of ordered available locales
     */
    public function getPreferredLanguage(?array $locales = null): ?string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (false !== $language = readLanguage($this, $locales)) {
                return $language;
            }

            try {
                return symfony_rust_request_preferred_language($this, [
                    'available' => static function () use (&$locales) { return (bool) $locales; },
                    'map' => function () use (&$locales): void { $locales = array_map($this->formatLocale(...), $locales); },
                    'first' => static function () use (&$locales) { return $locales[0]; },
                    'locales' => static function () use (&$locales) { return $locales; },
                    'combinations' => function (array $languages) {
                        /** @var list<string[]> $combinations */
                        $combinations = array_map($this->getLanguageCombinations(...), $languages);

                        return array_merge(...$combinations);
                    },
                ]);
            } finally {
                $locales = null;
            }
        }

        $preferredLanguages = $this->getLanguages();

        if (!$locales) {
            return $preferredLanguages[0] ?? null;
        }

        $locales = array_map($this->formatLocale(...), $locales);
        if (!$preferredLanguages) {
            return $locales[0];
        }

        $combinations = array_merge(...array_map($this->getLanguageCombinations(...), $preferredLanguages));
        foreach ($combinations as $combination) {
            foreach ($locales as $locale) {
                if ($locale === $combination || str_starts_with($locale, $combination.'_')) {
                    return $locale;
                }
            }
        }

        return $locales[0];
    }

    private function readLanguagesScoped(): mixed
    {
        if (null !== $this->languages) {
            return $this->languages;
        }

        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (false !== $languages = readLanguage($this, true)) {
                return $languages;
            }

            return symfony_rust_request_languages([
                'read' => fn () => $this->languages,
                'parse' => fn () => AcceptHeader::fromString($this->headers->get('Accept-Language'))->all(),
                'clear' => function (): void { $this->languages = []; },
                'format' => self::formatLocale(...),
                'append' => function (string $language): void { $this->languages[] = $language; },
                'unique' => function (): void { $this->languages = array_unique($this->languages); },
            ]);
        }

        $languages = AcceptHeader::fromString($this->headers->get('Accept-Language'))->all();
        $this->languages = [];
        foreach ($languages as $acceptHeaderItem) {
            $lang = $acceptHeaderItem->getValue();
            $this->languages[] = self::formatLocale($lang);
        }
        $this->languages = array_unique($this->languages);

        return $this->languages;
    }

    /**
     * Strips the locale to only keep the canonicalized language value.
     *
     * Depending on the $locale value, this method can return values like :
     * - language_Script_REGION: "fr_Latn_FR", "zh_Hans_TW"
     * - language_Script: "fr_Latn", "zh_Hans"
     * - language_REGION: "fr_FR", "zh_TW"
     * - language: "fr", "zh"
     *
     * Invalid locale values are returned as is.
     *
     * @see https://wikipedia.org/wiki/IETF_language_tag
     * @see https://datatracker.ietf.org/doc/html/rfc5646
     */
    private static function formatLocale(string $locale): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_request_locale($locale, self::getLanguageComponents(...), false);
        }

        [$language, $script, $region] = self::getLanguageComponents($locale);

        return implode('_', array_filter([$language, $script, $region]));
    }

    /**
     * Returns an array of all possible combinations of the language components.
     *
     * For instance, if the locale is "fr_Latn_FR", this method will return:
     * - "fr_Latn_FR"
     * - "fr_Latn"
     * - "fr_FR"
     * - "fr"
     *
     * @return string[]
     */
    private static function getLanguageCombinations(string $locale): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_request_locale($locale, self::getLanguageComponents(...), true);
        }

        [$language, $script, $region] = self::getLanguageComponents($locale);

        return array_unique([
            implode('_', array_filter([$language, $script, $region])),
            implode('_', array_filter([$language, $script])),
            implode('_', array_filter([$language, $region])),
            $language,
        ]);
    }

    /**
     * Returns an array with the language components of the locale.
     *
     * For example:
     * - If the locale is "fr_Latn_FR", this method will return "fr", "Latn", "FR"
     * - If the locale is "fr_FR", this method will return "fr", null, "FR"
     * - If the locale is "zh_Hans", this method will return "zh", "Hans", null
     *
     * @see https://wikipedia.org/wiki/IETF_language_tag
     * @see https://datatracker.ietf.org/doc/html/rfc5646
     *
     * @return array{string, string|null, string|null}
     */
    private static function getLanguageComponents(string $locale): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_request_language_components($locale, static function (string $value): array {
                $pattern = '/^([a-zA-Z]{2,3}|i-[a-zA-Z]{5,})(?:-([a-zA-Z]{4}))?(?:-([a-zA-Z]{2}))?(?:-(.+))?$/';

                return preg_match($pattern, $value, $matches) ? $matches : [];
            });
        }

        $locale = str_replace('_', '-', strtolower($locale));
        $pattern = '/^([a-zA-Z]{2,3}|i-[a-zA-Z]{5,})(?:-([a-zA-Z]{4}))?(?:-([a-zA-Z]{2}))?(?:-(.+))?$/';
        if (!preg_match($pattern, $locale, $matches)) {
            return [$locale, null, null];
        }
        if (str_starts_with($matches[1], 'i-')) {
            // Language not listed in ISO 639 that are not variants
            // of any listed language, which can be registered with the
            // i-prefix, such as i-cherokee
            $matches[1] = substr($matches[1], 2);
        }

        return [
            $matches[1],
            isset($matches[2]) ? ucfirst(strtolower($matches[2])) : null,
            isset($matches[3]) ? strtoupper($matches[3]) : null,
        ];
    }

    // Each reader resolves array_map and array_keys independently. An earlier
    // native read may already have selected their global implementations.
    private function readCharsetsScoped(): mixed
    {
        static $standard = \defined('SYMFONY_RUST_ABI_1') && (
            (!\function_exists(__NAMESPACE__.'\\array_map') && !\function_exists(__NAMESPACE__.'\\array_keys'))
            || acceptBound('accept-charset')
        );
        if ($standard) {
            return $this->charsets ??= readAccept($this, 'accept-charset') ?? symfony_rust_request_accept_values(fn () => AcceptHeader::fromString($this->headers->get('Accept-Charset'))->all());
        }

        return $this->charsets ??= array_map('strval', array_keys(AcceptHeader::fromString($this->headers->get('Accept-Charset'))->all()));
    }

    private function readEncodingsScoped(): mixed
    {
        static $standard = \defined('SYMFONY_RUST_ABI_1') && (
            (!\function_exists(__NAMESPACE__.'\\array_map') && !\function_exists(__NAMESPACE__.'\\array_keys'))
            || acceptBound('accept-encoding')
        );
        if ($standard) {
            return $this->encodings ??= readAccept($this, 'accept-encoding') ?? symfony_rust_request_accept_values(fn () => AcceptHeader::fromString($this->headers->get('Accept-Encoding'))->all());
        }

        return $this->encodings ??= array_map('strval', array_keys(AcceptHeader::fromString($this->headers->get('Accept-Encoding'))->all()));
    }

    private function readAcceptableContentTypesScoped(): mixed
    {
        static $standard = \defined('SYMFONY_RUST_ABI_1') && (
            (!\function_exists(__NAMESPACE__.'\\array_map') && !\function_exists(__NAMESPACE__.'\\array_keys'))
            || acceptBound('accept')
        );
        if ($standard) {
            return $this->acceptableContentTypes ??= readAccept($this, 'accept') ?? symfony_rust_request_accept_values(fn () => AcceptHeader::fromString($this->headers->get('Accept'))->all());
        }

        return $this->acceptableContentTypes ??= array_map('strval', array_keys(AcceptHeader::fromString($this->headers->get('Accept'))->all()));
    }

    /**
     * Returns true if the request is an XMLHttpRequest.
     *
     * It works if your JavaScript library sets an X-Requested-With HTTP header.
     * It is known to work with common JavaScript frameworks:
     *
     * @see https://wikipedia.org/wiki/List_of_Ajax_frameworks#JavaScript
     */
    public function isXmlHttpRequest(): bool
    {
        return 'XMLHttpRequest' == $this->headers->get('X-Requested-With');
    }

    private function readSafeContentScoped(): bool
    {
        if (isset($this->isSafeContentPreferred)) {
            return $this->isSafeContentPreferred;
        }

        if (\defined('SYMFONY_RUST_ABI_1')) {
            $secure = readNetwork($this, 'secure');
            if (false === $secure) {
                return $this->isSafeContentPreferred = false;
            }
            if (true === $secure && null !== $safe = readPreference($this, 'safe')) {
                return $this->isSafeContentPreferred = $safe;
            }

            return symfony_rust_request_safe_content([
                'isset' => fn () => isset($this->isSafeContentPreferred),
                'read' => fn () => $this->isSafeContentPreferred,
                'secure' => fn () => true === $secure || $this->isSecure(),
                'safe' => fn () => AcceptHeader::fromString($this->headers->get('Prefer'))->has('safe'),
                'write' => fn (bool $safe) => $this->isSafeContentPreferred = $safe,
            ]);
        }

        if (!$this->isSecure()) {
            // see https://tools.ietf.org/html/rfc8674#section-3
            return $this->isSafeContentPreferred = false;
        }

        return $this->isSafeContentPreferred = AcceptHeader::fromString($this->headers->get('Prefer'))->has('safe');
    }

    /*
     * The following methods are derived from code of the Zend Framework (1.10dev - 2010-01-24)
     *
     * Code subject to the new BSD license (https://framework.zend.com/license).
     *
     * Copyright (c) 2005-2010 Zend Technologies USA Inc. (https://www.zend.com/)
     */

    protected function prepareRequestUri(): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (null !== $uri = readPath($this, 'uri', null)) {
                $this->server->set('REQUEST_URI', $uri);

                return $uri;
            }

            return symfony_rust_request_prepare_uri([
                'iis' => $this->isIisRewrite(...),
                'unencoded' => fn () => '' != $this->server->get('UNENCODED_URL'),
                'query' => fn () => '' != $this->server->get('QUERY_STRING'),
                'get' => fn (string $key) => $this->server->get($key),
                'has' => fn (string $key) => $this->server->has($key),
                'remove' => fn (string $key) => $this->server->remove($key),
                'concat' => static fn ($left, $right) => $left.'?'.$right,
                'publish' => fn ($uri) => $this->server->set('REQUEST_URI', $uri),
            ]);
        }

        $requestUri = '';

        if ($this->isIisRewrite() && '' != $this->server->get('UNENCODED_URL')) {
            // IIS7 with URL Rewrite: make sure we get the unencoded URL (double slash problem)
            $requestUri = $this->server->get('UNENCODED_URL');
            $this->server->remove('UNENCODED_URL');
        } elseif ($this->server->has('REQUEST_URI')) {
            $requestUri = $this->server->get('REQUEST_URI');

            if ('' !== $requestUri && '/' === $requestUri[0]) {
                // To only use path and query remove the fragment.
                if (false !== $pos = strpos($requestUri, '#')) {
                    $requestUri = substr($requestUri, 0, $pos);
                }
            } else {
                // HTTP proxy reqs setup request URI with scheme and host [and port] + the URL path,
                // only use URL path.
                $uriComponents = parse_url($requestUri);

                if (isset($uriComponents['path'])) {
                    $requestUri = $uriComponents['path'];
                } elseif (false !== $uriComponents) {
                    $requestUri = '/';
                }

                if (isset($uriComponents['query'])) {
                    $requestUri .= '?'.$uriComponents['query'];
                }
            }
        } elseif ($this->server->has('ORIG_PATH_INFO')) {
            // IIS 5.0, PHP as CGI
            $requestUri = $this->server->get('ORIG_PATH_INFO');
            if ('' != $this->server->get('QUERY_STRING')) {
                $requestUri .= '?'.$this->server->get('QUERY_STRING');
            }
            $this->server->remove('ORIG_PATH_INFO');
        }

        // normalize the request URI to ease creating sub-requests from this request
        $this->server->set('REQUEST_URI', $requestUri);

        return $requestUri;
    }

    /**
     * Prepares the base URL.
     */
    protected function prepareBaseUrl(): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (true === $base = readPath($this, 'base', null)) {
                $this->getRequestUri();
                $base = readPath($this, 'base', null);
            }
            if (\is_string($base)) {
                return $base;
            }

            return symfony_rust_request_prepare_base(\DIRECTORY_SEPARATOR, [
                'get_default' => fn (string $key) => $this->server->get($key, ''),
                'get' => fn (string $key) => $this->server->get($key),
                'uri' => $this->getRequestUri(...),
                'iis' => $this->isIisRewrite(...),
                'prefix' => $this->getUrlencodedPrefix(...),
                'unsafe' => static fn (string $uri) => preg_match('#^/[\t\n\r]*+[/\\\\]#', $uri),
            ]);
        }

        $filename = basename($this->server->get('SCRIPT_FILENAME', ''));

        if (basename($this->server->get('SCRIPT_NAME', '')) === $filename) {
            $baseUrl = $this->server->get('SCRIPT_NAME');
        } elseif (basename($this->server->get('PHP_SELF', '')) === $filename) {
            $baseUrl = $this->server->get('PHP_SELF');
        } elseif (basename($this->server->get('ORIG_SCRIPT_NAME', '')) === $filename) {
            $baseUrl = $this->server->get('ORIG_SCRIPT_NAME'); // 1and1 shared hosting compatibility
        } else {
            // Backtrack up the script_filename to find the portion matching
            // php_self
            $path = $this->server->get('PHP_SELF', '');
            $file = $this->server->get('SCRIPT_FILENAME', '');
            $segs = explode('/', trim($file, '/'));
            $segs = array_reverse($segs);
            $index = 0;
            $last = \count($segs);
            $baseUrl = '';
            do {
                $seg = $segs[$index];
                $baseUrl = '/'.$seg.$baseUrl;
                ++$index;
            } while ($last > $index && (false !== $pos = strpos($path, $baseUrl)) && 0 != $pos);
        }

        // Does the baseUrl have anything in common with the request_uri?
        $requestUri = $this->getRequestUri();
        if ('' !== $requestUri && '/' !== $requestUri[0]) {
            $requestUri = '/'.$requestUri;
        }

        if (preg_match('#^/[\t\n\r]*+[/\\\\]#', $requestUri)) {
            // the URI starts with a host that the client chose: URLs built on it would point there
            return '';
        }

        if ($baseUrl && (null !== $prefix = $this->getUrlencodedPrefix($requestUri, $baseUrl)) && \in_array($requestUri[\strlen($prefix)] ?? '', ['', '/', '?'], true)) {
            // full $baseUrl matches, and is not only the start of a longer path segment
            return $prefix;
        }

        if ($baseUrl && null !== $prefix = $this->getUrlencodedPrefix($requestUri, rtrim(\dirname($baseUrl), '/'.\DIRECTORY_SEPARATOR).'/')) {
            // directory portion of $baseUrl matches
            return rtrim($prefix, '/'.\DIRECTORY_SEPARATOR);
        }

        $truncatedRequestUri = $requestUri;
        if (false !== $pos = strpos($requestUri, '?')) {
            $truncatedRequestUri = substr($requestUri, 0, $pos);
        }

        // With mod_rewrite or ISAPI_Rewrite, the script filename can come after
        // a prefix in the path: the base URL then ends with the script filename
        $decodedRequestUri = rawurldecode($truncatedRequestUri);
        if (!$baseUrl || !$pos = ($this->isIisRewrite() ? stripos($decodedRequestUri, $baseUrl) : strpos($decodedRequestUri, $baseUrl))) {
            // the script filename isn't in the path, or only at its start, which is handled above
            return '';
        }

        $baseUrl = $this->getUrlencodedPrefix($truncatedRequestUri, substr($decodedRequestUri, 0, $pos + \strlen($baseUrl))) ?? '';

        if (!\in_array($requestUri[\strlen($baseUrl)] ?? '', ['', '/', '?'], true)) {
            // the script filename is only the start of a longer path segment
            return '';
        }

        return rtrim($baseUrl, '/'.\DIRECTORY_SEPARATOR);
    }

    /**
     * Prepares the base path.
     */
    protected function prepareBasePath(): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (self::class === $this::class) {
                $base = $this->getBaseUrl();
                if (null !== $directory = readPath($this, 'directory', $base)) {
                    return $directory;
                }
            }

            return symfony_rust_request_prepare_base_path(\DIRECTORY_SEPARATOR, [
                'base' => fn () => $base ?? $this->getBaseUrl(),
                'filename' => fn () => $this->server->get('SCRIPT_FILENAME'),
            ]);
        }

        $baseUrl = $this->getBaseUrl();
        if (!$baseUrl) {
            return '';
        }

        $filename = basename($this->server->get('SCRIPT_FILENAME'));
        if (basename($baseUrl) === $filename) {
            $basePath = \dirname($baseUrl);
        } else {
            $basePath = $baseUrl;
        }

        if ('\\' === \DIRECTORY_SEPARATOR) {
            $basePath = str_replace('\\', '/', $basePath);
        }

        return rtrim($basePath, '/');
    }

    /**
     * Prepares the path info.
     */
    protected function preparePathInfo(): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (self::class === $this::class) {
                return symfony_rust_request_path_info($this->getRequestUri(), $this->getBaseUrlReal());
            }

            return symfony_rust_request_prepare_path([
                'uri' => $this->getRequestUri(...),
                'base' => $this->getBaseUrlReal(...),
            ]);
        }

        if (null === ($requestUri = $this->getRequestUri())) {
            return '/';
        }

        // Remove the query string from REQUEST_URI
        if (false !== $pos = strpos($requestUri, '?')) {
            $requestUri = substr($requestUri, 0, $pos);
        }
        if ('' !== $requestUri && '/' !== $requestUri[0]) {
            $requestUri = '/'.$requestUri;
        }

        if (null === ($baseUrl = $this->getBaseUrlReal())) {
            return $requestUri;
        }

        $pathInfo = substr($requestUri, \strlen($baseUrl));
        if ('' === $pathInfo || '/' !== $pathInfo[0]) {
            return '/'.$pathInfo;
        }

        return $pathInfo;
    }

    /**
     * Initializes HTTP request formats.
     */
    protected static function initializeFormats(): void
    {
        static::$formats = [
            'html' => ['text/html', 'application/xhtml+xml'],
            'txt' => ['text/plain'],
            'js' => ['application/javascript', 'application/x-javascript', 'text/javascript'],
            'css' => ['text/css'],
            'json' => ['application/json', 'application/x-json'],
            'jsonld' => ['application/ld+json'],
            'xml' => ['text/xml', 'application/xml', 'application/x-xml'],
            'rdf' => ['application/rdf+xml'],
            'atom' => ['application/atom+xml'],
            'rss' => ['application/rss+xml'],
            'form' => ['application/x-www-form-urlencoded', 'multipart/form-data'],
            'soap' => ['application/soap+xml'],
            'problem' => ['application/problem+json'],
            'hal' => ['application/hal+json', 'application/hal+xml'],
            'jsonapi' => ['application/vnd.api+json'],
            'yaml' => ['text/yaml', 'application/x-yaml'],
            'wbxml' => ['application/vnd.wap.wbxml'],
            'pdf' => ['application/pdf'],
            'csv' => ['text/csv'],
        ];
    }

    private function setPhpDefaultLocale(string $locale): void
    {
        // if either the class Locale doesn't exist, or an exception is thrown when
        // setting the default locale, the intl module is not installed, and
        // the call can be ignored:
        try {
            if (\defined('SYMFONY_RUST_ABI_1') && symfony_rust_locale_builtin()) {
                if (\extension_loaded('intl')) {
                    \Locale::setDefault($locale);
                } elseif (isClassLoaded(\Locale::class, false)) {
                    symfony_rust_request_php_locale(static fn () => \Locale::setDefault($locale));
                }
            } elseif (class_exists(\Locale::class, false)) {
                \Locale::setDefault($locale);
            }
        } catch (\Exception) {
        }
    }

    /**
     * Returns the prefix as encoded in the string when the string starts with
     * the given prefix, null otherwise.
     */
    private function getUrlencodedPrefix(string $string, string $prefix): ?string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_request_url_prefix($string, $prefix, [
                'iis' => $this->isIisRewrite(...),
                'tokens' => static function (string $value) {
                    preg_match_all('#%[[:xdigit:]]{2}|.#s', $value, $matches);

                    return $matches[0];
                },
            ]);
        }

        if ($this->isIisRewrite()) {
            // ISS with UrlRewriteModule might report SCRIPT_NAME/PHP_SELF with wrong case
            // see https://github.com/php/php-src/issues/11981
            if (0 !== stripos(rawurldecode($string), $prefix)) {
                return null;
            }
        } elseif (!str_starts_with(rawurldecode($string), $prefix)) {
            return null;
        }

        // Each byte of the prefix takes 1 or 3 characters in the string.
        // A {n} quantifier would make PCRE fail to compile for a long prefix.
        $len = \strlen($prefix);
        preg_match_all('#%[[:xdigit:]]{2}|.#s', substr($string, 0, 3 * $len), $match);

        return implode('', \array_slice($match[0], 0, $len));
    }

    private static function createRequestFromFactory(array $query = [], array $request = [], array $attributes = [], array $cookies = [], array $files = [], array $server = [], $content = null): static
    {
        if (null === self::$requestFactory) {
            return self::newRequest($query, $request, $attributes, $cookies, $files, $server, $content);
        }

        if (\defined('SYMFONY_RUST_ABI_1')) {
            static $read = static fn () => self::$requestFactory;
            static $invalid = static fn () => throw new \LogicException('The Request factory must return an instance of Symfony\Component\HttpFoundation\Request.');

            return symfony_rust_request_factory(
                $read,
                static fn ($factory) => $factory($query, $request, $attributes, $cookies, $files, $server, $content),
                null,
                $invalid,
            );
        }

        $request = (self::$requestFactory)($query, $request, $attributes, $cookies, $files, $server, $content);
        if (!$request instanceof self) {
            throw new \LogicException('The Request factory must return an instance of Symfony\Component\HttpFoundation\Request.');
        }

        return $request;
    }

    private static function parseRequestQuery(string $query): array
    {
        @parse_str(html_entity_decode($query), $values);

        return $values;
    }

    private static function newRequest(array $query, array $request, array $attributes, array $cookies, array $files, array $server, mixed $content): static
    {
        return new static($query, $request, $attributes, $cookies, $files, $server, $content);
    }

    /**
     * Indicates whether this request originated from a trusted proxy.
     *
     * This can be useful to determine whether or not to trust the
     * contents of a proxy-specific header.
     */
    public function isFromTrustedProxy(): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if ($this !== $trusted = readNetwork($this, 'trusted')) {
                return $trusted;
            }

            return symfony_rust_request_from_proxy([
                'subrequest' => $this->getSubRequestTrustedHeaderSet(...),
                'configured' => static fn () => self::$trustedProxies,
                'check' => fn () => IpUtils::checkIp($this->server->get('REMOTE_ADDR', ''), self::$trustedProxies),
            ]);
        }

        return null !== $this->getSubRequestTrustedHeaderSet() || (self::$trustedProxies && IpUtils::checkIp($this->server->get('REMOTE_ADDR', ''), self::$trustedProxies));
    }

    /**
     * Returns the trusted header set of a request built by HttpKernel's SubRequestHandler, which comes from 127.0.0.1.
     */
    private function getSubRequestTrustedHeaderSet(): ?int
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_request_subrequest_mask([
                'remote' => fn () => $this->server->get('REMOTE_ADDR'),
                'has' => fn () => $this->server->has(self::SUB_REQUEST_TRUSTED_HEADER_SET),
                'mask' => fn () => (int) $this->server->get(self::SUB_REQUEST_TRUSTED_HEADER_SET),
            ]);
        }

        if ('127.0.0.1' !== $this->server->get('REMOTE_ADDR') || !$this->server->has(self::SUB_REQUEST_TRUSTED_HEADER_SET)) {
            return null;
        }

        return (int) $this->server->get(self::SUB_REQUEST_TRUSTED_HEADER_SET);
    }

    /**
     * This method is rather heavy because it splits and merges headers, and it's called by many other methods such as
     * getPort(), isSecure(), getHost(), getClientIps(), getBaseUrl() etc. Thus, we try to cache the results for
     * best performance.
     */
    private function getTrustedValues(int $type, ?string $ip = null): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_request_trusted_values($type, $ip, [
                'mask' => static fn () => self::$trustedHeaderSet,
                'get' => fn (string $name) => $this->headers->get($name),
                'has' => fn (string $name) => $this->headers->has($name),
                'cached' => fn (string $key) => isset($this->trustedValuesCache[$key]),
                'read' => fn (string $key) => $this->trustedValuesCache[$key],
                'write' => fn (string $key, array $values) => $this->trustedValuesCache[$key] = $values,
                'subrequest' => $this->getSubRequestTrustedHeaderSet(...),
                'split' => static fn ($value) => HeaderUtils::split($value, ',;='),
                'combine' => HeaderUtils::combine(...),
                'secure' => $this->isSecure(...),
                'filter' => $this->normalizeAndFilterClientIps(...),
                'valid' => fn () => $this->isForwardedValid,
                'invalidate' => function (): void { $this->isForwardedValid = false; },
                'conflict' => static fn (string $name) => throw new ConflictingHeadersException(\sprintf('The request has both a trusted "%s" header and a trusted "%s" header, conflicting with each other. You should either configure your proxy to remove one of them, or configure your project to distrust the offending one.', self::TRUSTED_HEADERS[self::HEADER_FORWARDED], $name)),
            ]);
        }

        $cacheKey = $type."\0".((self::$trustedHeaderSet & $type) ? $this->headers->get(self::TRUSTED_HEADERS[$type]) : '');
        $cacheKey .= "\0".$ip."\0".$this->headers->get(self::TRUSTED_HEADERS[self::HEADER_FORWARDED]);

        if (isset($this->trustedValuesCache[$cacheKey])) {
            return $this->trustedValuesCache[$cacheKey];
        }

        $clientValues = [];
        $forwardedValues = [];
        $trustedHeaderSet = $this->getSubRequestTrustedHeaderSet() ?? self::$trustedHeaderSet;

        if (($trustedHeaderSet & $type) && $this->headers->has(self::TRUSTED_HEADERS[$type])) {
            foreach (explode(',', $this->headers->get(self::TRUSTED_HEADERS[$type])) as $v) {
                $clientValues[] = (self::HEADER_X_FORWARDED_PORT === $type ? '0.0.0.0:' : '').trim($v);
            }
        }

        if (($trustedHeaderSet & self::HEADER_FORWARDED) && (isset(self::FORWARDED_PARAMS[$type])) && $this->headers->has(self::TRUSTED_HEADERS[self::HEADER_FORWARDED])) {
            $forwarded = $this->headers->get(self::TRUSTED_HEADERS[self::HEADER_FORWARDED]);
            $parts = HeaderUtils::split($forwarded, ',;=');
            $param = self::FORWARDED_PARAMS[$type];
            foreach ($parts as $subParts) {
                if (null === $v = HeaderUtils::combine($subParts)[$param] ?? null) {
                    continue;
                }
                if (self::HEADER_X_FORWARDED_PORT === $type) {
                    if (str_ends_with($v, ']') || false === $v = strrchr($v, ':')) {
                        $v = $this->isSecure() ? ':443' : ':80';
                    }
                    $v = '0.0.0.0'.$v;
                }
                $forwardedValues[] = $v;
            }
        }

        if (null !== $ip) {
            $clientValues = $this->normalizeAndFilterClientIps($clientValues, $ip);
            $forwardedValues = $this->normalizeAndFilterClientIps($forwardedValues, $ip);
        }

        if ($forwardedValues === $clientValues || !$clientValues) {
            return $this->trustedValuesCache[$cacheKey] = $forwardedValues;
        }

        if (!$forwardedValues) {
            return $this->trustedValuesCache[$cacheKey] = $clientValues;
        }

        if (!$this->isForwardedValid) {
            return $this->trustedValuesCache[$cacheKey] = null !== $ip ? ['0.0.0.0', $ip] : [];
        }
        $this->isForwardedValid = false;

        throw new ConflictingHeadersException(\sprintf('The request has both a trusted "%s" header and a trusted "%s" header, conflicting with each other. You should either configure your proxy to remove one of them, or configure your project to distrust the offending one.', self::TRUSTED_HEADERS[self::HEADER_FORWARDED], self::TRUSTED_HEADERS[$type]));
    }

    private function normalizeAndFilterClientIps(array $clientIps, string $ip): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_request_filter_ips($clientIps, $ip, [
                'valid' => static fn ($value) => filter_var($value, \FILTER_VALIDATE_IP),
                'check' => static fn ($value) => IpUtils::checkIp($value, self::$trustedProxies),
                'subrequest' => $this->getSubRequestTrustedHeaderSet(...),
            ]);
        }

        if (!$clientIps) {
            return [];
        }
        $clientIps[] = $ip; // Complete the IP chain with the IP the request actually came from
        $firstTrustedIp = null;

        foreach ($clientIps as $key => $clientIp) {
            if (str_starts_with($clientIp, '[')) {
                // Strip brackets and :port from IPv6 addresses.
                $i = strpos($clientIp, ']', 1);
                $clientIps[$key] = $clientIp = substr($clientIp, 1, $i - 1);
            } elseif (strpos($clientIp, '.') && 1 === substr_count($clientIp, ':')) {
                // Strip :port from IPv4 addresses. This is allowed in Forwarded
                // and may occur in X-Forwarded-For. An IPv6 address with an
                // embedded IPv4 address has at least two colons and is kept.
                $clientIps[$key] = $clientIp = strstr($clientIp, ':', true);
            }

            if (!filter_var($clientIp, \FILTER_VALIDATE_IP)) {
                unset($clientIps[$key]);

                continue;
            }

            if (IpUtils::checkIp($clientIp, self::$trustedProxies) || ('127.0.0.1' === $clientIp && null !== $this->getSubRequestTrustedHeaderSet())) {
                unset($clientIps[$key]);

                // Fallback to this when the client IP falls into the range of trusted proxies
                $firstTrustedIp ??= $clientIp;
            }
        }

        // Now the IP chain contains only untrusted proxies and the client IP
        return $clientIps ? array_reverse($clientIps) : [$firstTrustedIp];
    }

    /**
     * Is this IIS with UrlRewriteModule?
     *
     * This method consumes, caches and removed the IIS_WasUrlRewritten env var,
     * so we don't inherit it to sub-requests.
     */
    private function isIisRewrite(): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_request_iis([
                'marker' => fn () => $this->server->getInt('IIS_WasUrlRewritten'),
                'write' => function (): void { $this->isIisRewrite = true; },
                'remove' => fn () => $this->server->remove('IIS_WasUrlRewritten'),
                'read' => fn () => $this->isIisRewrite,
            ]);
        }

        if (1 === $this->server->getInt('IIS_WasUrlRewritten')) {
            $this->isIisRewrite = true;
            $this->server->remove('IIS_WasUrlRewritten');
        }

        return $this->isIisRewrite;
    }

    /**
     * See https://url.spec.whatwg.org/.
     */
    private static function isHostValid(string $host): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_request_host_valid($host, [
                'ipv6' => static fn (string $value) => filter_var($value, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6),
                'ipv4' => static fn (string $value) => filter_var($value, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4 | \FILTER_NULL_ON_FAILURE),
            ]);
        }

        if ('[' === $host[0]) {
            return ']' === $host[-1] && filter_var(substr($host, 1, -1), \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6);
        }

        if (preg_match('/\.[0-9]++\.?$/D', $host)) {
            return null !== filter_var($host, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4 | \FILTER_NULL_ON_FAILURE);
        }

        // use preg_replace() instead of preg_match() to prevent DoS attacks with long host names
        return '' === preg_replace('/[-a-zA-Z0-9_]++\.?/', '', $host);
    }

    /**
     * Combines host patterns into as few regexps as PCRE can compile.
     *
     * @return string[]
     */
    private static function compileHostPatterns(array $hostPatterns): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_request_compile_hosts($hostPatterns, static fn (string $regexp) => @preg_match($regexp, ''));
        }

        if (!$hostPatterns) {
            return [];
        }

        // the branch reset group keeps capturing groups, back references and inline modifiers local to each pattern
        $regexp = \sprintf('{(?|(?:%s))}i', implode(')|(?:', $hostPatterns));

        if (1 === \count($hostPatterns) || false !== @preg_match($regexp, '')) {
            return [$regexp];
        }

        // the combined pattern exceeds the maximum size PCRE accepts, split it in half
        $half = intdiv(\count($hostPatterns), 2);

        return array_merge(
            self::compileHostPatterns(\array_slice($hostPatterns, 0, $half)),
            self::compileHostPatterns(\array_slice($hostPatterns, $half))
        );
    }
}
