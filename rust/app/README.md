# Symfony-style JSON APIs in Rust, without PHP

This library writes a JSON API with the routes, the validation, the errors and
the security of Symfony, in a Rust program. There is no PHP in it: cargo builds
one executable.

**It cannot run an existing PHP application.** The controllers, the services and
the entities have to be written again in Rust. To make a PHP application faster,
use the [extension](../README.md), and the [server](../server/README.md) to
answer some of its routes in Rust. This is a first prototype.

## Use

```rust,no_run
use std::sync::Arc;
use symfony_app::http::{StatusCode, header::LOCATION};
use symfony_app::validator::{Count, Email, Length, NotBlank, Positive, Valid};
use symfony_app::{AccessToken, App, Error, MapRequestPayload, Path, Response, Route, Urls, User, hash_equals, payload};

payload! {
    struct Line {
        #[assert(NotBlank, Length::max(20))]
        sku: String,
        #[assert(Positive)]
        quantity: i64 = 1,
    }
}

payload! {
    struct Order {
        #[assert(NotBlank, Email)]
        email: String,
        #[assert(Valid, Count::min(1))]
        lines: Vec<Line>,
        note: Option<String>,
    }
}

struct Services; // The connections and the configuration.

async fn create(urls: Urls, MapRequestPayload(order): MapRequestPayload<Order>) -> Result<Response, Error> {
    let url = urls.generate("order", &[("id", &7)])?;
    Response::json(&order.lines.len())?.with_status(StatusCode::CREATED).with_header(LOCATION, &url)
}

async fn show(Path(id): Path<i64>) -> Result<Response, Error> {
    if id == 7 { Response::json(&id) } else { Err(Error::not_found()) }
}

async fn user(_: Arc<Services>, token: String) -> Result<Option<User>, Error> {
    Ok(hash_equals("secret", &token).then(|| User::new("ada", &["ROLE_API"])))
}

#[tokio::main]
async fn main() -> std::io::Result<()> {
    let app = App::new(Services)
        .firewall(AccessToken::new("/api", user).role("ROLE_API"))
        .route(Route::post("order_new", "/api/orders", create))
        .route(Route::get("order", "/api/orders/{id}", show).requirement("id", r"\d+"));
    let listener = tokio::net::TcpListener::bind("127.0.0.1:8000").await?;
    app.serve(listener, std::future::pending()).await;
    Ok(())
}
```

`examples/shop` is a complete example: `cargo run --release --example shop`.

| Symfony | Here |
| --- | --- |
| `#[Route]`, requirements, names, `generateUrl()` | `Route`, `requirement()`, `Urls` |
| `#[MapRequestPayload]`, `#[MapQueryString]` | the arguments of the same names |
| A class with promoted properties and constraints | `payload!` |
| Autowired services | `State<S>` |
| `$this->json()` | `Json(value)` or `Response::json()`, with serde |
| `HttpException`, `createNotFoundException()` | `Error` |
| `access_token` firewall, `access_control` | `AccessToken`, `CurrentUser` |
| `kernel.request`, `kernel.response`, `kernel.exception` | `on_request()`, `on_response()`, `on_exception()` |

A controller is an `async fn` with four arguments at most. It must not block its
thread. The constraints are `NotBlank`, `Email`, `Length`, `Count`, `Positive`,
`Range`, `Choice` and `Valid`; implement `Constraint` for another one.

## Same answers as Symfony

`tests/symfony.rs` sends the requests of `tests/cases.json` to the shop and to
more types. It compares the status, all the headers and each byte of the body
with `tests/responses.json`, that `tests/symfony/record.php` wrote with the
original Symfony. The differences are on purpose:

- **Every error is in JSON.** Without `Accept: application/json`, Symfony answers an
  unknown path or a wrong method with an HTML page, or with XML, CSV or YAML if the
  client prefers them. Here it is always `application/problem+json`. A redirection has no page, and its `Location` is a
  path instead of an absolute URL.
- **A type has its Rust name.** A message says `Line[]`, not `App\Dto\Line[]`.
- **A list has no keys.** An object sent in the place of a list is accepted, as in
  Symfony, but its keys are lost, also in the paths of the violations.
- **Some JSON is refused.** Symfony accepts 512 nested arrays, and reads `1e400` as an
  infinite number. Here more than 127 levels, or such a number, are a 400. `-0` is
  a float, not the integer `0`.
- **Every text is UTF-8.** The other bytes of a query string become `U+FFFD`, and a
  form with raw ones is a 400.
- **A path parameter `i64` is an integer.** Without a requirement, PHP also converts
  `1.5` and `1e3`.
- **`Urls` is always strict**, as Symfony is in debug mode: a wrong parameter is an
  error, not an empty URL. The names of the methods have a case: `get` is not `GET`.
