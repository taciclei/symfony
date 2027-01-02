# Symfony-style JSON APIs in Rust, without PHP

This library writes a JSON API with the routes, the validation, the errors and
the security of Symfony, in a Rust program. There is no PHP in it: cargo builds
one executable.

**It cannot run an existing PHP application.** The controllers, the services and
the entities have to be written again in Rust. To make a PHP application faster,
use the [extension](../README.md), and the [server](../server/README.md) to
answer some of its routes in Rust.

**This is an experimental prototype, not ready for production.** It is not on
crates.io, and its API can change at any time.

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
`examples/shop_sqlite` is the same API with a database. SQLite blocks its thread, so
`store.rs` gives a thread to each connection, away from the threads of the network.
`examples/shop_mysql` is the same API with MariaDB, on the network.

| Symfony | Here |
| --- | --- |
| `#[Route]`, requirements, names | `Route::get()`, `post()`, `put()`, `patch()`, `delete()`, `requirement()` |
| `generateUrl('list', ['page' => 2, 'sort' => 'name'])` | `urls.generate("list", (("page", 2), ("sort", "name")))` |
| `#[Route(defaults: ['page' => 1])]`, and a null default value | `default("page", 1)`, `optional("page")` |
| `#[MapRequestPayload]`, `#[MapQueryString]` | the arguments of the same names |
| `validationGroups: ['create']` of these two | `validation_groups(&["create"])` of the route |
| `#[NotBlank(groups: ['create'])]` | `Groups(&["create"], NotBlank)` |
| A class with promoted properties and constraints | `payload!` |
| Autowired services | `State<S>` |
| `$this->json()` | `Json(value)` or `Response::json()`, with serde |
| `\DateTimeImmutable`, `Uuid`, a backed enumeration | `DateTimeImmutable`, `Uuid`, `backed_enum!` |
| `HttpException`, `createNotFoundException()` | `Error` |
| `access_token` firewall, `access_control` | `AccessToken`, `CurrentUser` |
| `kernel.request`, `kernel.response`, `kernel.exception` | `on_request()`, `on_response()`, `on_exception()` |

A controller is an `async fn` with four arguments at most. It must not block its
thread.

The constraints are `NotNull`, `NotBlank`, `IsTrue`, `IsFalse`, `Email`, `Url`, `Uuid`,
`Ip`, `Date`, `Time`, `DateTime`, `Regex`, `Length`, `Count`, `Unique`, `All`,
`EqualTo`, `NotEqualTo`, `GreaterThan`, `GreaterThanOrEqual`, `LessThan`,
`LessThanOrEqual`, `Positive`, `PositiveOrZero`, `Negative`, `NegativeOrZero`, `Range`,
`DivisibleBy`, `Choice` and `Valid`; implement `Constraint<T>` for another one. A constraint on a type that it does not support does not compile. A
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

The comparisons also read dates and texts. `All` looks at each value of a list, and
`Groups` keeps a constraint for some validation groups. With several constraints, both
take a tuple:

```rust
use symfony_app::validator::{All, GreaterThan, Groups, Length, LessThan, NotBlank, Unique};
use symfony_app::{App, DateTimeImmutable, Json, MapRequestPayload, Path, Route, payload};

payload! {
    struct Event {
        #[assert(Length::max(100), Groups(&["publish"], NotBlank))]
        title: String = String::new(),
        #[assert(GreaterThan::new("today"), LessThan::new("2030-01-01"))]
        starts_at: Option<DateTimeImmutable>,
        #[assert(Unique, All((NotBlank, Length::max(20))))]
        tags: Vec<String> = Vec::new(),
    }
}

async fn publish(MapRequestPayload(event): MapRequestPayload<Event>) -> Json<String> {
    Json(event.title)
}

let app = App::new(())
    // "/events" is the first page, and so is the URL of this route without a page.
    .route(Route::get("events", "/events/{page}", async |Path(page): Path<i64>| Json(page)).default("page", 1))
    .route(Route::post("publish", "/events", publish).validation_groups(&["Default", "publish"]));
```

As in Symfony, a constraint without groups is in "Default" and in the group that has the
name of its structure, and a route without groups validates "Default".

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
  "u" and "D", panic when the application starts. So do `[[:alpha:]]` and the others
  of this kind with "u", because PHP gives them more characters. An alphabet such as
  `\p{Greek}` has a few characters less than with PHP.
