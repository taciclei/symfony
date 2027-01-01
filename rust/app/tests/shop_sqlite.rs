//! `examples/shop_sqlite` gives the answers of the PHP application in
//! `benchmarks/symfony`. They were copied from the original Symfony.

#[path = "../examples/shop_sqlite/app.rs"]
mod app;
#[path = "../examples/shop_sqlite/store.rs"]
mod store;

use std::path::PathBuf;
use std::time::Duration;

use rusqlite::Connection;
use symfony_app::http::header::{AUTHORIZATION, CONTENT_TYPE, HeaderValue, LOCATION};
use symfony_app::http::{Method, StatusCode};
use symfony_app::{App, Limits, Request};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};
use tokio::time::timeout;

use store::Store;

const PRODUCT: &str = r#"{"active":true,"id":42,"name":"Produit 42","price":{"amount":4200,"currency":"EUR"},"createdAt":"2026-01-01T00:00:00+00:00","tags":["neuf","promo"]}"#;
const ORDER: &str = r#"{"email":"ada@example.com","lines":[{"sku":"A-1","quantity":2},{"sku":"'); --","quantity":1}],"note":"Bonjour"}"#;

/// A new database, removed at the end of its test.
struct Database(PathBuf);

impl Database {
    fn new(name: &str) -> Self {
        let name = format!("shop-{}-{name}.sqlite", std::process::id());
        let database = Self(std::env::temp_dir().join(name));
        database.remove();
        database
    }

    fn app(&self) -> App<Store> {
        app::app(Store::open(&self.0).unwrap())
    }

    fn remove(&self) {
        for end in ["", "-wal", "-shm"] {
            let mut path = self.0.clone().into_os_string();
            path.push(end);
            drop(std::fs::remove_file(path));
        }
    }
}

impl Drop for Database {
    fn drop(&mut self) {
        self.remove();
    }
}

async fn send(app: &App<Store>, uri: &str, order: Option<&'static str>) -> (u16, String, String) {
    let method = if order.is_some() {
        Method::POST
    } else {
        Method::GET
    };
    let mut request = Request::new(method, uri);
    let token = HeaderValue::from_static("Bearer jeton-essai");
    request.headers.insert(AUTHORIZATION, token);
    let json = HeaderValue::from_static("application/json");
    request.headers.insert(CONTENT_TYPE, json);
    request.body = order.unwrap_or("").into();
    let response = app.handle(request).await;
    let location = response.headers.get(LOCATION);
    let location = location.map_or("", |value| value.to_str().unwrap());
    let body = String::from_utf8(response.body.to_vec()).unwrap();
    (response.status.as_u16(), location.into(), body)
}