- **An XML body is a 415**, as any other format that is not read.
- **The violations stop at about 4 MB** of answer. With 128 MiB, PHP fails before.

The server adds `content-length`, and `date` as PHP does. It has no `Server` nor
`X-Powered-By` header. It writes the names of the headers in lower case.

## Limits of the server

A body has 8 MiB at most (413). A client has 30 seconds to send its headers, also
between two requests, 60 seconds to send its body, and 30 seconds to continue to
read its responses. The body stays in memory, and reading 8 MiB of JSON can take
400 MiB for a moment. The number of connections and the time of a controller have
no limit: put a proxy in front, as for the [server](../server/README.md).

## What it shares with the extension

`shared/` compiles files of `rust/src` that do not need PHP, at the place where
they are: the strings of `json_encode()`, the e-mail addresses, the integers and
booleans of the arguments, and the encoding of the generated URLs. This is the
only crate with `unsafe` code: the library forbids it.

The routes use the `regex` crate. `rust/src/routing/program.rs` leaves the
subjects that are not ASCII, and the slow ones, to PCRE, which is not here.
The requirements have no assertion nor possessive quantifier: the application
panics when it starts, not later. The normalizers and the constraints of the
extension read PHP objects, so they are written again here.

## Measurements

31 December 2026, Apple M1 Max, macOS, PHP 8.5.6 with OPcache and without JIT. The
machine was busy: compare the columns, not the absolute values.

In memory, µs per request, 5th percentile (`examples/bench.rs`, and the same
measurement for the kernel of the PHP application):

| Request | Symfony | with the extension | this library |
| --- | ---: | ---: | ---: |
| List of 30 products | 570.9 | 59.3 | 5.04 |
| Product | 136.2 | 72.7 | 0.58 |
| New order, 201 | 175.7 | 57.1 | 1.21 |
| Invalid order, 422 | 207.3 | 120.7 | 2.67 |
| No token, 401 | 41.6 | 25.2 | 0.33 |
| Unknown product, 404 | 104.0 | 74.4 | 0.58 |

The PHP application reads its product in a file cache, and the Rust one makes it
in memory. A real application adds its database to each column.

On the local network (`benchmarks/network.py`): 16 connections, 4 threads or 4 PHP
workers, median of 5 rounds of 3 seconds. The witness is `examples/witness.rs`,
the same answers written by hand with hyper and serde. The processor time counts
the server only. The client shares the same processor, so it can limit the requests
per second of the last two columns: their processor time says more.

| Request | Symfony | with the extension | this library | witness |
| --- | ---: | ---: | ---: | ---: |
| List of 30, req/s | 3467 | 9990 | 72814 | 74621 |
| List of 30, µs of processor | 877.7 | 197.8 | 20.9 | 20.9 |
| List of 30, 99th percentile, µs | 6543 | 2567 | 508 | 506 |
| Product, req/s | 7087 | 9348 | 98128 | 98218 |
| Product, µs of processor | 341.9 | 228.3 | 12.6 | 11.0 |
| Product, 99th percentile, µs | 3435 | 2670 | 408 | 393 |
| New order, req/s | 7173 | 10987 | 88442 | 94603 |
| New order, µs of processor | 396.9 | 191.0 | 15.4 | 12.8 |
| New order, 99th percentile, µs | 3311 | 2400 | 424 | 380 |
| Invalid order, req/s | 6210 | 7995 | 82914 | 94967 |
| Invalid order, µs of processor | 466.5 | 319.5 | 19.2 | 12.6 |
| Invalid order, 99th percentile, µs | 3798 | 3368 | 443 | 373 |
| First answer after a start, ms | 220.6 | 221.4 | 6.3 | 6.0 |
| Resident memory after the load, MiB | 147.4 | 161.5 | 7.9 | 4.3 |

The memory of the PHP workers counts the shared OPcache several times. The witness
has a ready answer for the invalid order, so this line shows the validation too.
In memory, a request for the last of 300 routes with a parameter takes 1.5 µs,
and 0.3 µs if it is the only one: they are tried in turn.

Laravel Rust is not measured here, so nothing is claimed about it.

## What is missing

Other constraints, groups and translations; optional parameters, hosts and
conditions of routes; dates, enumerations and unions in a payload; XML, CSV and
multipart bodies; sessions and other authenticators; configuration files, logs,
commands and a database layer; TLS and HTTP/2, which a proxy can give.

## Checks

```console
$ cargo fmt --check && cargo clippy --workspace --all-targets -- -D warnings
$ cargo test --workspace
$ CACHE=/tmp/shop php tests/symfony/record.php <src of the original Symfony> <vendor/autoload.php> tests/cases.json tests/responses.json
```
