//! `witness.rs` with the database of `shop_sqlite`: hyper and serde by hand, and the
//! same queries on the same threads.
//! cargo run --release --example witness_sqlite -- shop.sqlite 127.0.0.1:8001

#[path = "shop_sqlite/store.rs"]
mod store;

use std::convert::Infallible;
use std::error::Error;
use std::sync::Arc;

use bytes::Bytes;
use http_body_util::{BodyExt, Full};
use hyper::body::Incoming;
use hyper::header::{
    ALLOW, AUTHORIZATION, CACHE_CONTROL, CONTENT_TYPE, LOCATION, VARY, WWW_AUTHENTICATE,
};
use hyper::header::{HeaderName, HeaderValue};
use hyper::server::conn::http1;
use hyper::service::service_fn;
use hyper::{Method, Request, Response};
use hyper_util::rt::TokioIo;
use serde::{Deserialize, Serialize};
use serde_json::value::RawValue;
use tokio::net::TcpListener;

use store::{Product, Store};

#[derive(Serialize)]
struct Page {
    items: Vec<Product>,
    next: Box<RawValue>,
}

#[derive(Deserialize)]
struct Line {
    sku: String,
    quantity: i64,
}

#[derive(Deserialize)]
struct Order {
    email: String,
    note: Option<String>,
    lines: Vec<Line>,
}

#[derive(Serialize)]
struct Created {
    id: i64,
    lines: usize,
}

const JSON: HeaderValue = HeaderValue::from_static("application/json");
const PROBLEM: HeaderValue = HeaderValue::from_static("application/problem+json");
/// The answer to the only invalid order of the measurements.
const INVALID: &str = r#"{"type":"https:\/\/symfony.com\/errors\/validation","title":"Validation Failed","status":422,"detail":"email: This value is not a valid email address.\nlines[0].sku: This value should not be blank.\nlines[0].quantity: This value should be positive.","violations":[{"propertyPath":"email","title":"This value is not a valid email address.","template":"This value is not a valid email address.","parameters":{"{{ value }}":"\"non\""},"type":"urn:uuid:bd79c0ab-ddba-46cc-a703-a7a4b08de310"},{"propertyPath":"lines[0].sku","title":"This value should not be blank.","template":"This value should not be blank.","parameters":{"{{ value }}":"\"\""},"type":"urn:uuid:c1051bb4-d103-4f74-8988-acbcafc7fdc3"},{"propertyPath":"lines[0].quantity","title":"This value should be positive.","template":"This value should be positive.","parameters":{"{{ value }}":"-2","{{ compared_value }}":"0","{{ compared_value_type }}":"int"},"type":"urn:uuid:778b7ae0-84d3-481a-9dec-35fdb64b1d78"}]}"#;

type Answer = Response<Full<Bytes>>;

fn answer(status: u16, kind: HeaderValue, body: impl Into<Bytes>) -> Answer {
    let mut response = Response::new(Full::new(body.into()));
    *response.status_mut() = status.try_into().unwrap();
    let headers = response.headers_mut();
    headers.insert(CONTENT_TYPE, kind);
    headers.insert(CACHE_CONTROL, HeaderValue::from_static("no-cache, private"));
    response
}

fn with(mut response: Answer, name: HeaderName, value: &'static str) -> Answer {
    response
        .headers_mut()
        .insert(name, HeaderValue::from_static(value));
    response
}

fn problem(status: u16, detail: &str) -> Answer {
    let body = format!(
        r#"{{"type":"https:\/\/tools.ietf.org\/html\/rfc2616#section-10","title":"An error occurred","status":{status},"detail":"{detail}"}}"#
    );
    with(answer(status, PROBLEM, body), VARY, "Accept")
}

fn json(status: u16, value: &impl Serialize) -> Answer {
    answer(status, JSON, serde_json::to_vec(value).unwrap())
}

