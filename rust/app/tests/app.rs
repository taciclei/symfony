//! The listeners, the failures and the server, that cases.json cannot show.

#[path = "../examples/shop/app.rs"]
mod shop;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::Duration;

use symfony_app::http::header::{
    AUTHORIZATION, CACHE_CONTROL, CONTENT_TYPE, HeaderName, HeaderValue,
};
use symfony_app::http::{Method, StatusCode};
use symfony_app::validator::{
    All, Constraint, Count, DateTime, EqualTo, Groups, LessThan, NotBlank, Range, Regex, Valid,
};
use symfony_app::{
    App, CurrentUser, DateTimeImmutable, Error, Json, Limits, MapRequestPayload, Path, Request,
    Response, Route, State, Urls, hash_equals, payload,
};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};

const SEEN: HeaderName = HeaderName::from_static("x-seen");

fn get(uri: &str) -> Request {
    Request::new(Method::GET, uri)
}

fn text(response: &Response) -> &str {
    std::str::from_utf8(&response.body).unwrap()
}

#[tokio::test]
async fn listeners_run_in_the_order_of_their_priority() {
    let seen = |name: &'static str| {
        move |request: &mut Request| {
            let previous = request.headers.get(SEEN);
            let previous = previous.map_or("", |value| value.to_str().unwrap());
            let route = request.route().unwrap_or("-");
            let value = format!("{previous} {name}:{route}");
            request.headers.insert(SEEN, value.parse().unwrap());
            Ok(None)
        }
    };
    let app = App::new(())
        .route(Route::get("home", "/", async || Json("home")))
        .route(Route::get("no", "/no", async || {
            Err::<Response, _>(Error::access_denied())
        }))
        .on_request(0, seen("last"))
        .on_request(33, seen("first"))
        .on_request(9, seen("routed"))
        .on_request(0, seen("end"))
        .on_request(40, |request| {
            Ok((request.path == "/stop").then(|| Response::new("stopped")))
        })
        .on_response(|request, response| {
            let value = request.headers.get(SEEN).cloned();
            response
                .headers
                .insert(SEEN, value.unwrap_or(HeaderValue::from_static("nothing")));
        })
        .on_exception(|_, error| {
            let status = error.status();
            (status == StatusCode::FORBIDDEN).then(|| Response::new("mine").with_status(status))
        });
    let response = app.handle(get("/")).await;
    assert_eq!(
        response.headers[SEEN],
        " first:- routed:home last:home end:home"
    );
    let response = app.handle(get("/stop")).await;
    assert_eq!(
        (text(&response), &response.headers[SEEN]),
        ("stopped", &HeaderValue::from_static("nothing"))
    );
    let response = app.handle(get("/no")).await;
    assert_eq!(
        (text(&response), response.status),
        ("mine", StatusCode::FORBIDDEN)
    );
    // The default answer of the errors that the listener ignores.
    assert_eq!(
        app.handle(get("/other")).await.status,
        StatusCode::NOT_FOUND
    );
}

#[tokio::test]
async fn a_panic_is_an_error_of_its_request() {
    let app = App::new(AtomicUsize::new(0))
        .route(Route::get(
            "now",
            "/now",
            async |State(count): State<AtomicUsize>| {
                assert!(
                    count.fetch_add(1, Ordering::Relaxed) > 0,
                    "the first one fails"
                );
                Json("ok")
            },
        ))
        .route(Route::get(
            "wrong",
            "/wrong/{a}/{b}",
            async |Path(a): Path<String>| Json(a),
        ))
        .route(Route::get(
            "user",
            "/user",
            async |CurrentUser(user): CurrentUser| Json(user.identifier),
        ));
    let response = app.handle(get("/now")).await;
    assert_eq!(response.status, StatusCode::INTERNAL_SERVER_ERROR);
    assert!(!text(&response).contains("first"));
    assert_eq!(text(&app.handle(get("/now")).await), "\"ok\"");
    assert_eq!(
        app.handle(get("/wrong/1/2")).await.status,
        StatusCode::INTERNAL_SERVER_ERROR
    );
    assert_eq!(app.handle(get("/user")).await.status, StatusCode::FORBIDDEN);
}

