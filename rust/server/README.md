# Application server

This experimental server keeps a booted Symfony kernel in memory and sends it one request after another. PHP-FPM builds a new kernel for every request. The server is a separate program: it needs neither the `symfony_rust` extension nor any change to Symfony, and works with both.

One Rust process owns the network. It hands complete requests to PHP CLI processes over private sockets and returns their responses. Only bytes cross that boundary.

## Run it

The application file returns the kernel:

```php
<?php // worker.php

use Symfony\Component\Dotenv\Dotenv;

require __DIR__.'/vendor/autoload.php';
(new Dotenv())->bootEnv(__DIR__.'/.env');

return new App\Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
```

Set `APP_ENV=prod` before the server starts. The server does not use `symfony/runtime`, so this file loads `.env` itself. Without that line, an application that reads a variable from `.env` answers with errors.

```sh
CC=/usr/bin/cc cargo build --release --locked --manifest-path rust/server/Cargo.toml
rust/server/target/release/symfony-server --listen unix:/run/app.sock --workers 8 worker.php
```

The [release archives](../PACKAGE.md#server) contain the same program. Load the extension with `--php-arg -d --php-arg extension=/path/to/symfony_rust.so`. `--help` lists the other options. Environment variables must be set before the server starts.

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

Requests from a Unix socket have the address `127.0.0.1`. Trust that proxy in Symfony with `framework.trusted_proxies: '127.0.0.1'` and the `x-forwarded-for`, `x-forwarded-host` and `x-forwarded-proto` headers. Do not expose the server itself to the Internet. The web server must be able to write to the socket: run both in one group and start the server with `umask 0007`.

## Behavior

- A worker that exits, throws outside the kernel or sends an invalid header produces a 502. A worker without a response after `--timeout` seconds, 30 by default, produces a 504. Another process replaces it in both cases. If every worker stays busy for that long, the answer is a 503.
- `kernel.terminate` runs after the client has its response and before the worker takes another request.
- Streamed responses are forwarded in blocks of 16 KiB, and server-sent events one by one. If the client leaves a stream, its worker is stopped and replaced. If a stream fails, the connection is cut so the client can tell.
- A response whose class overrides `sendContent()`, `getContent()`, `sendHeaders()` or `send()` is sent with these methods, as a stream. Streams have no `Content-Length`, and headers given to PHP's `header()` function instead of the response are not sent.
- SIGTERM and SIGINT stop new connections, then wait for responses and terminate listeners.
- Header names with an underscore and the `Proxy` header are dropped.

## Shared OPcache

With the `pcntl` and `posix` extensions, one PHP process forks the workers and they share its OPcache, as in PHP-FPM. It never loads the application. Without these extensions, if `disable_functions` contains `pcntl_fork`, or if the temporary directory cannot hold a socket, the server gives the reason at startup and every worker compiles the application for itself.

The first worker starts alone and fills the cache for the others. The forking process stops them all if the server disappears. It uses a private directory in the temporary directory and removes it when it stops. Another process takes its place if it dies. If the server is killed while `open_basedir` excludes the temporary directory, that directory remains.

The server sets `opcache.revalidate_freq` and `opcache.file_update_protection` to 0, so that a new worker loads the current files. Change them with `--php-arg`. OPcache compares times in seconds. If a file changes twice in one second and a worker loads the first version, the second one is ignored until the next change or restart. Restart the server after a deployment. With `opcache.validate_timestamps=0`, only a restart of the server loads new code. `opcache_reset()` also waits for that restart.

API Platform's demo ran with eight workers and 16 keep-alive connections on macOS arm64. The load generator, Redis and other programs shared the machine. The table gives the median requests per second over nine interleaved rounds of three seconds.

| PHP and setup | One item | 30 items |
| --- | ---: | ---: |
| 8.6.1, separate OPcaches | 4,356 | 430 |
| 8.6.1, shared OPcache | 5,213 | 695 |
| 8.6.1, FrankenPHP 1.14.3 in worker mode | 5,408 | 691 |
| 8.5.6 and the extension, separate OPcaches | 6,422 | 701 |
| 8.5.6, shared OPcache | 9,771 | 986 |
| 8.5.6 and the extension, shared OPcache | 10,522 | 986 |

The two groups ran one after the other under a different load, so they do not compare PHP versions. These figures precede the empty standard input of the workers and the two OPcache settings above. A later run with PHP 8.5.6 and the extension compared this version with the server before shared OPcache, as medians of nine alternating runs: 10,781 against 6,812 requests per second for one item, and 985 against 727 for the list. The two settings changed these results by about 1% or less. The first group kept 612 MB in memory with separate caches, 355 MB with a shared one and 173 MB with FrankenPHP, whose workers are threads.

## Routes in Rust

A few busy routes can be answered without PHP. This part is a first experiment. Create a program that depends on this crate and start it with the same options as `symfony-server`:

```rust
use symfony_server::{Server, hyper::Response};

fn main() -> std::process::ExitCode {
    Server::new()
        .get("/stock/{id}", async |call| {
            let id: u32 = call.parameter("id").parse().ok()?;
            Some(Response::new(format!("{id}").into()))
        })
        .run()
}
```

A handler that returns `None` passes the request to the PHP application, as do paths and methods without a route. A panic produces a 500 for that request only. The [example](examples/routes.rs) also reads a body.

These routes skip the whole kernel: no firewall, session, event listener, profiler or URL generation. Use them for public data, or return `None` when a request carries a cookie or an `Authorization` header. The first matching route wins, before any Symfony route. Parameters take a whole path segment. Responses are not stored in the shared cache.

### Database connections

A route must not block its thread: a slow query would stop other requests too. `Connections` keeps a limited number of connections and uses them on separate threads. It works with any library that blocks, for example `rusqlite`:

```rust
let database = Connections::new(8, || rusqlite::Connection::open("app.sqlite"));

Server::new().get("/votes/{id}", move |call| {
    let database = database.clone();
    async move {
        let id: i64 = call.parameter("id").parse().ok()?;
        let votes = database.run(move |connection| {
            connection.query_row("SELECT votes FROM posts WHERE id = ?", [id], |row| row.get::<_, i64>(0))
        });
        Some(Response::new(votes.await.ok()?.to_string().into()))
    }
})
```

A connection opens when it is first needed, and closes after an error or a panic. A query continues after its client has left or its route has timed out, so set a time limit in the database. Asynchronous libraries do not need this type.

The separate thread has a cost. With 32 connections on macOS arm64, a page of 20 SQLite rows reached 67,053 to 79,864 requests per second this way, and 103,172 to 112,194 with a query directly in the route. But when 32 clients requested a route that blocks for 200 ms, the median response of another route took 210 ms with direct calls, and less than 1 ms with `Connections`. Call a database directly only if every query is short.

### Checks

A check runs before each route added after it. It can read a token, pass a value to the route, refuse the request, or leave it to PHP:

```rust
Server::new()
    .check(async |mut call| {
        if call.headers.contains_key("cookie") {
            return Err(None); // PHP answers
        }
        match user(&call.headers) {
            Some(user) => call.set_parameter("user", user),
            None => return Err(Some(unauthorized())),
        }
        Ok(call)
    })
    .get("/stock/{id}", stock)
```

Checks do not read PHP sessions or the Symfony firewall. Leave requests that depend on them to PHP, as above. Compare secrets in constant time. The [example](examples/protected.rs) shows both features.

### Hidden Symfony routes

List the Symfony routes that a program hides before you deploy it. This command starts no server:

```sh
my-server --check-routes worker.php
```

```
GET /stock/{id}
  hides "stock_show" /stock/{id}, for example /stock/1
  hides "stock_admin" /stock/admin (GET)
```

The example is an address that both routes accept. "May hide" means that no example was found, but that the two paths can overlap. The command needs a kernel with a public `router` service, as FrameworkBundle provides. It succeeds even if routes are hidden, because replacing a Symfony route is often the goal. It does not know when a handler returns `None`, nor redirects for a trailing slash.

### Comparison with Laravel Rust

Both programs below returned the same bodies as the Symfony controllers. They ran on macOS arm64 with 32 connections, for five seconds in each of three rounds. The table shows medians.

| Page | Server | Requests/s | CPU per request |
| --- | --- | ---: | ---: |
| JSON, 167 bytes | Rust route | 83,351 | 15.8 µs |
| | Laravel Rust 0.5.0 | 103,436 | 30.6 µs |
| | Symfony controller, with the extension | 22,341 | 148.7 µs |
| 20 rows from SQLite | Rust route | 74,856 | 28.0 µs |
| | Laravel Rust 0.5.0 | 65,212 | 63.6 µs |
| | Symfony controller, with the extension | 21,530 | 172.3 µs |

The load generator shared the machine, and requests per second varied by up to 45% between rounds. The comparison favors the Rust route, which has no middleware and calls SQLite directly. Laravel Rust adds CORS, security headers and a request identifier, and uses its asynchronous database layer. It also used 16 to 26 MiB of memory, against 205 MiB here with ten PHP workers.

## Shared cache

`--cache <bytes>` keeps public responses in memory and answers without PHP. It is off by default and stores a response only if:

- the request is a GET without `Authorization` or `Range`;
- the status is 200, 301, 404 or 410;
- `Cache-Control` contains `s-maxage`, or `public` with `max-age`, and none of `private`, `no-store` and `no-cache`;
- it has no `Set-Cookie` header, is not streamed and does not use `Vary: *`.

The key contains the path, the query, the host and the forwarded host, port, prefix and scheme. Each combination of the `Vary` headers has its own copy. The server answers `If-None-Match` and `If-Modified-Since`. A successful POST, PUT, PATCH or DELETE drops the copies of the same address. The oldest entries leave first when the cache is full. There is no ESI or tag invalidation yet. Requests with `Cache-Control: no-cache` still get the stored copy, as with Symfony's `HttpCache`.

### Expired pages

When a stored page expires, one request replaces it. The others for the same page wait for that result instead of each taking a PHP worker. If the new response cannot be stored, they all go to PHP, and later requests no longer wait. A page seen for the first time is never shared this way, because it may be private.

Two `Cache-Control` directives allow an expired copy, unless `must-revalidate` or `proxy-revalidate` is present:

- `stale-while-revalidate=<seconds>` answers at once with the old copy during the replacement.
- `stale-if-error=<seconds>` answers with the old copy when PHP returns a 500, 502, 503 or 504, stops or takes too long.

```php
$response->setSharedMaxAge(60);
$response->setStaleWhileRevalidate(30);
$response->setStaleIfError(3600);
```

A page that takes 300 ms to build and expires every second was requested by 64 clients for ten seconds, with four workers on macOS arm64. Another client requested a different page that is not cached.

| Expired page | Built by PHP | Slowest response | Slowest response, other page |
| --- | ---: | ---: | ---: |
| Before | 129 times | 4,946 ms | 3,712 ms |
| One replacement | 8 times | 322 ms | 14 ms |
| With `stale-while-revalidate` | 8 times | 8 ms | 14 ms |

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

The [integration tests](tests/server.rs) start the real server and PHP workers with [a small kernel](tests/app.php). [Other tests](tests/workers.rs) stop the forking process, a stuck worker or the server itself.
