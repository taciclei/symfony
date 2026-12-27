<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Internal;

use function symfony_rust_request_list as readList;
use function symfony_rust_request_predicate as checkRequest;
use function symfony_rust_request_string as readString;

// The extension supplies this trait, except for the classes that OPcache preloads.
if (\defined('SYMFONY_RUST_ABI_1') && !trait_exists(RequestReadMethods::class, false)) {
    /** @internal */
    trait PreloadedRequestReadMethods
    {
        /**
         * Gets the request "intended" method.
         *
         * If the X-HTTP-Method-Override header is set, and if the method is a POST,
         * then it is used to determine the "real" intended HTTP method.
         *
         * The _method request parameter can also be used to determine the HTTP method,
         * but only if enableHttpMethodParameterOverride() has been called.
         *
         * The method is always an uppercased string.
         *
         * @see getRealMethod()
         */
        public function getMethod(): string
        {
            return \defined('SYMFONY_RUST_ABI_1') ? readString() : $this->readMethodScoped();
        }

        /**
         * Gets the "real" request method.
         *
         * @see getMethod()
         */
        public function getRealMethod(): string
        {
            return \defined('SYMFONY_RUST_ABI_1') ? readString() : strtoupper($this->server->get('REQUEST_METHOD', 'GET'));
        }

        /**
         * Checks if the request method is of specified type.
         *
         * @param string $method Uppercase request method (GET, POST etc)
         */
        public function isMethod(string $method): bool
        {
            return \defined('SYMFONY_RUST_ABI_1') ? checkRequest() : $this->getMethod() === strtoupper($method);
        }

        /**
         * Checks whether or not the method is safe.
         *
         * @see https://tools.ietf.org/html/rfc7231#section-4.2.1
         */
        public function isMethodSafe(): bool
        {
            return \defined('SYMFONY_RUST_ABI_1') ? checkRequest() : \in_array($this->getMethod(), ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'QUERY'], true);
        }

        /**
         * Checks whether or not the method is idempotent.
         */
        public function isMethodIdempotent(): bool
        {
            return \defined('SYMFONY_RUST_ABI_1') ? checkRequest() : \in_array($this->getMethod(), ['HEAD', 'GET', 'PUT', 'DELETE', 'TRACE', 'OPTIONS', 'PURGE', 'QUERY'], true);
        }

        /**
         * Checks whether the method is cacheable or not.
         *
         * @see https://tools.ietf.org/html/rfc7231#section-4.2.3
         */
        public function isMethodCacheable(): bool
        {
            return \defined('SYMFONY_RUST_ABI_1') ? checkRequest() : \in_array($this->getMethod(), ['GET', 'HEAD', 'QUERY'], true);
        }

        /**
         * Returns the path being requested relative to the executed script.
         *
         * The path info always starts with a /.
         *
         * Suppose this request is instantiated from /mysite on localhost:
         *
         *  * http://localhost/mysite              returns '/'
         *  * http://localhost/mysite/about        returns '/about'
         *  * http://localhost/mysite/enco%20ded   returns '/enco%20ded'
         *  * http://localhost/mysite/about?var=1  returns '/about'
         *
         * @return string The raw path (i.e. not urldecoded)
         */
        public function getPathInfo(): string
        {
            return \defined('SYMFONY_RUST_ABI_1') ? readString() : $this->pathInfo ??= $this->preparePathInfo();
        }

        /**
         * Returns the root path from which this request is executed.
         *
         * Suppose that an index.php file instantiates this request object:
         *
         *  * http://localhost/index.php         returns an empty string
         *  * http://localhost/index.php/page    returns an empty string
         *  * http://localhost/web/index.php     returns '/web'
         *  * http://localhost/we%20b/index.php  returns '/we%20b'
         *
         * @return string The raw path (i.e. not urldecoded)
         */
        public function getBasePath(): string
        {
            return \defined('SYMFONY_RUST_ABI_1') ? readString() : $this->basePath ??= $this->prepareBasePath();
        }

        /**
         * Returns the requested URI (path and query string).
         *
         * @return string The raw URI (i.e. not URI decoded)
         */
        public function getRequestUri(): string
        {
            return \defined('SYMFONY_RUST_ABI_1') ? readString() : $this->requestUri ??= $this->prepareRequestUri();
        }

        /**
         * Gets a list of languages acceptable by the client browser ordered in the user browser preferences.
         *
         * @return string[]
         */
        public function getLanguages(): array
        {
            return \defined('SYMFONY_RUST_ABI_1') ? readList() : $this->readLanguagesScoped();
        }

        /**
         * Gets a list of charsets acceptable by the client browser in preferable order.
         *
         * @return string[]
         */
        public function getCharsets(): array
        {
            return \defined('SYMFONY_RUST_ABI_1') ? readList() : $this->readCharsetsScoped();
        }

        /**
         * Gets a list of encodings acceptable by the client browser in preferable order.
         *
         * @return string[]
         */
        public function getEncodings(): array
        {
            return \defined('SYMFONY_RUST_ABI_1') ? readList() : $this->readEncodingsScoped();
        }

        /**
         * Gets a list of content types acceptable by the client browser in preferable order.
         *
         * @return string[]
         */
        public function getAcceptableContentTypes(): array
        {
            return \defined('SYMFONY_RUST_ABI_1') ? readList() : $this->readAcceptableContentTypesScoped();
        }
    }

    class_alias(__NAMESPACE__.'\PreloadedRequestReadMethods', RequestReadMethods::class);
}