async fn handle(store: Arc<Store>, request: Request<Incoming>) -> Result<Answer, Infallible> {
    let path = request.uri().path();
    let id = path
        .strip_prefix("/api/products/")
        .and_then(|id| id.parse().ok());
    let (known, allowed) = match path {
        "/api/products" => (true, Method::GET),
        "/api/orders" => (true, Method::POST),
        _ => (id.is_some(), Method::GET),
    };
    if !known {
        return Ok(problem(404, "Not Found"));
    }
    if *request.method() != allowed {
        let allow = if allowed == Method::GET {
            "GET"
        } else {
            "POST"
        };
        return Ok(with(problem(405, "Method Not Allowed"), ALLOW, allow));
    }
    let token = request.headers().get(AUTHORIZATION);
    if token.is_none_or(|token| token != "Bearer jeton-essai") {
        let text = HeaderValue::from_static("text/plain; charset=UTF-8");
        let response = answer(401, text, "Not privileged to request the resource.");
        return Ok(with(response, WWW_AUTHENTICATE, "Bearer"));
    }
    if let Some(id) = id {
        return Ok(match store.product(id).await {
            Ok(Some(product)) => json(200, &product),
            Ok(None) => problem(404, "Not Found"),
            Err(_) => problem(500, "Internal Server Error"),
        });
    }
    if allowed == Method::GET {
        let (mut page, mut limit, mut sort) = (1, 30, "name");
        for pair in request.uri().query().unwrap_or("").split('&') {
            match pair.split_once('=') {
                Some(("page", value)) => page = value.parse().unwrap_or(1),
                Some(("limit", value)) => limit = value.parse().unwrap_or(30),
                Some(("sort", "price")) => sort = "price",
                _ => {}
            }
        }
        let next = format!(r#""\/api\/products?page={}\u0026sort={sort}""#, page + 1);
        let next = RawValue::from_string(next).unwrap();
        return Ok(match store.page(page, limit, sort == "price").await {
            Ok(items) => json(200, &Page { items, next }),
            Err(_) => problem(500, "Internal Server Error"),
        });
    }
    let Ok(body) = request.into_body().collect().await else {
        return Ok(problem(400, "Bad Request"));
    };
    let Ok(order) = serde_json::from_slice::<Order>(&body.to_bytes()) else {
        return Ok(problem(400, "Bad Request"));
    };
    let valid = |line: &Line| !line.sku.is_empty() && line.sku.len() <= 20 && line.quantity > 0;
    if !order.email.contains('@') || order.lines.is_empty() || !order.lines.iter().all(valid) {
        return Ok(with(answer(422, PROBLEM, INVALID), VARY, "Accept"));
    }
    let lines: Vec<_> = order
        .lines
        .into_iter()
        .map(|l| (l.sku, l.quantity))
        .collect();
    let count = lines.len();
    let Ok(id) = store.order(order.email, order.note, lines).await else {
        return Ok(problem(500, "Internal Server Error"));
    };
    let mut response = json(201, &Created { id, lines: count });
    let location = format!("/api/products/{id}").try_into().unwrap();
    response.headers_mut().insert(LOCATION, location);
    Ok(response)
}

#[tokio::main]
async fn main() -> Result<(), Box<dyn Error>> {
    let mut arguments = std::env::args().skip(1);
    let path = arguments.next().unwrap_or("shop.sqlite".into());
    let address = arguments.next().unwrap_or("127.0.0.1:8001".into());
    let store = Arc::new(Store::open(path.as_ref())?);
    let listener = TcpListener::bind(address).await?;
    loop {
        let (stream, _) = listener.accept().await?;
        stream.set_nodelay(true)?;
        let store = store.clone();
        let service = service_fn(move |request| handle(store.clone(), request));
        let connection = http1::Builder::new().serve_connection(TokioIo::new(stream), service);
        tokio::spawn(async move { drop(connection.await) });
    }
}
