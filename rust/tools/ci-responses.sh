#!/usr/bin/env bash
# Run from the repository root with the locked test runtime installed.
set -euo pipefail

php_args=(-d opcache.enable_cli=1 -d opcache.file_update_protection=0)
backend=php
if [[ $# -gt 1 ]]; then
    echo "Usage: $0 [extension]" >&2
    exit 2
elif [[ $# == 1 ]]; then
    php_args+=(-d "extension=$1")
    backend=rust
fi

# The tracing JIT can change property dispatch after repeated calls.
jit_args=(-d opcache.jit_buffer_size=32M -d opcache.jit=tracing)
php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/stack-methods-jit.php "$backend"
php_args+=(-d "opcache.preload=$PWD/rust/integration/stack-preload.php")
php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/stack-methods-jit.php "$backend"

EXPECT_NATIVE=$# php "${php_args[@]}" -r '
    if ((bool) getenv("EXPECT_NATIVE") !== extension_loaded("symfony_rust")
        || !class_exists(Symfony\Component\HttpFoundation\RedirectResponse::class, false)
        || !class_exists(Symfony\Component\HttpFoundation\JsonResponse::class, false)
        || !class_exists(Symfony\Component\HttpFoundation\RequestStack::class, false)) {
        throw new RuntimeException("Unexpected extension or OPcache preload state.");
    }
    require "src/Symfony/Component/HttpFoundation/Internal/ResponseStatus.php";
    require "src/Symfony/Component/HttpFoundation/Internal/RequestStackMethods.php";
'

hf=src/Symfony/Component/HttpFoundation
php "${php_args[@]}" rust/test-runtime/vendor/bin/phpunit \
    --configuration "$hf/phpunit.xml.dist" --bootstrap rust/test-runtime/vendor/autoload.php \
    --fail-on-empty-test-suite --fail-on-skipped --do-not-record-test-run-history --colors=never \
    --display-phpunit-deprecations --fail-on-phpunit-deprecation \
    "$hf"/Tests/*ResponseTest.php "$hf"/Tests/Request{,Stack}Test.php "$hf"/Tests/RequestMatcher \
    rust/tests/ResponseStatusTest.php rust/tests/RequestStackMethodsTest.php
