# Application server

This experimental server keeps a booted Symfony kernel in memory and sends it one request after another. PHP-FPM builds a new kernel for every request. The server is a separate program: it needs neither the `symfony_rust` extension nor any change to Symfony, and works with both.

One Rust process owns the network. It hands complete requests to PHP CLI processes over private sockets and returns their responses. Only bytes cross that boundary.

## Run it

The application file returns the kernel:

```php
<?php // worker.php

require __DIR__.'/vendor/autoload.php';

return new App\Kernel('prod', false);
```

```sh
CC=/usr/bin/cc cargo build --release --locked --manifest-path rust/server/Cargo.toml
rust/server/target/release/symfony-server --listen unix:/run/app.sock --workers 8 worker.php
```

Load the extension with `--php-arg -d --php-arg extension=/path/to/libsymfony_rust.so`. `--help` lists the other options. Environment variables must be set before the server starts.

Put a web server in front for TLS, HTTP/2, static files and slow clients. With Caddy:

```
example.org {
    root * /srv/app/public
    @static {
        file
        not path */ *.php
    }
    handle @static {
        file_server
    }
    handle {
        reverse_proxy unix//run/app.sock
    }
}
```

The matcher keeps PHP sources and directories away from the file server.

Requests from a Unix socket have the address `127.0.0.1`. Trust that proxy in Symfony with `framework.trusted_proxies: '127.0.0.1'` and the `x-forwarded-for`, `x-forwarded-host` and `x-forwarded-proto` headers. Do not expose the server itself to the Internet.

## Behavior

- A worker that exits, throws outside the kernel or sends an invalid header produces a 502. A worker without a response after `--timeout` seconds produces a 504. Another process replaces it in both cases. If every worker stays busy for that long, the answer is a 503.
- `kernel.terminate` runs after the client has its response and before the worker takes another request.
- Streamed responses are forwarded in blocks of 16 KiB, and server-sent events one by one. If the client leaves a stream, its worker is stopped and replaced. If a stream fails, the connection is cut so the client can tell.
- SIGTERM and SIGINT stop new connections, then wait for responses and terminate listeners.
- Header names with an underscore and the `Proxy` header are dropped.

## Shared cache

`--cache <bytes>` keeps public responses in memory and answers without PHP. It is off by default and stores a response only if:

- the request is a GET without `Authorization` or `Range`;
- the status is 200, 301, 404 or 410;
- `Cache-Control` contains `s-maxage`, or `public` with `max-age`, and none of `private`, `no-store` and `no-cache`;
- it has no `Set-Cookie` header, is not streamed and does not use `Vary: *`.

The key contains the path, the query, the host and the forwarded host, port, prefix and scheme. Each combination of the `Vary` headers has its own copy. The server answers `If-None-Match` and `If-Modified-Since`. A successful POST, PUT, PATCH or DELETE drops the copies of the same address. The oldest entries leave first when the cache is full. There is no ESI, stale response, tag invalidation or request coalescing yet. Requests with `Cache-Control: no-cache` still get the stored copy, as with Symfony's `HttpCache`.

## Limits

- Forms and uploads are limited by `--max-body`, 8 MiB by default, and held in memory first. PHP's `max_file_uploads` applies. Uploads appear in `$request->files` but not in `$_FILES`, and `move_uploaded_file()` refuses them. Use `UploadedFile::move()`.
- The application must support long-running processes. Symfony resets its services between requests. Static state and connections opened by other code persist. `--max-requests` replaces workers regularly.
- A changed application needs a restart.
- The PHP SAPI is `cli`: `$_SERVER`, `$_GET`, `$_POST`, `$_COOKIE` and the request are filled, but `php://input`, `header()` and `setcookie()` have no effect on the response.

## Measurements

A FrameworkBundle application with one route returned a 167-byte JSON response. Four workers ran on macOS arm64 with PHP 8.5.6 and OPcache. ApacheBench used eight keep-alive connections for four seconds, twice per setup, on the same machine. The table shows the lower result. All responses were 200.

| Setup | Requests/s |
| --- | ---: |
| Caddy and PHP-FPM | 3,929 |
| Caddy and PHP-FPM, with the extension | 3,703 |
| Caddy and this server | 20,791 |
| Caddy and this server, with the extension | 22,356 |
| This server alone, with the extension | 30,203 |
| This server alone, cached 4 KB page | 107,715 |

The gain comes from skipping the kernel boot. An application that spends most of its time in a database gains less. These figures do not compare with [Laravel Rust](https://laravel.com/rust), which measures another application on other hardware.

A separate check sent 1,200 concurrent requests from 20 users to three workers, with and without the extension. No session reached another user.

## Tests

```sh
composer install --working-dir=rust/test-runtime
CC=/usr/bin/cc PHP=php cargo test --release --locked --manifest-path rust/server/Cargo.toml
```

The [integration tests](tests/server.rs) start the real server and PHP workers with [a small kernel](tests/app.php).
