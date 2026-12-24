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

# FileBagTest derives a shared fixture path from its source filename.
# Give each invocation its own directory, including child PHP processes.
scratch=$(mktemp -d)
trap 'rm -rf -- "$scratch"' EXIT
export TMPDIR="$scratch"
php_args+=(-d "sys_temp_dir=$scratch")

# Show PHP and extension results separately in the Actions run summary.
# Keep the original output and exit status, including failures before PHPUnit.
if [[ -n ${GITHUB_STEP_SUMMARY:-} ]]; then
    log="$scratch/results.log"
    printf '### HttpFoundation (%s)\n\n| Check | Result |\n| --- | --- |\n' "$backend" >> "$GITHUB_STEP_SUMMARY"
fi

run_http_check() {
    local label=$1 status=0 result
    shift
    local events="$scratch/events.log"
    if [[ -n ${GITHUB_STEP_SUMMARY:-} ]]; then
        printf 'Running %s (%s)\n' "$label" "$backend"
        "$@" 3>"$events" | tee "$log" || status=$?
    else
        "$@" 3>"$events" || status=$?
    fi

    if (( status )); then
        result="Failed (exit $status)"
        # Never publish provider arguments, output or exception text from the event stream.
        if (( status > 128 )) && [[ -s $events ]]; then
            local last
            last=$(awk '
                /^Test Preparation Started \(/ {
                    sub(/^Test Preparation Started \(/, "")
                    if (match($0, /^[a-zA-Z0-9_\\]+::[a-zA-Z0-9_]+/)) last = substr($0, 1, RLENGTH)
                }
                END { print last }
            ' "$events")
            if [[ -n $last ]]; then
                printf 'Last PHPUnit test started before exit %s was %s\n' "$status" "$last" >&2
                result="$result after starting $last"
            fi
        fi
    elif [[ -n ${GITHUB_STEP_SUMMARY:-} ]]; then
        # Only copy known counter formats from the test log into Markdown.
        result=$(awk '/^OK \([0-9]+ tests, [0-9]+ assertions\)$/ || /^(RequestStack tracing JIT|Stack readers|Stack formats|MIME registry|Session adapters|Session constructors|Response status|Initial headers|URL parts|URL plans|Cache targets|Expression matchers|Path matchers|Dispatch cache|Dispatch replay checks|Event lookup checks|Header map checks|Request data checks|Request globals|Request replacements|Parameter constructors|Accept lists|Limiter resets|Status hooks) passed [0-9]+ iterations\.$/' "$log")
    fi
    if [[ -n ${GITHUB_STEP_SUMMARY:-} ]]; then
        printf '| %s | %s |\n' "$label" "${result:-Passed}" >> "$GITHUB_STEP_SUMMARY"
    fi
    return "$status"
}

run_http_check "Repeated trait includes with OPcache" php -n "${php_args[@]}" rust/integration/http-foundation-traits.php "$backend"

if [[ $backend == rust ]]; then
    run_http_check "Request bag layout" php -n "${php_args[@]}" rust/integration/request-bag-layout.php
    run_http_check "Request bag arguments" php -n "${php_args[@]}" -d zend.exception_ignore_args=0 rust/integration/request-bag-arguments.php
fi

run_http_check "Strict locale, format, session, cache and parameter arguments" php -n "${php_args[@]}" <<'PHP'
<?php
declare(strict_types=1);

require 'rust/test-runtime/vendor/autoload.php';
$request = new Symfony\Component\HttpFoundation\Request();
$validated = new Symfony\Component\HttpFoundation\Response();
foreach ([['201'], [202, 42]] as $index => $arguments) {
    try {
        $validated->setStatusCode(...$arguments);
        throw new LogicException('Strict status call accepted invalid arguments.');
    } catch (TypeError $exception) {
        $parameter = $index ? '#2 ($text)' : '#1 ($code)';
        if (!str_contains($exception->getMessage(), 'Argument '.$parameter.' must be of type')
            || 200 !== $validated->getStatusCode()) {
            throw $exception;
        }
    }
}

foreach (['setLocale', 'setDefaultLocale'] as $method) {
    try {
        $request->$method(42);
        throw new \LogicException('A strict call accepted an integer.');
    } catch (\TypeError $e) {
        if (!str_contains($e->getMessage(), 'Argument #1 ($locale) must be of type string, int given')) {
            throw $e;
        }
    }
}
try {
    $request->isMethod(method: 42);
    throw new \LogicException('A strict call accepted an integer HTTP method.');
} catch (\TypeError $e) {
    if (!str_contains($e->getMessage(), 'Argument #1 ($method) must be of type string, int given')) {
        throw $e;
    }
}
try {
    $request->hasSession(1);
    throw new \LogicException('A strict call accepted an integer session flag.');
} catch (\TypeError $e) {
    if (!str_contains($e->getMessage(), 'Argument #1 ($skipIfUninitialized) must be of type bool, int given')) {
        throw $e;
    }
}
foreach ([$request->headers, new \Symfony\Component\HttpFoundation\ResponseHeaderBag()] as $headers) {
    foreach (['hasCacheControlDirective', 'getCacheControlDirective'] as $method) {
        try {
            $headers->$method(42);
            throw new \LogicException('A strict call accepted an integer directive name.');
        } catch (\TypeError $e) {
            if (!str_contains($e->getMessage(), 'Argument #1 ($key) must be of type string, int given')) {
                throw $e;
            }
        }
    }
}
foreach (['getRequestFormat', 'getPreferredFormat'] as $method) {
    try {
        $request->$method(42);
        throw new \LogicException('A strict call accepted an integer.');
    } catch (\TypeError $e) {
        if (!str_contains($e->getMessage(), 'Argument #1 ($default) must be of type ?string, int given')) {
            throw $e;
        }
    }
}
foreach ([$request->attributes, $request->query] as $bag) {
    foreach (['get', 'has', 'all'] as $method) {
        try {
            $bag->$method(42);
            throw new \LogicException('A strict call accepted an integer key.');
        } catch (\TypeError $e) {
            $type = 'all' === $method ? '?string' : 'string';
            if (!str_contains($e->getMessage(), 'Argument #1 ($key) must be of type '.$type.', int given')) {
                throw $e;
            }
        }
    }
}
foreach ([[42, ''], ['key', 42]] as $index => $arguments) {
    try {
        $request->query->getString(...$arguments);
        throw new \LogicException('A strict call accepted an integer.');
    } catch (\TypeError $exception) {
        $parameter = $index ? '#2 ($default)' : '#1 ($key)';
        if (!str_contains($exception->getMessage(), 'Argument '.$parameter.' must be of type string, int given')) {
            throw $exception;
        }
    }
}
PHP

run_http_check "Locale declared after first use" php -n "${php_args[@]}" rust/integration/locale-dispatch.php "$backend" late
run_http_check "Locale namespace override" php -n "${php_args[@]}" rust/integration/locale-dispatch.php "$backend" override

# Exercise direct methods before preload switches to PHP traits. These
# tests only use in-memory sessions and can run before service setup.
run_http_check "Request sessions before preload" php "${php_args[@]}" rust/test-runtime/vendor/bin/phpunit \
    --no-configuration --bootstrap rust/test-runtime/vendor/autoload.php \
    --fail-on-empty-test-suite --fail-on-skipped --do-not-record-test-run-history --colors=never --log-events-text php://fd/3 \
    --fail-on-warning --fail-on-risky --fail-on-deprecation --fail-on-phpunit-deprecation \
    rust/tests/RequestSession{Boundary,Methods}Test.php rust/tests/RequestStackBoundaryTest.php rust/tests/Session{Access,Dispatch}Test.php

# The tracing JIT can change property dispatch after repeated calls.
jit_args=(-d opcache.jit_buffer_size=32M -d opcache.jit=tracing)
for binding in early late; do
    run_http_check "Expression matchers under JIT with $binding override" php -n "${php_args[@]}" "${jit_args[@]}" \
        rust/integration/matcher-reuse.php "$backend" "$binding"
    run_http_check "Preloaded expression matchers under JIT with $binding override" php -n "${php_args[@]}" "${jit_args[@]}" \
        -d "opcache.preload=$PWD/rust/integration/locale-preload.php" rust/integration/matcher-reuse.php "$backend" "$binding"
    run_http_check "Path matchers under JIT with $binding override" php -n "${php_args[@]}" "${jit_args[@]}" \
        rust/integration/path-match.php "$backend" "$binding"
    run_http_check "Preloaded path matchers under JIT with $binding override" php -n "${php_args[@]}" "${jit_args[@]}" \
        -d "opcache.preload=$PWD/rust/integration/locale-preload.php" rust/integration/path-match.php "$backend" "$binding"
    run_http_check "Cache targets under JIT with $binding override" php -n "${php_args[@]}" "${jit_args[@]}" \
        rust/integration/cache-target.php "$backend" "$binding"
    run_http_check "Preloaded cache targets under JIT with $binding override" php -n "${php_args[@]}" "${jit_args[@]}" \
        -d "opcache.preload=$PWD/src/Symfony/Component/HttpFoundation/TargetedCacheControl.php" rust/integration/cache-target.php "$backend" "$binding"
done
run_http_check "Request globals under JIT (early)" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-globals.php "$backend" early
run_http_check "Request globals under JIT (late)" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-globals.php "$backend" late
run_http_check "Request entity tags under JIT (early)" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-entity-tags.php "$backend" early
run_http_check "Request entity tags under JIT (late)" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-entity-tags.php "$backend" late
run_http_check "Request replacements under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-replacements.php "$backend"
run_http_check "Dispatch replay under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/dispatch-replay.php "$backend"
run_http_check "Event lookups under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/event-lookup.php "$backend"
run_http_check "Header maps under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/header-map.php "$backend"
run_http_check "Request data under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-data.php "$backend"
for phase in early array payload inherited partial malformed helper; do
    run_http_check "JSON scalar bindings ($phase) under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/scalar-functions.php "$backend" "$phase"
done
run_http_check "Dispatch cache under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/dispatch-cache.php "$backend"
run_http_check "Status hooks under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/status-hooks.php "$backend"
run_http_check "Listener reads under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/listener-reads.php "$backend"
run_http_check "JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/stack-methods-jit.php "$backend"
run_http_check "Stack readers under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/stack-reader.php "$backend"
run_http_check "Stack formats under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/stack-formats.php "$backend"
run_http_check "MIME registry under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/mime-registry.php "$backend"
run_http_check "Parameter reads under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/parameter-methods.php "$backend"
run_http_check "Parameter constructors under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/parameter-constructor.php "$backend"
run_http_check "String input under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/input-string.php "$backend"
run_http_check "Session reads under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/session-methods.php "$backend"
run_http_check "Session adapters under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/session-methods-preload.php "$backend"
run_http_check "Request session constructor under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/session-constructor.php "$backend" request
run_http_check "Stack session constructor under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/session-constructor.php "$backend" stack
run_http_check "Request readers under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-readers.php "$backend"
run_http_check "Accept lists under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/accept-list.php "$backend"
run_http_check "Limiter resets under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/limiter-reset.php "$backend"
for phase in early partial native fallback; do
    run_http_check "Accept functions ($phase) under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/accept-functions.php "$backend" "$phase"
done
run_http_check "Response status under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/response-assignment.php "$backend"
run_http_check "Initial headers under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/initial-headers.php "$backend"
run_http_check "URL parts under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/url-parts.php "$backend"
run_http_check "URL plans under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/url-plan.php "$backend"
if [[ $backend == rust ]]; then
    run_http_check "Sensitive traces under JIT" php -n "${php_args[@]}" "${jit_args[@]}" -d zend.exception_ignore_args=0 rust/integration/sensitive-traces.php
fi
run_http_check "Cache directives under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/cache-directives.php "$backend"
for map in raw computed; do
    run_http_check "Cache directive reads for $map headers under JIT" php -n "${php_args[@]}" "${jit_args[@]}" \
        rust/integration/cache-directive-reads.php "$backend" "$map"
done
run_http_check "Request formats under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-formats.php "$backend"
for phase in early plain suffix parameters all; do
    run_http_check "Request suffix ($phase) under JIT" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-suffix.php "$backend" "$phase"
done

# Run the same service-free suites before and after preload. The first run
# exercises internal methods when the release extension is loaded.
hf=src/Symfony/Component/HttpFoundation
run_http_phpunit() {
    run_http_check "$1" php "${php_args[@]}" rust/test-runtime/vendor/bin/phpunit \
        --configuration "$hf/phpunit.xml.dist" --bootstrap rust/test-runtime/vendor/autoload.php \
        --fail-on-empty-test-suite --fail-on-skipped --do-not-record-test-run-history --colors=never --log-events-text php://fd/3 \
        --display-phpunit-deprecations --fail-on-phpunit-deprecation \
        "$hf"/Tests/*ResponseTest.php "$hf"/Tests/Request{,Stack}Test.php "$hf"/Tests/RequestMatcher "$hf"/Tests/*BagTest.php \
        "$hf"/Tests/UriSignerTest.php \
        rust/tests/DirectRequestGlobalsTest.php rust/tests/RequestReplacementsTest.php rust/tests/RequestEntityTagsTest.php \
        rust/tests/ResponseStatusTest.php rust/tests/ResponseAssignmentTest.php rust/tests/RequestStackMethodsTest.php rust/tests/RequestStackPreloadTest.php rust/tests/RequestStackFormatsTest.php rust/tests/RequestMimeRegistryTest.php rust/tests/RequestLocaleDispatchTest.php rust/tests/RequestPreloadTest.php rust/tests/RequestPathSuffixTest.php \
        rust/tests/CacheControlMethodsTest.php rust/tests/RequestReadMethodsTest.php rust/tests/RequestAcceptListTest.php rust/tests/RequestLimiterResetTest.php rust/tests/RequestScalarBodyTest.php rust/tests/RequestIntegerBodyTest.php rust/tests/RequestSessionMethodsTest.php rust/tests/RequestSessionPreloadTest.php rust/tests/RequestSessionCallTest.php rust/tests/RequestBagCloneTest.php rust/tests/InputBagPlainWriteTest.php rust/tests/MatcherSingleRuleTest.php rust/tests/MatcherPairLifetimeTest.php \
        rust/tests/InputStringMethodsTest.php rust/tests/ParameterBagMethodsTest.php rust/tests/ParameterBagConstructorTest.php rust/tests/HeaderBagConstructorTest.php rust/tests/RequestBagArgumentsTest.php rust/tests/RequestFormatDispatchTest.php \
        rust/tests/{ParameterBag,FileBag,ServerBag,InputBag,HeaderBag,ResponseHeaderBag}BoundaryTest.php \
        rust/tests/{ResponseCache,TargetedCacheControl,ParameterBagFilter}BoundaryTest.php \
        rust/tests/{BagRead,CachePolicy,ParameterBagReferenceReturn,RequestFormClone}Test.php

    # Match the separate boundary runner and keep its strict PHPUnit flags.
    run_http_check "URI signer boundaries ${1#PHPUnit }" php "${php_args[@]}" rust/test-runtime/vendor/bin/phpunit \
        --no-configuration --bootstrap rust/test-runtime/vendor/autoload.php \
        --fail-on-empty-test-suite --fail-on-skipped --do-not-record-test-run-history --colors=never --log-events-text php://fd/3 \
        --fail-on-warning --fail-on-risky --fail-on-deprecation --fail-on-phpunit-deprecation \
        rust/tests/UriCanonicalTest.php rust/tests/UriSignerBoundaryTest.php
}
run_http_check "Routed controller before preload" php "${php_args[@]}" rust/integration/request-controller.php "$backend"
run_http_phpunit "PHPUnit before preload"

php_args+=(-d "opcache.preload=$PWD/rust/integration/locale-preload.php")
run_http_check "Request globals under JIT with preload (early)" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-globals.php "$backend" early
run_http_check "Request globals under JIT with preload (late)" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-globals.php "$backend" late
run_http_check "Request entity tags under JIT with preload (early)" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-entity-tags.php "$backend" early
run_http_check "Request entity tags under JIT with preload (late)" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-entity-tags.php "$backend" late
run_http_check "Request replacements under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-replacements.php "$backend"
run_http_check "Dispatch replay under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/dispatch-replay.php "$backend"
run_http_check "Event lookups under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/event-lookup.php "$backend"
run_http_check "Header maps under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/header-map.php "$backend"
run_http_check "Request data under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-data.php "$backend"
for phase in early array payload inherited partial malformed helper; do
    run_http_check "JSON scalar bindings ($phase) under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/scalar-functions.php "$backend" "$phase"
done
run_http_check "Dispatch cache under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/dispatch-cache.php "$backend"
run_http_check "Status hooks under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/status-hooks.php "$backend"
run_http_check "Listener reads under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/listener-reads.php "$backend"
run_http_check "JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/stack-methods-jit.php "$backend"
run_http_check "Stack readers under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/stack-reader.php "$backend"
run_http_check "Stack formats under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/stack-formats.php "$backend"
run_http_check "MIME registry under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/mime-registry.php "$backend"
run_http_check "Parameter reads under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/parameter-methods.php "$backend"
run_http_check "Parameter constructors under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/parameter-constructor.php "$backend"
run_http_check "String input under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/input-string.php "$backend"
run_http_check "Session reads under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/session-methods.php "$backend"
run_http_check "Session adapters under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/session-methods-preload.php "$backend"
run_http_check "Request session constructor under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/session-constructor.php "$backend" request
run_http_check "Stack session constructor under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/session-constructor.php "$backend" stack
run_http_check "Request readers under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-readers.php "$backend"
run_http_check "Accept lists under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/accept-list.php "$backend"
run_http_check "Limiter resets under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/limiter-reset.php "$backend"
for phase in early partial native fallback; do
    run_http_check "Accept functions ($phase) under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/accept-functions.php "$backend" "$phase"
done
run_http_check "Response status under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/response-assignment.php "$backend"
run_http_check "Initial headers under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/initial-headers.php "$backend"
run_http_check "URL parts under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/url-parts.php "$backend"
run_http_check "URL plans under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/url-plan.php "$backend"
if [[ $backend == rust ]]; then
    run_http_check "Sensitive traces under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" -d zend.exception_ignore_args=0 rust/integration/sensitive-traces.php
fi
run_http_check "Cache directives under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/cache-directives.php "$backend"
for map in raw computed; do
    run_http_check "Cache directive reads for $map headers under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" \
        rust/integration/cache-directive-reads.php "$backend" "$map"
done
run_http_check "Request formats under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-formats.php "$backend"
for phase in early plain suffix parameters all; do
    run_http_check "Request suffix ($phase) under JIT with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/request-suffix.php "$backend" "$phase"
done

run_http_check "Locale with preload" php -n "${php_args[@]}" "${jit_args[@]}" rust/integration/locale-dispatch.php "$backend" late

EXPECT_NATIVE=$# run_http_check "Preloaded classes and extension state" php "${php_args[@]}" -r '
    if ((bool) getenv("EXPECT_NATIVE") !== extension_loaded("symfony_rust")
        || !class_exists(Symfony\Component\HttpFoundation\RedirectResponse::class, false)
        || !class_exists(Symfony\Component\HttpFoundation\JsonResponse::class, false)
        || !class_exists(Symfony\Component\HttpFoundation\Request::class, false)
        || !class_exists(Symfony\Component\HttpFoundation\RequestStack::class, false)) {
        throw new RuntimeException("Unexpected extension or OPcache preload state.");
    }
    require "src/Symfony/Component/HttpFoundation/Internal/ResponseStatus.php";
    require "src/Symfony/Component/HttpFoundation/Internal/RequestStackMethods.php";
'

run_http_check "Routed controller with preload" php "${php_args[@]}" rust/integration/request-controller.php "$backend"
run_http_phpunit "PHPUnit with preload"