// Without the extension, these methods are called too often to look for it each time.
if (!trait_exists(RequestReadMethods::class, false)) {
    /** @internal */
    trait RequestReadMethods
    {
        /**
         * Gets the request "intended" method.
         *
         * If the X-HTTP-Method-Override header is set, and if the method is a POST,
         * then it is used to determine the "real" intended HTTP method.
         *
         * The _method request parameter can also be used to determine the HTTP method,
         * but only if enableHttpMethodParameterOverride() has been called.
         *
         * The method is always an uppercased string.
         *
         * @see getRealMethod()
         */
        public function getMethod(): string
        {
            return $this->readMethodScoped();
        }

        /**
         * Gets the "real" request method.
         *
         * @see getMethod()
         */
        public function getRealMethod(): string
        {
            return strtoupper($this->server->get('REQUEST_METHOD', 'GET'));
        }

        /**
         * Checks if the request method is of specified type.
         *
         * @param string $method Uppercase request method (GET, POST etc)
         */
        public function isMethod(string $method): bool
        {
            return $this->getMethod() === strtoupper($method);
        }

        /**
         * Checks whether or not the method is safe.
         *
         * @see https://tools.ietf.org/html/rfc7231#section-4.2.1
         */
        public function isMethodSafe(): bool
        {
            return \in_array($this->getMethod(), ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'QUERY'], true);
        }

        /**
         * Checks whether or not the method is idempotent.
         */
        public function isMethodIdempotent(): bool
        {
            return \in_array($this->getMethod(), ['HEAD', 'GET', 'PUT', 'DELETE', 'TRACE', 'OPTIONS', 'PURGE', 'QUERY'], true);
        }

        /**
         * Checks whether the method is cacheable or not.
         *
         * @see https://tools.ietf.org/html/rfc7231#section-4.2.3
         */
        public function isMethodCacheable(): bool
        {
            return \in_array($this->getMethod(), ['GET', 'HEAD', 'QUERY'], true);
        }

        /**
         * Returns the path being requested relative to the executed script.
         *
         * The path info always starts with a /.
         *
         * Suppose this request is instantiated from /mysite on localhost:
         *
         *  * http://localhost/mysite              returns '/'
         *  * http://localhost/mysite/about        returns '/about'
         *  * http://localhost/mysite/enco%20ded   returns '/enco%20ded'
         *  * http://localhost/mysite/about?var=1  returns '/about'
         *
         * @return string The raw path (i.e. not urldecoded)
         */
        public function getPathInfo(): string
        {
            return $this->pathInfo ??= $this->preparePathInfo();
        }

        /**
         * Returns the root path from which this request is executed.
         *
         * Suppose that an index.php file instantiates this request object:
         *
         *  * http://localhost/index.php         returns an empty string
         *  * http://localhost/index.php/page    returns an empty string
         *  * http://localhost/web/index.php     returns '/web'
         *  * http://localhost/we%20b/index.php  returns '/we%20b'
         *
         * @return string The raw path (i.e. not urldecoded)
         */
        public function getBasePath(): string
        {
            return $this->basePath ??= $this->prepareBasePath();
        }

        /**
         * Returns the requested URI (path and query string).
         *
         * @return string The raw URI (i.e. not URI decoded)
         */
        public function getRequestUri(): string
        {
            return $this->requestUri ??= $this->prepareRequestUri();
        }

        /**
         * Gets a list of languages acceptable by the client browser ordered in the user browser preferences.
         *
         * @return string[]
         */
        public function getLanguages(): array
        {
            return $this->readLanguagesScoped();
        }

        /**
         * Gets a list of charsets acceptable by the client browser in preferable order.
         *
         * @return string[]
         */
        public function getCharsets(): array
        {
            return $this->readCharsetsScoped();
        }

        /**
         * Gets a list of encodings acceptable by the client browser in preferable order.
         *
         * @return string[]
         */
        public function getEncodings(): array
        {
            return $this->readEncodingsScoped();
        }

        /**
         * Gets a list of content types acceptable by the client browser in preferable order.
         *
         * @return string[]
         */
        public function getAcceptableContentTypes(): array
        {
            return $this->readAcceptableContentTypesScoped();
        }
    }
}