- **Some constraints accept fewer types.** With Symfony, `Regex` also reads a number, and
  `GreaterThan` also compares a text with a number. This does not compile here.
- **A date of a constraint is in ISO 8601 too**, or it is "now" or "today". Another text,
  such as "+1 week", panics when the application starts. "today" is midnight in UTC. The
  messages write a date as PHP does with `intl` and the locale "en": `Jan 31, 2026, 9:30 AM`.
  Without `intl`, Symfony has another format. It answers 500 instead of writing the year
  10000.
- **`DateTime` reads the letters `d`, `j`, `m`, `n`, `Y`, `H`, `G`, `i` and `s`**, and `Ip` has the
  versions 4, 6, all, and the same ones with public addresses only. Another format panics
  when the application starts.
- **The validation groups belong to the route**: its body and its query string have the same
  ones. `Groups` is around `All`, and not inside. A property has one `Valid` at most. A wrong
  place panics when the application starts.
- **`default()` and `optional()` are only for the parameters of the path**, and the path does not
  read `{page?1}` nor `{page<\d+>}`: this panics when the application starts.
- **Every text is UTF-8.** The other bytes of a query string become `U+FFFD`, and a
  form with raw ones is a 400.
- **`Urls` is always strict**, as Symfony is in debug mode: a wrong parameter is an
  error, not an empty URL. A boolean is written `true` and not `1`. The names of the
  methods have a case: `get` is not `GET`.
- **An XML body is a 415**, as any other format that is not read.
- **The violations of a list stop at about 4 MB** of answer. With 128 MiB, PHP fails
  before.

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
| `values`: the lists and the texts made from a body | 128 MiB | 413 |
| `all_values`: the ones of all the open requests | 256 MiB | 503 |
| `responses`: the ones that the clients have not read | 128 MiB | The slowest connections close |
| `head_time`, also between two requests | 30 s | The connection closes |
| `body_time` | 60 s | 408 |
| `controller`, with the firewall and the listeners | 30 s | 503 |
| `reading`: a client that stops reading its responses | 30 s | The connection closes |
| `shutdown`: the open requests when the server stops | 30 s | The server stops |

A controller that is too slow is a 503, and not a 504: this is for a proxy that
waits for another server. The time limit stops a controller at its next `await`. It
cannot stop the one that blocks its thread, nor a query that already runs on another
one. So the query has to look: `examples/shop_sqlite` cancels an order if its request
has ended before the commit, because of the time limit or because the client left. An
order can still be saved after its 503 if the limit falls during the commit itself.

The server counts the bytes of a body when they arrive, and not when the client
announces them. It also counts the lists and the texts of the structures before it
makes them: in a structure with four optional texts, each `{}` of a list takes 96 bytes
instead of 3. The first 16 KiB of each request are not counted, so a small request
does not depend on the large ones. The default values, the escaped names of an object
and the size that a text had with its escape sequences count too. With its
`memory_limit` of 128 MiB, Symfony fails before these limits: with 3 MiB of order lines,
or 2 MiB of `{}`.

A validation error repeats the wrong text, so it can take three times the size of the
body. From 16 KiB, it counts in `all_values` until the client has read it. Without this,
400 clients that send 140 KiB each and read nothing take 1428 MiB; here, the first 75
have their error 422, the others a 503, and the server takes 538 MiB.

The responses of the controllers count in `responses` from 16 KiB each, until the system
has taken their last byte. A new one is never refused: its controller has done its work,
and after a new order, a 503 would tell the client to send it again. So the server closes
other connections, the ones whose response had the fewest bytes per second since its
start. Such a client has the right status, then a body that is shorter than its
`content-length`, as after `reading`. **A client that reads can also lose its connection**,
if it is among the slowest ones when the clients together read too much. A response that is
larger than `responses` still goes out, and closes the other large ones.

Clients that ask for a large response and read only its status (`benchmarks/unread.py`
with `examples/lists.rs`), and the largest resident memory of the server:

| Clients and response | Before, MiB | Now, MiB | Connections closed |
| --- | ---: | ---: | ---: |
| 100 clients, 8 MiB | 818 | 142 | 85 |
| 200 clients, 4 MiB | 819 | 139 | 169 |
| 400 clients, 1 MiB | 422 | 140 | 273 |
| 500 clients, 15 KiB | 4 | 4 | 0 |

