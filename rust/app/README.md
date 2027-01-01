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
    let url = urls.generate("order", ("id", 7))?;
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
| `#[Route]`, requirements, names | `Route::get()`, `post()`, `put()`, `patch()`, `delete()`, `requirement()` |
| `generateUrl('list', ['page' => 2, 'sort' => 'name'])` | `urls.generate("list", (("page", 2), ("sort", "name")))` |
| `#[MapRequestPayload]`, `#[MapQueryString]` | the arguments of the same names |
| A class with promoted properties and constraints | `payload!` |
| Autowired services | `State<S>` |
| `$this->json()` | `Json(value)` or `Response::json()`, with serde |
| `\DateTimeImmutable`, `Uuid`, a backed enumeration | `DateTimeImmutable`, `Uuid`, `backed_enum!` |
| `HttpException`, `createNotFoundException()` | `Error` |
| `access_token` firewall, `access_control` | `AccessToken`, `CurrentUser` |
| `kernel.request`, `kernel.response`, `kernel.exception` | `on_request()`, `on_response()`, `on_exception()` |

A controller is an `async fn` with four arguments at most. It must not block its
thread.

The constraints are `NotNull`, `NotBlank`, `Email`, `Url`, `Uuid`, `Regex`, `Length`,
`Count`, `Positive`, `GreaterThan`, `GreaterThanOrEqual`, `LessThan`,
`LessThanOrEqual`, `Range`, `Choice` and `Valid`; implement `Constraint<T>` for
another one. A constraint on a type that it does not support does not compile. A
wrong expression panics when the application adds the route.

```rust
use symfony_app::validator::{GreaterThanOrEqual, Regex, Url};
use symfony_app::{DateTimeImmutable, Uuid, backed_enum, payload};

backed_enum! {
    enum Status: string { Draft = "draft", Published = "published" }
}

payload! {
    struct Article {
        id: Uuid,
        status: Status = Status::Draft,
        published_at: Option<DateTimeImmutable>,
        #[assert(Regex::new("/^[a-z-]+$/"))]
        slug: String,
        #[assert(Url::new().protocols(&["https"]))]
        source: Option<String>,
        #[assert(GreaterThanOrEqual::new(0))]
        price: i64 = 0,
    }
}
```

## Same answers as Symfony

`tests/symfony.rs` sends the requests of `tests/cases.json` to the shop and to
more types. It compares the status, all the headers and each byte of the body
with `tests/responses.json`, that `tests/symfony/record.php` wrote with the
original Symfony. The differences are on purpose:

- **Every error is in JSON.** Without `Accept: application/json`, Symfony answers an
  unknown path or a wrong method with an HTML page, or with XML, CSV or YAML if the
  client prefers them. Here it is always `application/problem+json`. A redirection
  has no page, and its `Location` is a path instead of an absolute URL.
- **A type has its Rust name.** A message says `Line[]`, not `App\Dto\Line[]`.
- **A list has no keys.** An object sent in the place of a list is accepted, as in
  Symfony, but its keys are lost, also in the paths of the violations.
- **A date has the format of ISO 8601**: `2026-01-31`, or `2026-01-31T09:30:00+01:00`
  with optional seconds, fraction and offset. Symfony gives the other texts to PHP,
  which reads "tomorrow" or the name of a time zone; it has deprecated this, and
  Symfony 9 will refuse even some of the formats that are accepted here. A date
  without an offset is in UTC, and not in the time zone of `php.ini`.
- **The expression of a `Regex` runs in the `regex` crate.** The ones with an
  assertion, a reference, a possessive quantifier, or another modifier than "i", "s",
  "u" and "D", panic when the application starts.
- **Some constraints accept fewer types.** With Symfony, `Regex` also reads a number, and
  `GreaterThan` also compares two dates or two texts. This does not compile here.
- **Every text is UTF-8.** The other bytes of a query string become `U+FFFD`, and a
  form with raw ones is a 400.
- **`Urls` is always strict**, as Symfony is in debug mode: a wrong parameter is an
  error, not an empty URL. A boolean is written `true` and not `1`. The names of the
  methods have a case: `get` is not `GET`.
- **An XML body is a 415**, as any other format that is not read.
- **The violations stop at about 4 MB** of answer. With 128 MiB, PHP fails before.

The server adds `content-length`, and `date` as PHP does. It has no `Server` nor
`X-Powered-By` header. It writes the names of the headers in lower case.

## Limits of the server

`App::serve()` has these limits. `App::serve_with(Limits { .. }, ..)` changes them.

| `Limits` | Default | After it |
| --- | ---: | --- |
| `connections` | 512 | The next clients wait |
| `head`: the first line and the headers | 64 KiB | 431 |
| `body` | 8 MiB | 413 |
| `bodies`: the ones of all the open requests | 64 MiB | 503 |
| `head_time`, also between two requests | 30 s | The connection closes |
| `body_time` | 60 s | 408 |
| `controller`, with the firewall and the listeners | 30 s | 503 |
| `reading`: a client that stops reading its responses | 30 s | The connection closes |
| `shutdown`: the open requests when the server stops | 30 s | The server stops |

A controller that is too slow is a 503, and not a 504: this is for a proxy that
waits for another server. The time limit stops a controller at its next `await`. It
cannot stop the one that blocks its thread.

The server counts the bytes of a body when they arrive, and not when the client
announces them. Reading JSON needs more memory for a moment: up to 6 times the size
of the body in the cases below, and 10 times if an object is sent in the place of a
list. So 64 MiB of bodies can take 640 MiB. The structures of the application are
not counted: a list of `{}`, 3 bytes each, makes as many structures if all their
properties are optional.

The largest resident memory of the shop with a body of 8 MiB (`benchmarks/memory.py`),
before and after JSON was read without a tree of values:

| Body | Before, MiB | Now, MiB |
| --- | ---: | ---: |
| No body | 4 | 4 |
| `[0],` repeated in a property that is ignored | 343 | 46 |
| `0,` repeated in the same place | 150 | 46 |
| Properties that are ignored | 97 | 35 |
| One text | 20 | 14 |
| Valid lines of an order | 120 | 42 |
| Invalid lines, 422 | 127 | 46 |
| Valid lines, in an object instead of a list | 119 | 77 |

## What it shares with the extension

`shared/` compiles files of `rust/src` that do not need PHP, at the place where
they are: the strings of `json_encode()`, the e-mail addresses, the texts of the
identifiers, the booleans, and the encoding of the generated URLs. This is the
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
conditions of routes; unions, time zones and other identifiers than `Uuid` in a
payload; dates in the comparisons; XML, CSV and
multipart bodies; sessions and other authenticators; configuration files, logs,
commands and a database layer; TLS and HTTP/2, which a proxy can give.

## Checks

```console
$ cargo fmt --check && cargo clippy --workspace --all-targets -- -D warnings
$ cargo test --workspace
$ CACHE=/tmp/shop php tests/symfony/record.php <src of the original Symfony> <vendor/autoload.php> tests/cases.json tests/responses.json
$ python3 tests/symfony/compare.py <src of the original Symfony> <vendor/autoload.php> --requests 10000 --seed 1
```

The last two commands need PHP, without the extension. `compare.py` sends random
requests to both, and compares the answers as `tests/symfony.rs` does. Another seed
gives other requests.
