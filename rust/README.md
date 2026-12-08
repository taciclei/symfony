# Symfony Rust core

This project replaces Symfony internals one component at a time with a PHP extension written in Rust.
Applications keep the Symfony PHP API, and Doctrine, Twig and other external libraries remain PHP dependencies.

The reference is the exact `8.3` fork commit in [baseline.json](baseline.json).
The earlier proposed `7.4` target is superseded: implementations must pass the tests already present in this fork, without changing those tests.

## Current implementation

The first slice replaces `EventDispatcher::callListeners()` when the `symfony_rust` extension is loaded.
The native loop calls PHP listeners, respects propagation stops, preserves argument references and exceptions, and supports arrays and traversable objects.
The original PHP path remains available when the extension is not loaded, so both backends can run the same suite.
Once the native backend is selected, this loop does not fall back to PHP on an error.

**EventDispatcher is still being ported.** Listener registration, sorting, lazy listeners, subscriber handling, compiled and scoped dispatchers, debugging and compiler passes still contain PHP logic.
No other component has been replaced, and no performance gain is claimed.
The next work remains inside EventDispatcher; see [DEVELOPMENT_PLAN.md](DEVELOPMENT_PLAN.md).

## Build

The initial test runtime uses PHP 8.5, matching the local validation environment, and Rust 1.98 or newer.
Install matching PHP development headers, `php-config`, Composer, Python 3.9 or newer and libclang.
The library must be built for the PHP binary that will load it.

From the repository root:

```sh
composer install --working-dir=rust/test-runtime --no-interaction
CC=/usr/bin/cc PHP_CONFIG="$(command -v php-config)" cargo build --manifest-path rust/Cargo.toml --locked
```

The build produces `rust/target/debug/libsymfony_rust.so` on Linux or `rust/target/debug/libsymfony_rust.dylib` on macOS.
It does not install or enable the extension in the system PHP configuration.

## Validate

```sh
python3 rust/tools/test-event-dispatcher.py --extension rust/target/debug/libsymfony_rust.so
```

On macOS, use the `.dylib` path instead.
Use `--php /absolute/path/to/php` if PHP is not on PATH.

The command:

1. Verifies all existing test files, fixtures, PHPUnit configurations and Git attribute files against the reference commit.
2. Refuses a PHP baseline that already has the extension loaded, or a native run where the extension failed to load.
3. Runs the entire original EventDispatcher suite and XML configuration, without a test filter or excluded group.
4. Runs additional boundary tests from `rust/tests/`, separately from the original suite.
5. Rejects empty suites, skipped tests, warnings, failures and mismatched test identities or assertion counts.
6. Verifies the protected files again after execution.

JUnit reports are written under ignored `rust/reports/`.
The tests load the source components from this checkout; Composer supplies only the test runner and required external dependencies.
The native boundary test also checks the listener's call stack, so loading an unused extension cannot produce a successful native validation.

```sh
python3 rust/tools/check-tests.py
python3 -m unittest discover -s rust/tests -p 'test_*.py' -v
CC=/usr/bin/cc cargo fmt --manifest-path rust/Cargo.toml --check
CC=/usr/bin/cc PHP_CONFIG="$(command -v php-config)" cargo clippy --manifest-path rust/Cargo.toml --locked -- -D warnings
```

The integrity check accounts for the checkout filters declared by the unchanged `.gitattributes` files, including the fixture intentionally checked out with CRLF line endings.
It does not edit any protected file.

## Recorded local checks

On macOS ARM64, PHP 8.5.6 and PHPUnit 13.5.1:

| Check | Result |
| --- | --- |
| Original PHP EventDispatcher suite | 288 tests, 636 assertions |
| Same suite with the native listener loop | 288 tests, 636 assertions |
| Additional boundary suite, each backend | 15 tests, 20 assertions |
| Protected upstream files | 8,825 unchanged |
| Empty native loop before implementation | 31 original tests failed |

The empty-loop run verified that the existing suite exercises the native replacement.
Boundary tests cover binary event names, exception identity, lazy iteration, iterator destruction, reentrant dispatch and reference arguments.
The Linux workflow is provided separately; local macOS results do not establish Linux, FPM, ZTS, Windows or other PHP-version support.

## Compatibility policy

Existing tests and their fixtures are immutable throughout the port.
Do not delete a test, change an expectation, add a skip or change a suite configuration to accommodate native behavior.
Fix the implementation or its dependency setup instead.
Add native-specific tests only under `rust/tests/`.
Run other components' complete suites separately when the port reaches their dependencies; do not run the whole monorepo in one command.

Changes to the reference version are a separate migration with a reviewed test inventory.
Do not advance the reference commit to conceal a test change.
