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
            return \extension_loaded('symfony_rust') ? readString() : $this->readMethodScoped();
        }

        /**
         * Gets the "real" request method.
         *
         * @see getMethod()
         */
        public function getRealMethod(): string
        {
            return \extension_loaded('symfony_rust') ? readString() : $this->readRealMethodScoped();
        }

        /**
         * Checks if the request method is of specified type.
         *
         * @param string $method Uppercase request method (GET, POST etc)
         */
        public function isMethod(string $method): bool
        {
            return \extension_loaded('symfony_rust') ? checkRequest() : $this->checkMethodScoped($method);
        }

        /**
         * Checks whether or not the method is safe.
         *
         * @see https://tools.ietf.org/html/rfc7231#section-4.2.1
         */
        public function isMethodSafe(): bool
        {
            return \extension_loaded('symfony_rust') ? checkRequest() : $this->checkMethodSafeScoped();
        }

        /**
         * Checks whether or not the method is idempotent.
         */
        public function isMethodIdempotent(): bool
        {
            return \extension_loaded('symfony_rust') ? checkRequest() : $this->checkMethodIdempotentScoped();
        }

        /**
         * Checks whether the method is cacheable or not.
         *
         * @see https://tools.ietf.org/html/rfc7231#section-4.2.3
         */
        public function isMethodCacheable(): bool
        {
            return \extension_loaded('symfony_rust') ? checkRequest() : $this->checkMethodCacheableScoped();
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
            return \extension_loaded('symfony_rust') ? readString() : $this->readPathInfoScoped();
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
            return \extension_loaded('symfony_rust') ? readString() : $this->readBasePathScoped();
        }

        /**
         * Returns the requested URI (path and query string).
         *
         * @return string The raw URI (i.e. not URI decoded)
         */
        public function getRequestUri(): string
        {
            return \extension_loaded('symfony_rust') ? readString() : $this->readRequestUriScoped();
        }

        /**
         * Gets a list of languages acceptable by the client browser ordered in the user browser preferences.
         *
         * @return string[]
         */
        public function getLanguages(): array
        {
            return \extension_loaded('symfony_rust') ? readList() : $this->readLanguagesScoped();
        }

        /**
         * Gets a list of charsets acceptable by the client browser in preferable order.
         *
         * @return string[]
         */
        public function getCharsets(): array
        {
            return \extension_loaded('symfony_rust') ? readList() : $this->readCharsetsScoped();
        }

        /**
         * Gets a list of encodings acceptable by the client browser in preferable order.
         *
         * @return string[]
         */
        public function getEncodings(): array
        {
            return \extension_loaded('symfony_rust') ? readList() : $this->readEncodingsScoped();
        }

        /**
         * Gets a list of content types acceptable by the client browser in preferable order.
         *
         * @return string[]
         */
        public function getAcceptableContentTypes(): array
        {
            return \extension_loaded('symfony_rust') ? readList() : $this->readAcceptableContentTypesScoped();
        }
    }
}