This is with `MallocLargeCache=0`. Without it, the allocator of macOS keeps memory that
the server has given back: 657 MiB on the first line, and 658 with 300 clients. On Linux,
the first two lines gave at most 158 and 240 MiB with the same connections closed, and the
last two 15 and 12 MiB with none closed. While these silent clients arrived, 10 or 33 per second with 8 MiB each,
a client that read at 5 MB/s or more lost nothing. One at 1 MB/s kept its four
responses in the first case, and lost its three ones in the second.

What is not counted: the places of the values in the JSON text, up to 6 times the size
of the body, while one thread of the network reads it; the table of `Unique`, about 30
MiB for a list of a million numbers, also if `Count` refuses it; the memory that the
controllers take, also for a response that they have not returned yet; the responses
that the application also keeps, such as a cache, or that it makes with
`Bytes::from_owner()`; the ones below 16 KiB, one for each connection; and the part of a
response that the system has in its own buffers. Lower `connections` and `body` on a
small machine.

The largest resident memory with bodies of 8 MiB (`benchmarks/memory.py`), for the shop,
then for `examples/lists.rs`, whose lists take more memory than their JSON. "Before" is
without the limits of the values:

| Body | One, before, MiB | One, MiB | 8 at once, before | 8 at once |
| --- | ---: | ---: | ---: | ---: |
| No body | 4 | 4 | | |
| `[0],` repeated in a property that is ignored | 46 | 46 | 179 | 182 |
| `0,` repeated in the same place | 46 | 46 | 178 | 180 |
| Properties that are ignored | 35 | 35 | 251 | 245 |
| One text | 14 | 14 | 83 | 81 |
| Valid lines of an order | 43 | 44 | 309 | 310 |
| Invalid lines, 422 | 48 | 47 | 329 | 326 |
| Valid lines, in an object instead of a list | 79 | 77 | 506 | 497 |
| `{},` in a list of structures | 291 | 132, 413 | 2305 | 567, 413 and 503 |
| `{"sku":"a"},` in the same list | 104 | 105 | 730 | 413, 2 accepted |
| `"a",` in a list of texts | 109 | 109 | 721 | 360, 503 |
| `[0],` in a list of lists | 157 | 157 | 1046 | 445, 503 |
| `"1000000":{},` in an object instead of a list | 173 | 163, 413 | 1353 | 647, 413 and 503 |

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

This repository has no measurement of Laravel Rust that a reader can run again, so
nothing is claimed about it.

### With a database

1 January 2027, the same machine, still busy, and the same rules as on the local
network above: 16 connections, 4 threads or 4 PHP workers, median of 5 rounds. The
products and the orders are in a file of SQLite 3.55.0. An order is one transaction
with four rows. Everywhere: the same compiled SQLite, schema, SQL and settings (WAL,
`synchronous = NORMAL`), and prepared statements that stay from one request to the
next. PHP uses PDO without Doctrine, in `benchmarks/symfony`. The witness is
`examples/witness_sqlite.rs`, and it shares the queries of the library.

| Request | Symfony | with the extension | this library | witness |
| --- | ---: | ---: | ---: | ---: |
| List of 30, req/s | 5364 | 18127 | 64267 | 67246 |
| List of 30, µs of processor | 768.7 | 232.3 | 100.1 | 93.9 |
| of which in SQLite, µs | 53 (7%) | 37 (16%) | 49 (49%) | 47 (51%) |
| List of 30, 99th percentile, µs | 3236 | 1019 | 407 | 383 |
| Product, req/s | 19983 | 30899 | 111514 | 116919 |
| Product, µs of processor | 211.1 | 137.2 | 42.0 | 38.0 |
| of which in SQLite, µs | 11 (5%) | 9 (7%) | 11 (27%) | 12 (31%) |
| Product, 99th percentile, µs | 908 | 621 | 248 | 236 |
| New order, req/s | 7759 | 9476 | 39113 | 40165 |
| New order, µs of processor | 326.3 | 182.2 | 52.2 | 46.0 |
| of which in SQLite, µs | 83 (25%) | 54 (30%) | 30 (57%) | 29 (64%) |
| New order, 99th percentile, µs | 5568 | 5416 | 1468 | 1442 |
| Invalid order, req/s | 12879 | 18574 | 145167 | 151165 |
| Invalid order, µs of processor | 329.9 | 230.9 | 22.0 | 17.7 |
| Invalid order, 99th percentile, µs | 1404 | 995 | 191 | 182 |