#[tokio::test]
async fn a_redirection_stays_on_this_host() {
    let app = App::new(()).route(
        Route::get("all", "/{path}", async |Path(path): Path<String>| {
            Json(path)
        })
        .requirement("path", ".*[^/]"),
    );
    let response = app.handle(get("//example.com/")).await;
    assert_eq!(response.headers["location"], "/%2Fexample.com");
    let response = app.handle(get("/a%0D%0Ab%3F/?c=%0A")).await;
    assert_eq!(response.headers["location"], "/a%0D%0Ab%3F?c=%0A");
}

#[tokio::test]
async fn a_redirection_keeps_the_characters_of_the_client() {
    let app = App::new(()).route(Route::get(
        "to",
        "/to/{a}/",
        async |Path(a): Path<String>| Json(a),
    ));
    for path in [
        "/to/a%3Fb",
        "/to/a%23b",
        "/to/%C3%A9",
        "/to/a%0Ab",
        "/to/a%25b",
        "/to/é",
    ] {
        let response = app.handle(get(path)).await;
        assert_eq!(response.status, StatusCode::MOVED_PERMANENTLY, "{path}");
        let location = response.headers["location"].as_bytes();
        assert_eq!(location, format!("{path}/").as_bytes());
    }
}

#[tokio::test]
async fn the_firewall_reads_the_decoded_path() {
    for uri in ["/%61pi/products/1", "/api/%70roducts/1", "/api/products/1/"] {
        let response = shop::app().handle(get(uri)).await;
        assert_eq!(response.status, StatusCode::UNAUTHORIZED, "{uri}");
    }
    let mut request = get("/api/products/1");
    let token = HeaderValue::from_static("Bearer jeton-essai");
    request.headers.insert(AUTHORIZATION, token);
    assert_eq!(shop::app().handle(request).await.status, StatusCode::OK);
}

