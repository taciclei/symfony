//! The listeners, the failures and the server, that cases.json cannot show.

#[path = "../examples/shop/app.rs"]
mod shop;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use symfony_app::http::header::{
    AUTHORIZATION, CACHE_CONTROL, CONTENT_TYPE, HeaderName, HeaderValue,
};
use symfony_app::http::{Method, StatusCode};
use symfony_app::{
    App, CurrentUser, Error, Json, Path, Request, Response, Route, State, hash_equals,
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