#[tokio::test]
async fn the_products_come_from_the_database() {
    let database = Database::new("products");
    let app = database.app();
    let product = send(&app, "/api/products/42", None).await;
    assert_eq!(product, (200, "".into(), PRODUCT.into()));
    assert_eq!(send(&app, "/api/products/1001", None).await.0, 404);

    let uri = "/api/products?page=42&limit=1&sort=price";
    let list =
        format!(r#"{{"items":[{PRODUCT}],"next":"\/api\/products?page=43\u0026sort=price"}}"#);
    assert_eq!(send(&app, uri, None).await, (200, "".into(), list));

    let (_, _, list) = send(&app, "/api/products?limit=4", None).await;
    let positions = [1, 10, 100, 1000].map(|id| list.find(&format!(r#""id":{id},"#)).unwrap());
    assert!(positions.is_sorted(), "The names have the order of texts");

    let end = r#"{"items":[],"next":"\/api\/products?page=102\u0026sort=name"}"#;
    let (status, _, list) = send(&app, "/api/products?page=101&limit=10", None).await;
    assert_eq!((status, list.as_str()), (200, end));
    for page in [i64::MAX, 1 << 62] {
        let uri = format!("/api/products?page={page}&limit=3");
        assert_eq!(send(&app, &uri, None).await.0, 500);
    }
}

#[tokio::test]
async fn an_order_is_saved_with_all_its_lines_or_not_at_all() {
    let database = Database::new("orders");
    let app = database.app();
    for id in 1..=2 {
        let created = (
            201,
            format!("/api/products/{id}"),
            format!(r#"{{"id":{id},"lines":2}}"#),
        );
        assert_eq!(send(&app, "/api/orders", Some(ORDER)).await, created);
    }
    let connection = Connection::open(&database.0).unwrap();
    let count = |table: &str| {
        let sql = format!("SELECT count(*) FROM {table}");
        connection
            .query_row(&sql, [], |row| row.get::<_, i64>(0))
            .unwrap()
    };
    let saved: (String, String, i64) = connection
        .query_row(
            "SELECT email, sku, quantity FROM orders JOIN order_lines ON order_id = id WHERE id = 2 AND position = 1",
            [],
            |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)),
        )
        .unwrap();
    assert_eq!(saved, ("ada@example.com".into(), "'); --".into(), 1));

    let refuse = "CREATE TRIGGER refuse BEFORE INSERT ON order_lines WHEN new.position = 1 BEGIN SELECT RAISE(ABORT, 'no'); END";
    connection.execute_batch(refuse).unwrap();
    assert_eq!(send(&app, "/api/orders", Some(ORDER)).await.0, 500);
    assert_eq!((count("orders"), count("order_lines")), (2, 4));
    connection.execute_batch("DROP TRIGGER refuse").unwrap();
    assert_eq!(send(&app, "/api/orders", Some(ORDER)).await.0, 201);
}

/// This test has only one thread for the network.
#[tokio::test]
async fn an_order_that_waits_for_the_database_does_not_stop_the_other_requests() {
    let database = Database::new("waiting");
    let app = database.app();
    let other = Connection::open(&database.0).unwrap();
    other.execute_batch("BEGIN IMMEDIATE").unwrap();
    let order = async {
        assert_eq!(send(&app, "/api/orders", Some(ORDER)).await.0, 201);
    };
    let mut order = Box::pin(order);
    let wait = timeout(Duration::from_millis(50), &mut order).await;
    assert!(wait.is_err(), "The other connection has the lock");
    let status = send(&app, "/api/products/42", None).await.0;
    assert_eq!(status, StatusCode::OK.as_u16());
    other.execute_batch("COMMIT").unwrap();
    order.await;
}

/// The client would send its order again after this error.
#[tokio::test]
async fn an_order_with_an_error_503_is_not_saved() {
    let database = Database::new("late");
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let address = listener.local_addr().unwrap();
    let limits = Limits {
        controller: Duration::from_millis(200),
        ..Limits::default()
    };
    let server = database.app();
    tokio::spawn(server.serve_with(limits, listener, std::future::pending()));
    let order = async || {
        let size = ORDER.len();
        let request = format!(
            "POST /api/orders HTTP/1.1\r\nHost: a\r\nConnection: close\r\nAuthorization: Bearer jeton-essai\r\nContent-Type: application/json\r\nContent-Length: {size}\r\n\r\n{ORDER}"
        );
        let mut client = TcpStream::connect(address).await.unwrap();
        client.write_all(request.as_bytes()).await.unwrap();
        let mut response = String::new();
        client.read_to_string(&mut response).await.unwrap();
        response
    };
    let other = Connection::open(&database.0).unwrap();
    other.execute_batch("BEGIN IMMEDIATE").unwrap();
    // The first one waits for the other connection, and the second for the first.
    let (first, second) = tokio::join!(order(), order());
    for response in [first, second] {
        assert!(response.starts_with("HTTP/1.1 503 "), "{response}");
    }
    other.execute_batch("COMMIT").unwrap();

    // The writer takes the orders in their turn, so this one is after the others.
    let response = order().await;
    assert!(response.starts_with("HTTP/1.1 201 "), "{response}");
    assert!(response.ends_with(r#"{"id":1,"lines":2}"#), "{response}");
}