#[tokio::test]
async fn a_small_request_does_not_make_a_huge_answer() {
    let post = |lines: String| {
        let mut request = Request::new(Method::POST, "/api/orders");
        let token = HeaderValue::from_static("Bearer jeton-essai");
        request.headers.insert(AUTHORIZATION, token);
        let json = HeaderValue::from_static("application/json");
        request.headers.insert(CONTENT_TYPE, json);
        request.body = format!(r#"{{"email":"a@b.c","lines":{lines}}}"#).into();
        request
    };
    let key = "k".repeat(200_000);
    for lines in [
        format!("[{}0]", "1,".repeat(300_000)),
        format!("[{}0]", r#"{"sku":"","quantity":0},"#.repeat(50_000)),
        format!(
            r#"{{{}"":0}}"#,
            (0..20)
                .map(|i| format!(r#""{key}{i}":1,"#))
                .collect::<String>()
        ),
    ] {
        let size = lines.len();
        let response = shop::app().handle(post(lines)).await;
        assert_eq!(response.status, StatusCode::UNPROCESSABLE_ENTITY);
        assert!(
            response.body.len() < 10_000_000,
            "{size} {}",
            response.body.len()
        );
    }
}

#[tokio::test]
async fn a_panic_of_a_listener_is_an_error_of_its_request() {
    let app = App::new(())
        .route(Route::get("home", "/", async || Json("home")))
        .on_response(|request, _| assert_ne!(request.path, "/"))
        .on_exception(|request, _| panic!("{}", request.path));
    for path in ["/", "/other"] {
        let response = app.handle(get(path)).await;
        assert_eq!(response.status, StatusCode::INTERNAL_SERVER_ERROR, "{path}");
        assert_eq!(response.headers["cache-control"], "no-cache, private");
    }
}

#[tokio::test]
async fn a_response_is_prepared_like_the_ones_of_symfony() {
    let app = App::new(())
        .route(Route::get("gone", "/gone", async || {
            Response::json(&()).map(|response| response.with_status(StatusCode::NO_CONTENT))
        }))
        .route(Route::get(
            "cached",
            "/cached/{x}",
            async |Path(x): Path<String>| Response::json(&1)?.with_header(CACHE_CONTROL, &x),
        ));
    let response = app.handle(get("/gone")).await;
    assert_eq!(text(&response), "");
    assert!(!response.headers.contains_key(CONTENT_TYPE));
    for (value, expected) in [
        ("no-store, max-age=0", "max-age=0, no-store, private"),
        ("public,max-age=60", "max-age=60, public"),
        ("s-maxage=9, max-age=6", "max-age=6, s-maxage=9"),
    ] {
        let response = app.handle(get(&format!("/cached/{value}"))).await;
        assert_eq!(response.headers[CACHE_CONTROL], expected);
    }
}

#[test]
fn secrets_are_compared() {
    for (known, given, expected) in [
        ("secret", "secret", true),
        ("", "", true),
        ("secret", "secreT", false),
        ("secret", "Secret", false),
        ("secret", "secre", false),
        ("secret", "secrets", false),
        ("secret", "", false),
        ("", "a", false),
    ] {
        assert_eq!(hash_equals(known, given), expected, "{known} {given}");
    }
}

#[tokio::test]
async fn a_path_has_up_to_four_parameters() {
    let app = App::new(()).route(Route::get(
        "four",
        "/{a}/{b}/{c}/{d}",
        async |Path(all): Path<(String, i64, i64, String)>| Json(all),
    ));
    let response = app.handle(get("/a/1/2/b")).await;
    assert_eq!(text(&response), r#"["a",1,2,"b"]"#);
    let response = app.handle(get("/a/1/x/b")).await;
    assert_eq!(response.status, StatusCode::NOT_FOUND);
}

#[test]
#[should_panic(expected = "Two routes have the name a.")]
fn a_name_belongs_to_one_route() {
    let route = |path| Route::get("a", path, async || Json(()));
    let _ = App::new(()).route(route("/a")).route(route("/b"));
}

payload! {
    /// A structure that contains itself.
    struct Folder {
        #[assert(NotBlank)]
        name: String,
        #[assert(Valid, Count::max(2))]
        folders: Vec<Folder> = Vec::new(),
    }
}

payload! {
    struct Wrong {
        #[assert(Regex::new("/(/"))]
        name: String,
    }
}

payload! {
    struct Parent {
        wrong: Option<Vec<Wrong>>,
    }
}

#[test]
#[should_panic(expected = "The expression /(/ is wrong")]
fn a_wrong_constraint_fails_before_the_first_request() {
    let _ = Route::<()>::post(
        "a",
        "/",
        async |MapRequestPayload(parent): MapRequestPayload<Parent>| {
            let wrong = parent.wrong.unwrap_or_default();
            Json(wrong.into_iter().map(|one| one.name).collect::<Vec<_>>())
        },
    );
}

#[test]
fn the_other_mistakes_fail_before_the_first_request() {
    fn prepare<T: ?Sized>(constraint: impl Constraint<T>) {
        constraint.prepare();
    }
    let route = || Route::<()>::get("a", "/{b}", async |Path(_): Path<String>| Json(()));
    let app = |route| drop(App::new(()).route(route));
    let mistakes: [(&str, &dyn Fn()); 12] = [
        ("date", &|| {
            prepare::<DateTimeImmutable>(LessThan::new("+1 week"));
        }),
        ("time", &|| {
            prepare::<DateTimeImmutable>(Range::between("today", "2026-01-01T99:99:99Z"));
        }),
        ("format", &|| prepare::<str>(DateTime::format("Y-m-d D"))),
        ("Valid in All", &|| prepare::<[String]>(All(Valid))),
        ("Groups in All", &|| {
            prepare::<[String]>(All(Groups(&["a"], NotBlank)));
        }),
        ("Valid in a tuple", &|| prepare::<str>((NotBlank, Valid))),
        ("Groups twice", &|| {
            prepare::<str>(Groups(&["a"], Groups(&["a"], NotBlank)));
        }),
        ("date in a tuple", &|| {
            prepare::<[DateTimeImmutable]>(All((NotBlank, EqualTo::new("x"))));
        }),
        ("unknown parameter", &|| app(route().default("c", 1))),
        ("unknown parameter, null", &|| app(route().optional("c"))),
        ("group twice", &|| {
            app(route().validation_groups(&["a", "b", "a"]));
        }),
        ("syntax of a default value", &|| {
            app(Route::get("a", "/{b?1}", async || Json(())));
        }),
    ];
    for (name, mistake) in mistakes {
        let result = std::panic::catch_unwind(std::panic::AssertUnwindSafe(mistake));
        assert!(result.is_err(), "{name}");
    }
}

#[tokio::test]
async fn a_null_parameter_needs_an_option() {
    let app = App::new(())
        .route(Route::get("a", "/a/{b}", async |Path(b): Path<Option<i64>>| Json(b)).optional("b"))
        .route(Route::get("c", "/c/{b}", async |Path(b): Path<i64>| Json(b)).optional("b"));
    for (path, status, body) in [
        ("/a", 200, "null"),
        ("/a/7", 200, "7"),
        ("/a/x", 404, ""),
        ("/c/7", 200, "7"),
        ("/c", 500, ""),
    ] {
        let response = app.handle(get(path)).await;
        assert_eq!(response.status.as_u16(), status, "{path}");
        assert!(status != 200 || text(&response) == body, "{path}");
    }
}

#[tokio::test]
async fn a_structure_can_contain_itself() {
    fn count(folder: &Folder) -> usize {
        1 + folder.folders.iter().map(count).sum::<usize>()
    }
    let app = App::new(()).route(Route::post(
        "a",
        "/",
        async |MapRequestPayload(folder): MapRequestPayload<Folder>| Json(count(&folder)),
    ));
    let send = async |body: String| {
        let mut request = Request::new(Method::POST, "/");
        let json = HeaderValue::from_static("application/json");
        request.headers.insert(CONTENT_TYPE, json);
        request.body = body.into();
        app.handle(request).await
    };
    let nested = |depth, name| {
        let start = r#"{"name":"a","folders":["#.repeat(depth);
        format!(r#"{start}{{"name":"{name}"}}{}"#, "]}".repeat(depth))
    };
    assert_eq!(text(&send(nested(3, "a")).await), "4");
    assert_eq!(text(&send(nested(255, "a")).await), "256");
    let response = send(nested(1, "")).await;
    assert!(text(&response).contains(r#""detail":"folders[0].name: This value should not"#));
    assert_eq!(send(nested(256, "a")).await.status, StatusCode::BAD_REQUEST);
}

#[tokio::test]
async fn a_url_takes_values_of_several_types() {
    let app = App::new(()).route(Route::get("list", "/list/{page}", async |urls: Urls| {
        let dynamic: &[(&str, &dyn std::fmt::Display)] = &[("page", &1), ("sort", &"a b")];
        Ok::<_, Error>(Json([
            urls.generate("list", ("page", 1))?,
            urls.generate("list", [("page", 1), ("size", 2)])?,
            urls.generate("list", (("page", 1), ("sort", "a b"), ("ratio", 0.5)))?,
            urls.generate("list", dynamic)?,
        ]))
    }));
    assert_eq!(
        text(&app.handle(get("/list/1")).await),
        r#"["\/list\/1","\/list\/1?size=2","\/list\/1?sort=a%20b\u0026ratio=0.5","\/list\/1?sort=a%20b"]"#
    );
}

/// Send this text and read until the server closes the connection.
async fn exchange(address: std::net::SocketAddr, request: &str) -> String {
    let mut stream = TcpStream::connect(address).await.unwrap();
    stream.write_all(request.as_bytes()).await.unwrap();
    let mut response = String::new();
    stream.read_to_string(&mut response).await.unwrap();
    response
}

#[tokio::test]
async fn the_server_speaks_http() {
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let address = listener.local_addr().unwrap();
    let (stop, stopped) = tokio::sync::oneshot::channel::<()>();
    let started = Arc::new(tokio::sync::Notify::new());
    let app = shop::app().route(Route::get("slow", "/slow", {
        let started = started.clone();
        move || {
            let started = started.clone();
            async move {
                started.notify_one();
                tokio::time::sleep(std::time::Duration::from_millis(100)).await;
                Json("slow")
            }
        }
    }));
    let server = tokio::spawn(app.serve(listener, async { drop(stopped.await) }));
    let end = "Host: a\r\nConnection: close\r\nAuthorization: Bearer jeton-essai\r\n";

    let get = exchange(
        address,
        &format!("GET /api/products/42 HTTP/1.1\r\n{end}\r\n"),
    )
    .await;
    let (head, body) = get.split_once("\r\n\r\n").unwrap();
    assert!(head.starts_with("HTTP/1.1 200 OK\r\n"), "{head}");
    assert!(
        head.contains("\r\ncache-control: no-cache, private\r\n") && head.contains("\r\ndate: ")
    );

    let get = exchange(
        address,
        &format!("HEAD /api/products/42 HTTP/1.1\r\n{end}\r\n"),
    )
    .await;
    let (head, rest) = get.split_once("\r\n\r\n").unwrap();
    assert!(head.contains(&format!("content-length: {}", body.len())));
    assert_eq!(rest, "");

    let json = r#"{"email":"a@b.c","lines":[{"sku":"a","quantity":1}]}"#;
    let (start, last) = json.split_at(9);
    let chunks = format!(
        "POST /api/orders HTTP/1.1\r\n{end}Content-Type: application/json\r\nTransfer-Encoding: chunked\r\n\r\n{:x}\r\n{start}\r\n{:x}\r\n{last}\r\n0\r\n\r\n",
        start.len(),
        last.len()
    );
    let created = exchange(address, &chunks).await;
    assert!(created.starts_with("HTTP/1.1 201 Created\r\n"), "{created}");

    let large = format!("POST /api/orders HTTP/1.1\r\n{end}Content-Length: 8388609\r\n\r\n");
    let refused = exchange(address, &large).await;
    assert!(refused.starts_with("HTTP/1.1 413 "), "{refused}");
    assert!(
        refused.contains(r#""detail":"Content Too Large""#),
        "{refused}"
    );

    // An open request ends before the server.
    let slow = format!("GET /slow HTTP/1.1\r\n{end}\r\n");
    let slow = tokio::spawn(async move { exchange(address, &slow).await });
    started.notified().await;
    stop.send(()).unwrap();
    assert!(slow.await.unwrap().ends_with("\"slow\""));
    server.await.unwrap();
    assert!(TcpStream::connect(address).await.is_err());
}

/// Serve these limits, with a controller that waits for a time in milliseconds
/// and another one that counts the bytes of its request.
async fn limited(limits: Limits) -> std::net::SocketAddr {
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let address = listener.local_addr().unwrap();
    let app = App::new(())
        .route(Route::get(
            "wait",
            "/wait/{time}",
            async |Path(time): Path<i64>| {
                tokio::time::sleep(Duration::from_millis(time.unsigned_abs())).await;
                Json("done")
            },
        ))
        .route(Route::post("size", "/size", async || Json("read")))
        .on_response(|request, response| {
            response.headers.insert(SEEN, request.body.len().into());
        });
    tokio::spawn(app.serve_with(limits, listener, std::future::pending()));
    address
}

const END: &str = "Host: a\r\nConnection: close\r\n";

#[tokio::test]
async fn a_controller_has_a_time_limit() {
    let address = limited(Limits {
        controller: Duration::from_millis(200),
        ..Limits::default()
    })
    .await;
    let slow = exchange(address, &format!("GET /wait/5000 HTTP/1.1\r\n{END}\r\n")).await;
    assert!(slow.starts_with("HTTP/1.1 503 "), "{slow}");
    // The listeners and the format of the errors are the usual ones.
    assert!(slow.contains("\r\nx-seen: 0\r\n") && slow.contains(r#""detail":"Service Unav"#));
    let fast = exchange(address, &format!("GET /wait/1 HTTP/1.1\r\n{END}\r\n")).await;
    assert!(fast.ends_with("\"done\""), "{fast}");
}

#[tokio::test]
async fn the_connections_have_a_limit() {
    let address = limited(Limits {
        connections: 1,
        ..Limits::default()
    })
    .await;
    let first = TcpStream::connect(address).await.unwrap();
    let request = format!("GET /wait/0 HTTP/1.1\r\n{END}\r\n");
    let mut second = tokio::spawn(async move { exchange(address, &request).await });
    let waiting = tokio::time::timeout(Duration::from_millis(200), &mut second).await;
    assert!(waiting.is_err(), "The second client does not wait");
    drop(first);
    assert!(second.await.unwrap().ends_with("\"done\""));
}

/// Send a body in parts.
fn chunks(parts: &[usize]) -> String {
    let parts = parts.iter();
    let parts = parts.map(|size| format!("{size:x}\r\n{}\r\n", "a".repeat(*size)));
    let parts = parts.collect::<String>();
    format!("POST /size HTTP/1.1\r\n{END}Transfer-Encoding: chunked\r\n\r\n{parts}")
}

#[tokio::test]
async fn the_bodies_have_limits() {
    let address = limited(Limits {
        body: 1000,
        bodies: 1500,
        body_time: Duration::from_secs(2),
        ..Limits::default()
    })
    .await;
    let last = "0\r\n\r\n";
    let accepted = exchange(address, &(chunks(&[400, 1, 599]) + last)).await;
    assert!(accepted.contains("\r\nx-seen: 1000\r\n"), "{accepted}");
    let large = exchange(address, &(chunks(&[400, 601]) + last)).await;
    assert!(large.starts_with("HTTP/1.1 413 "), "{large}");

    // This client does not send the end of its body.
    let slow = tokio::spawn(async move { exchange(address, &chunks(&[900])).await });
    tokio::time::sleep(Duration::from_millis(200)).await;
    let refused = exchange(address, &(chunks(&[700]) + last)).await;
    assert!(refused.starts_with("HTTP/1.1 503 "), "{refused}");
    let accepted = exchange(address, &(chunks(&[500]) + last)).await;
    assert!(accepted.starts_with("HTTP/1.1 200 "), "{accepted}");
    let slow = slow.await.unwrap();
    assert!(slow.starts_with("HTTP/1.1 408 "), "{slow}");
    // Its bytes are free again.
    let accepted = exchange(address, &(chunks(&[1000]) + last)).await;
    assert!(accepted.starts_with("HTTP/1.1 200 "), "{accepted}");
}

payload! {
    struct Small {
        name: Option<String>,
        note: Option<String>,
    }
}

payload! {
    struct Lists {
        items: Vec<Small> = Vec::new(),
        codes: Vec<String> = Vec::new(),
        wait: i64 = 0,
    }
}

#[tokio::test]
async fn the_values_of_the_bodies_have_a_limit() {
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let address = listener.local_addr().unwrap();
    let count = async |MapRequestPayload(lists): MapRequestPayload<Lists>| {
        tokio::time::sleep(Duration::from_millis(lists.wait.unsigned_abs())).await;
        Json(lists.items.len() + lists.codes.len())
    };
    let limits = Limits {
        values: 1024 * 1024,
        all_values: 1200 * 1024,
        ..Limits::default()
    };
    let app = App::new(()).route(Route::post("lists", "/lists", count));
    tokio::spawn(app.serve_with(limits, listener, std::future::pending()));
    let send = move |body: String| async move {
        let size = body.len();
        let head = format!(
            "POST /lists HTTP/1.1\r\n{END}Content-Type: application/json\r\nContent-Length: {size}\r\n\r\n"
        );
        exchange(address, &(head + &body)).await
    };
    let list = |name: &str, item: &str, count: usize, wait: usize| {
        let items = vec![item; count].join(",");
        format!(r#"{{"{name}":[{items}],"wait":{wait}}}"#)
    };
    let texts = format!("\"{}\"", "a".repeat(1000));
    // Each of these bodies takes more memory than the limit.
    let keys = (0..20_000).map(|key| format!("\"{key}\":0"));
    let keys = format!(r#"{{"codes":{{{}}}}}"#, keys.collect::<Vec<_>>().join(","));
    for large in [
        list("items", "{}", 30_000, 0),
        list("codes", "\"a\"", 30_000, 0),
        list("codes", &texts, 1100, 0),
        keys,
    ] {
        let refused = send(large).await;
        assert!(refused.starts_with("HTTP/1.1 413 "), "{refused}");
        assert!(refused.contains("application/problem+json"), "{refused}");
    }

    // This one has most of the memory until its controller ends.
    let slow = send(list("items", "{}", 16_000, 1000));
    let slow = tokio::spawn(slow);
    tokio::time::sleep(Duration::from_millis(300)).await;
    let refused = send(list("items", "{}", 16_000, 0)).await;
    assert!(refused.starts_with("HTTP/1.1 503 "), "{refused}");
    // A small request has its own memory.
    let small = send(list("items", "{}", 100, 0)).await;
    assert!(small.ends_with("\r\n\r\n100"), "{small}");
    assert!(slow.await.unwrap().ends_with("\r\n\r\n16000"));
    let accepted = send(list("items", "{}", 16_000, 0)).await;
    assert!(accepted.ends_with("\r\n\r\n16000"), "{accepted}");
}

payload! {
    struct Described {
        note: String = "a".repeat(1000),
        tags: Option<Vec<String>> = Some(vec!["a".repeat(1000)]),
    }
}

payload! {
    struct Descriptions {
        items: Vec<Described> = Vec::new(),
        codes: Vec<i64> = Vec::new(),
        names: Vec<String> = Vec::new(),
    }
}

/// The default values and the escape sequences are not in the lists.
#[tokio::test]
async fn the_hidden_bytes_of_the_values_have_a_limit() {
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let address = listener.local_addr().unwrap();
    let count = async |MapRequestPayload(all): MapRequestPayload<Descriptions>| {
        Json([all.items.len(), all.codes.len(), all.names.len()])
    };
    let limits = Limits {
        values: 1024 * 1024,
        ..Limits::default()
    };
    let app = App::new(()).route(Route::post("count", "/count", count));
    tokio::spawn(app.serve_with(limits, listener, std::future::pending()));
    let send = async |body: String| {
        let size = body.len();
        let head = format!(
            "POST /count HTTP/1.1\r\n{END}Content-Type: application/json\r\nContent-Length: {size}\r\n\r\n"
        );
        exchange(address, &(head + &body)).await
    };
    let items = |count| format!(r#"{{"items":[{}]}}"#, vec!["{}"; count].join(","));
    let names = |count, start: &str| {
        let names = (0..count).map(|name| format!(r#""{start}{name}":0"#));
        let names = names.collect::<Vec<_>>().join(",");
        format!(r#"{{"codes":{{{names}}}}}"#)
    };
    let (escaped, plain) = (r"\u0061".repeat(200), "a".repeat(1200));
    let texts = |count| {
        let texts = vec![format!("\"{escaped}\""); count].join(",");
        format!(r#"{{"names":[{texts}]}}"#)
    };
    for (body, expected) in [
        (items(300), "[300,0,0]"),
        (names(300, &escaped), "[0,300,0]"),
        (names(1000, &plain), "[0,1000,0]"),
        // The same name again and again is there only once.
        (
            format!(r#"{{"codes":{{{}"a":0}}}}"#, r#""a":0,"#.repeat(50_000)),
            "[0,1,0]",
        ),
        (texts(500), "[0,0,500]"),
    ] {
        let accepted = send(body).await;
        assert!(accepted.ends_with(expected), "{accepted}");
    }
    for large in [items(1000), names(1000, &escaped), texts(1000)] {
        let refused = send(large).await;
        assert!(refused.starts_with("HTTP/1.1 413 "), "{refused}");
    }
}

/// The answer repeats the wrong text, and takes more bytes than it.
#[tokio::test]
async fn the_validation_errors_that_nobody_reads_have_a_limit() {
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let address = listener.local_addr().unwrap();
    let limits = Limits {
        all_values: 20 * 1024 * 1024,
        ..Limits::default()
    };
    tokio::spawn(shop::app().serve_with(limits, listener, std::future::pending()));
    let order = |email: &str| {
        let body = format!(r#"{{"email":"{email}","lines":[{{"sku":"a","quantity":1}}]}}"#);
        let size = body.len();
        format!(
            "POST /api/orders HTTP/1.1\r\n{END}Authorization: Bearer jeton-essai\r\nContent-Type: application/json\r\nContent-Length: {size}\r\n\r\n{body}"
        )
    };
    let large = order(&"é".repeat(2 * 1024 * 1024));
    // This client reads the start of its answer of 12 MiB, and nothing else.
    let mut slow = TcpStream::connect(address).await.unwrap();
    slow.write_all(large.as_bytes()).await.unwrap();
    let mut start = [0; 12];
    slow.read_exact(&mut start).await.unwrap();
    assert_eq!(&start, b"HTTP/1.1 422");
    let refused = exchange(address, &large).await;
    assert!(refused.starts_with("HTTP/1.1 503 "), "{refused}");
    assert!(refused.contains("application/problem+json"), "{refused}");
    let small = exchange(address, &order("no")).await;
    assert!(small.starts_with("HTTP/1.1 422 "), "{small}");

    drop(slow);
    tokio::time::sleep(Duration::from_millis(200)).await;
    let accepted = exchange(address, &large).await;
    assert!(accepted.starts_with("HTTP/1.1 422 "));
    assert!(accepted.len() > 12 * 1024 * 1024);
}

/// The controller has saved something, so its client must not read an error.
#[tokio::test]
async fn the_slowest_clients_lose_the_responses_that_take_too_much_memory() {
    const SIZE: usize = 16 * 1024 * 1024;
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let address = listener.local_addr().unwrap();
    let limits = Limits {
        responses: 2 * SIZE + 100_000,
        ..Limits::default()
    };
    let saved = Arc::new(AtomicUsize::new(0));
    let app = App::new(saved.clone())
        .route(Route::post(
            "save",
            "/save",
            async |State(saved): State<Arc<AtomicUsize>>| {
                saved.fetch_add(1, Ordering::Relaxed);
                Ok::<_, Error>(Response::new(vec![b'a'; SIZE]).with_status(StatusCode::CREATED))
            },
        ))
        .route(Route::get("small", "/small", async || Json("small")));
    tokio::spawn(app.serve_with(limits, listener, std::future::pending()));
    let save = format!("POST /save HTTP/1.1\r\n{END}Content-Length: 0\r\n\r\n");
    let mut clients = Vec::new();
    for _ in 0..5 {
        // This client reads the status of its response, and nothing else.
        let mut client = TcpStream::connect(address).await.unwrap();
        client.write_all(save.as_bytes()).await.unwrap();
        let mut start = [0; 12];
        client.read_exact(&mut start).await.unwrap();
        assert_eq!(&start, b"HTTP/1.1 201");
        clients.push(client);
        tokio::time::sleep(Duration::from_millis(50)).await;
    }
    assert_eq!(saved.load(Ordering::Relaxed), 5);
    let small = format!("GET /small HTTP/1.1\r\n{END}\r\n");
    assert!(exchange(address, &small).await.ends_with("\"small\""));
    // A client that reads has its whole response, at the place of a slow one.
    assert!(exchange(address, &save).await.len() > SIZE);
    let mut whole = 0;
    for mut client in clients {
        let mut rest = Vec::new();
        let _ = client.read_to_end(&mut rest).await;
        whole += usize::from(rest.len() > SIZE);
    }
    assert_eq!(whole, 1);
    // Their bytes are free again.
    for _ in 0..3 {
        assert!(exchange(address, &save).await.len() > SIZE);
    }
}

#[tokio::test]
async fn a_client_that_leaves_gives_back_its_place_and_its_bytes() {
    let address = limited(Limits {
        connections: 2,
        bodies: 1000,
        ..Limits::default()
    })
    .await;
    let whole = chunks(&[900]) + "0\r\n\r\n";
    for request in [
        chunks(&[900]),
        // The controller is waiting when this client leaves.
        whole.replace("POST /size", "GET /wait/60000"),
    ] {
        for _ in 0..5 {
            let mut client = TcpStream::connect(address).await.unwrap();
            client.write_all(request.as_bytes()).await.unwrap();
            tokio::time::sleep(Duration::from_millis(20)).await;
            drop(client);
            tokio::time::sleep(Duration::from_millis(20)).await;
        }
        let response = exchange(address, &whole);
        let response = tokio::time::timeout(Duration::from_secs(5), response).await;
        let response = response.expect("The places are still taken");
        assert!(response.starts_with("HTTP/1.1 200 "), "{response}");
    }
}

#[tokio::test]
async fn the_headers_have_a_limit() {
    let address = limited(Limits {
        head: 8192,
        ..Limits::default()
    })
    .await;
    let request = |size| {
        let value = "a".repeat(size);
        format!("GET /wait/0 HTTP/1.1\r\n{END}X-Large: {value}\r\n\r\n")
    };
    assert!(
        exchange(address, &request(4000))
            .await
            .ends_with("\"done\"")
    );
    // The server closes the connection without reading more than this.
    let refused = exchange(address, &request(9000)[..8192]).await;
    assert!(refused.starts_with("HTTP/1.1 431 "), "{refused}");
}