With the queries, a request takes 5 to 8 times less processor than with Symfony, and
2 to 4 times less than with the extension. Without a database, it was 26 to 42 times and
10 to 18 times for the same valid requests: most of the large numbers above come from
requests that do almost nothing. The invalid order does not use the database.

**SQLite is a file on the same machine. A database on the network makes the
difference smaller again**, as the next section shows.

What else these numbers depend on:

- **The thread of the queries.** A query leaves the threads of the network and comes
  back, which costs more than the query of one product. With a thread for each
  connection, a product takes 42 µs of processor, against 72 on the blocking threads of
  Tokio, and about 29 directly on the threads of the network. But then a slow query
  stops the other requests. With only one client, there is no difference between the
  first two: 48 and 47 µs for an answer.
- **The options of SQLite.** It counts its memory under one lock for the whole program,
  which stops the threads of Rust and not the processes of PHP. `.cargo/config.toml`
  removes these counters, and an application has to copy this option. With the SQLite of
  Homebrew, which has them, the list falls to 11208 requests per second and 308.0 µs here,
  **behind the extension**: 17816 and 236.6 µs.
- **The writer.** SQLite writes one transaction at a time. In Rust, the orders share one
  connection and wait in a queue. The PHP processes sleep until the file is free,
  which makes a part of their 99th percentile.

The part of SQLite comes from samples of the stacks in one more round, so it is less
precise than the rest: a few hundred samples for some lines. It includes the reads and
the writes of the file, and not the code of PDO or `rusqlite`.

### With a database on the network

1 January 2027, the same machine, MariaDB 11.8.2 and `benchmarks/mysql.py`. The database
runs on this machine too. A small relay, `examples/relay.rs`, gives its answers later, as a
longer network does: a round trip takes 0.02 ms without it, then about 0.6 ms and 2.2 ms.
These are the three distances below. Both sides send exactly the same commands, which the
log of the database confirms: one for a list or a product, and six for an order (the start of
the transaction, four rows, and the commit). The answers have the same rows, but PHP also
receives the names of the columns each time, about 500 bytes. Everywhere: TCP without TLS,
connections that stay open, statements prepared by the server, `REPEATABLE READ`, and a log
that InnoDB writes at each commit and flushes each second. PHP uses PDO, without Doctrine.

**With as many connections to the database, the requests per second of an order or a product
become almost the same when the database is far.** Here, 16 clients, and 16 PHP workers or
16 connections for the 4 threads of the library; median of 5 rounds:

| Request | Round trip | Symfony, req/s | extension | library | Symfony, median ms | extension | library | Symfony, 99th | extension | library |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| List of 30 | 0.02 ms | 8780 | 17889 | 23070 | 1.45 | 0.84 | 0.67 | 4.83 | 1.93 | 1.28 |
| | 0.6 ms | 7399 | 13815 | 17346 | 2.06 | 1.14 | 0.91 | 4.00 | 1.54 | 1.22 |
| | 2.2 ms | 4482 | 6393 | 6956 | 3.62 | 2.48 | 2.29 | 4.60 | 2.85 | 2.50 |
| Product | 0.02 ms | 26871 | 34484 | 60989 | 0.57 | 0.45 | 0.25 | 1.15 | 0.80 | 0.41 |
| | 0.6 ms | 16062 | 18077 | 22307 | 0.98 | 0.87 | 0.71 | 1.33 | 1.14 | 0.85 |
| | 2.2 ms | 6465 | 6619 | 6823 | 2.47 | 2.43 | 2.35 | 2.78 | 2.65 | 2.51 |
| New order | 0.02 ms | 12182 | 14531 | 17089 | 1.20 | 1.06 | 0.92 | 4.35 | 2.01 | 1.32 |
| | 0.6 ms | 3829 | 3998 | 4201 | 4.15 | 3.97 | 3.78 | 4.72 | 4.47 | 4.27 |
| | 2.2 ms | 1156 | 1168 | 1180 | 13.80 | 13.66 | 13.49 | 15.15 | 14.44 | 14.50 |
| Invalid order | no query | 23968 | 33979 | 145003 | 0.58 | 0.42 | 0.11 | 1.88 | 1.14 | 0.20 |

