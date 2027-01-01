//! Time of the requests of the shop in memory, without a network, as
//! `bench.php` measures it: cargo run --release --example bench

#[path = "shop/app.rs"]
mod shop;

use std::pin::pin;
use std::task::{Context, Poll, Waker};
use std::time::Instant;

use symfony_app::http::Method;
use symfony_app::http::header::{ACCEPT, AUTHORIZATION, CONTENT_TYPE, HeaderValue};
use symfony_app::{App, Request, Response};

const ORDER: &str = r#"{"email":"ada@example.com","lines":[{"sku":"A-1","quantity":2},{"sku":"B-2","quantity":1},{"sku":"C-3","quantity":4}],"note":"Bonjour"}"#;
const INVALID: &str = r#"{"email":"non","lines":[{"sku":"","quantity":-2}]}"#;

fn request(method: Method, uri: &str, token: bool, body: &'static str) -> Request {
    let mut request = Request::new(method, uri);
    let json = HeaderValue::from_static("application/json");
    request.headers.insert(ACCEPT, json.clone());
    request.headers.insert(CONTENT_TYPE, json);
    if token {
        let token = HeaderValue::from_static("Bearer jeton-essai");
        request.headers.insert(AUTHORIZATION, token);
    }
    request.body = body.into();
    request
}

/// The controllers of the shop never wait.
fn handle<S: Send + Sync + 'static>(app: &App<S>, request: Request) -> Response {
    let mut context = Context::from_waker(Waker::noop());
    match pin!(app.handle(request)).poll(&mut context) {
        Poll::Ready(response) => response,
        Poll::Pending => unreachable!(),
    }
}

fn main() {
    let app = shop::app();
    for (name, method, uri, token, body) in [
        (
            "list of 30",
            Method::GET,
            "/api/products?page=2&limit=30&sort=name",
            true,
            "",
        ),
        ("product", Method::GET, "/api/products/42", true, ""),
        ("order 201", Method::POST, "/api/orders", true, ORDER),
        ("invalid 422", Method::POST, "/api/orders", true, INVALID),
        ("no token 401", Method::GET, "/api/products/42", false, ""),
        ("unknown 404", Method::GET, "/api/products/5000", true, ""),
        ("method 405", Method::PUT, "/api/orders", true, ""),
    ] {
        let request = request(method, uri, token, body);
        let mut status = 0;
        let mut times: Vec<_> = (0..20_300)
            .map(|_| {
                let request = request.clone();
                let start = Instant::now();
                let response = std::hint::black_box(handle(&app, request));
                let time = start.elapsed();
                status = response.status.as_u16();
                time.as_nanos()
            })
            .skip(300)
            .collect();
        times.sort_unstable();
        let at = |percent: usize| times[times.len() * percent / 100] as f64 / 1e3;
        println!(
            "{name:14} {status} {:6.2} µs (5%) {:6.2} µs (median)",
            at(5),
            at(50)
        );
    }
}
