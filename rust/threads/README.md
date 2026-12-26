# Thread-safe PHP and FrankenPHP

FrankenPHP runs PHP in several threads of one process, so it needs a thread-safe PHP and an extension built for it. The [workflow](../../.github/workflows/rust-threads.yml) builds the extension for PHP 8.5 on Linux x86-64 and makes two checks:

- The project tests run with thread-safe PHP, with and without the extension.
- [check.py](check.py) sends 100,000 random requests to a [small Symfony application](app.php) in FrankenPHP, 32 at a time. Each response must equal the one of PHP alone. A thread starts its script again after 500 requests.

The application covers routes, URL generation, JSON, validation, events, the container and errors. Other components are only covered by the project tests, which use one thread at a time. The [package workflow](../PACKAGE.md) also runs the project tests with thread-safe PHP on arm64, and this check with the packaged extension on both architectures. No test covers it on macOS.

## Try it

Use the `zts` archive of a [release](../PACKAGE.md#install), or build the extension in the image of FrankenPHP with the commands of the workflow. Then load it with an INI file: the `php_ini` directive of the Caddyfile applies after PHP has loaded its extensions.

```sh
echo 'extension=/path/to/symfony_rust.so' > "$PHP_INI_DIR/conf.d/symfony_rust.ini"
```

## Speed

[benchmark.py](benchmark.py) compares FrankenPHP in worker mode with the [Rust server](../server/README.md). Both ran with the same PHP 8.5.14 on one GitHub runner with four virtual processors, with two PHP threads or processes and eight connections. These are the median requests per second of nine alternating rounds of two seconds:

| Response | FrankenPHP 1.14.3 | FrankenPHP and the extension | Rust server | Rust server and the extension |
| --- | ---: | ---: | ---: | ---: |
| 20 products | 4,844 | 12,834 | 4,638 | 12,735 |
| 1 product | 17,441 | 28,163 | 16,132 | 22,845 |
| New order (201) | 7,867 | 21,149 | 9,005 | 19,142 |

The application has no database and uses few services, so a real application gains less. The load generator shared the machine. Start the workflow by hand to measure again.