What a user of the API would see:

- **Nothing, for a new order with a far database**: 2% more requests per second than
  Symfony at 2.2 ms, and 10% at 0.6 ms. The order waits six times for the network, and
  the language does not change that. Fewer round trips would.
- **Almost nothing, for one product at 2.2 ms**: 6% more requests per second, and 0.1 ms less.
- The list keeps a difference with Symfony, 1.6 times at 2.2 ms, because Symfony takes 0.9 ms of
  processor to write it. **With the extension, this difference is only 9%.**

The processor time of the server does not depend on the distance, so it keeps its difference.
It matters for the size of the machine, and not for the time of one answer. The last column
is the processor time of MariaDB for the same request to the library: it is as large as the one
of the library, or larger. In µs, at 0.02, 0.6 and 2.2 ms:

| Request | Symfony | with the extension | this library | MariaDB |
| --- | ---: | ---: | ---: | ---: |
| List of 30 | 910, 947, 859 | 257, 273, 238 | 79, 87, 67 | 288, 177, 126 |
| Product | 256, 260, 236 | 170, 175, 161 | 46, 43, 41 | 54, 45, 42 |
| New order | 473, 439, 414 | 313, 287, 271 | 141, 131, 135 | 227, 164, 152 |
| Invalid order | 359, 363, 357 | 248, 248, 242 | 22, 22, 22 | 0 |

So an order takes 3 times less processor than with Symfony, and 2 times less than with the
extension.

**The number of connections decides the rest.** A PHP worker waits with its query, so more
requests at the same time need more workers, and their memory. At 2.2 ms, with 16 clients for
the first line and 64 for the others:

| Workers or connections | Product, req/s: Symfony | extension | library | Order, req/s: Symfony | extension | library | Memory, MiB: Symfony | extension | library |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 4 | 1650 | 1678 | 1754 | 291 | 294 | 295 | 133 | 146 | 9 |
| 16 | 6581 | 6792 | 7056 | 1167 | 1181 | 1190 | 400 | 448 | 118 |
| 64 | 19763 | 23527 | 28257 | 4696 | 4784 | 4915 | 1415 | 1628 | 79 |

On each line, the orders are the same: this library is not faster with 4 connections than PHP with 4
workers, and 16 workers do 4 times more than it. It can have 64 connections without 64
processes, and that is its advantage here. The memory of the PHP workers counts the shared
OPcache several times. The one of the library was 9 to 118 MiB in all these measurements:
after many invalid orders, macOS still counts pages that the program has freed, and only
0.2 MiB was really allocated.

The requests without a query do not wait for the ones that have one. This is the median time of
an invalid order, in ms, from four more clients, while the others send valid orders at 2.2 ms:

| Other clients, workers or connections | Symfony | with the extension | this library |
| --- | ---: | ---: | ---: |
| 16, 4 | 45.9 | 50.4 | 0.06 |
| 16, 16 | 1.5 | 1.2 | 0.06 |
| 64, 16 | 42.0 | 41.4 | 0.06 |
| 64, 64 | 0.9 | 0.7 | 0.08 |

With enough PHP workers, this difference is under 2 ms too.

What these numbers do not say:

- The database, the relay, the clients and the servers share 10 cores. At 0.02 ms they
  compete for them, so the processor time is safer than the requests per second.
- The relay adds a fixed delay. A real network also varies, loses packets and encrypts. The
  relay alone passes about 69000 round trips per second with 64 connections. The orders of
  the library with 64 connections at 0.6 ms need 63000 of them, so this case was measured
  but is not in the tables: the relay limits it.
- With `innodb_flush_log_at_trx_commit = 1` (`--durable`), the orders at 0.02 ms were not
  clearly slower: 11643, 13659 and 16799 per second. macOS does not wait for the disk in
  `fsync()`. A server that does makes the difference smaller again.
