#!/usr/bin/env bash
# Run from the repository root with the locked test runtime installed.
set -euo pipefail

php_args=(-d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d "opcache.preload=$PWD/rust/integration/response-preload.php")
if [[ $# -gt 1 ]]; then
    echo "Usage: $0 [extension]" >&2
    exit 2
elif [[ $# == 1 ]]; then
    php_args+=(-d "extension=$1")
fi

EXPECT_NATIVE=$# php "${php_args[@]}" -r '
    if ((bool) getenv("EXPECT_NATIVE") !== extension_loaded("symfony_rust")
        || !class_exists(Symfony\Component\HttpFoundation\RedirectResponse::class, false)
        || !class_exists(Symfony\Component\HttpFoundation\JsonResponse::class, false)) {
        throw new RuntimeException("Unexpected extension or OPcache preload state.");
    }
    require "src/Symfony/Component/HttpFoundation/Internal/ResponseStatus.php";
'

hf=src/Symfony/Component/HttpFoundation
php "${php_args[@]}" rust/test-runtime/vendor/bin/phpunit \
    --configuration "$hf/phpunit.xml.dist" --bootstrap rust/test-runtime/vendor/autoload.php \
    --fail-on-empty-test-suite --fail-on-skipped --do-not-record-test-run-history --colors=never \
    --display-phpunit-deprecations --fail-on-phpunit-deprecation \
    "$hf"/Tests/*ResponseTest.php "$hf"/Tests/Request{,Stack}Test.php "$hf"/Tests/RequestMatcher \
    rust/tests/ResponseStatusTest.php