- The driver is [`mysql_async`](https://crates.io/crates/mysql_async), under the MIT or the
  Apache 2.0 license, because a connection that waits for the network then needs no thread.
  A blocking driver with its threads, as in `examples/shop_sqlite`, was not measured. If a
  request ends before its query, this driver closes the connection, so the next request has to
  open another one.

### On Linux

2 January 2027, a machine of GitHub Actions with 4 cores of an AMD EPYC 7763, Ubuntu 24.04 and
PHP 8.5.14, with `benchmarks/sqlite.py`, `benchmarks/mysql.py` and 5 rounds. First, 10000 random
requests with SQLite and 10000 with MariaDB gave the same answers and the same rows as
Symfony. All the tests passed.

With SQLite, µs of processor per request:

| Request | Clients | Symfony | with the extension | this library | witness |
| --- | ---: | ---: | ---: | ---: | ---: |
| List of 30 | 1 | 1319 | 475 | 223 | 212 |
| | 16 | 1999 | 627 | 220 | 210 |
| Product | 1 | 442 | 321 | 103 | 93 |
| | 16 | 570 | 385 | 42 | 38 |
| New order | 1 | 632 | 406 | 120 | 108 |
| | 16 | 886 | 553 | 82 | 79 |
| Invalid order | 1 | 696 | 512 | 51 | 38 |
| | 16 | 892 | 628 | 31 | 18 |

**The difference depends on the load.** For one product, this library takes 4 times less
processor than Symfony with one client, and 14 times less with 16. With 16 clients, a thread
of the library answers several requests each time that it wakes up, and a PHP worker only one.
With one client, nobody can do that, so the first line of each request is the fair one for a
quiet server.

With MariaDB, 16 clients, and 16 PHP workers or 16 connections, requests per second:

| Request | Round trip added | Symfony | with the extension | this library |
| --- | ---: | ---: | ---: | ---: |
| List of 30 | none | 1219 | 2246 | 3178 |
| | 2 ms | 1084 | 1902 | 2535 |
| Product | none | 4971 | 6590 | 16870 |
| | 2 ms | 3491 | 4401 | 6008 |
| New order | none | 2709 | 3903 | 7565 |
| | 2 ms | 1052 | 1141 | 1142 |

**A new order with a far database is 9% faster than with Symfony, and not faster than with the
extension.** For a product at the same distance, the library still does 1.7 times more than
Symfony, where the Mac above showed 6%. The likely reason is that the PHP workers, the database
and the clients share 4 slower cores, and fill them before the network limits them.

These machines are virtual and shared, so compare the columns and not the absolute values. The
JIT of PHP was on, unlike on the Mac. In a shorter run of the product and of the invalid order on
another machine, turning it off changed the processor time of Symfony by less than 5%, and its
`tracing` mode took up to 12% away.

## What is missing

Other constraints, the comparison with another property (`propertyPath`), the options
`message`, `fields` and `normalizer`, sequences of groups and translations; hosts and
conditions of routes; unions, time zones and other identifiers than `Uuid` in a payload;
XML, CSV and multipart bodies; sessions and other authenticators; configuration files, logs,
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

Two more commands compare the database example with the same application in PHP, in
`benchmarks/symfony`: random requests, their answers and the rows that they save, then the
table above. `<symfony>` is a clone of the original Symfony after `composer install`, and
`symfony-server` is the program of [`rust/server`](../server/README.md):

```console
$ python3 benchmarks/sqlite.py compare --symfony <symfony> --server symfony-server --requests 10000 --seed 1
$ SAMPLE=1 python3 benchmarks/sqlite.py measure --symfony <symfony> --server symfony-server --extension symfony_rust.so
```

`--extension` adds the column of the extension, with the PHP files of this repository.
Everything that they make is in `target/sqlite`. They compile one SQLite from the sources
of `libsqlite3-sys`, with the option of `.cargo/config.toml`, and the four servers load it:
this needs a PHP whose SQLite is a shared library. `SAMPLE=1` adds the part of SQLite, on
macOS only. The [workflow](../../.github/workflows/rust-app.yml) runs the other commands on Linux.

The same commands with MariaDB. They start a private server in `target/mysql`, with its own
port, so they need its programs but not a running database:

```console
$ python3 benchmarks/mysql.py compare --symfony <symfony> --server symfony-server --extension symfony_rust.so --requests 10000 --seed 1
$ python3 benchmarks/mysql.py measure --symfony <symfony> --server symfony-server --extension symfony_rust.so
$ python3 benchmarks/mysql.py relay
```

`compare` also compares the commands that the database receives, and runs
`tests/shop_mysql.rs`, which `cargo test` ignores. `measure` takes more than an hour: it
measures again when other programs use more than two processors. `relay` measures the delays
that the relay really adds.
