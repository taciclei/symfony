//! `examples/shop_mysql` with a real database: `benchmarks/mysql.py compare` starts it
//! and runs these tests, one after the other. SHOP_MYSQL is the URL of a database
//! with `examples/shop_mysql/schema.sql`.

#[path = "../examples/shop_sqlite/app.rs"]
mod app;
#[path = "../examples/shop_mysql/store.rs"]
mod store;

use std::time::Duration;

use mysql_async::Conn;
use mysql_async::prelude::Queryable;
use symfony_app::Limits;
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};

use store::Store;

const PRODUCT: &str = r#"{"active":true,"id":42,"name":"Produit 42","price":{"amount":4200,"currency":"EUR"},"createdAt":"2026-01-01T00:00:00+00:00","tags":["neuf","promo"]}"#;
const ORDER: &str = r#"{"email":"ada@example.com","lines":[{"sku":"A-1","quantity":2},{"sku":"'); --","quantity":1}],"note":"Bonjour"}"#;

fn url() -> String {
    std::env::var("SHOP_MYSQL").expect("SHOP_MYSQL is the URL of a database")
}

/// A server whose requests all use the same connection, and end after 200 ms.
struct Shop(String);

impl Shop {
    async fn start() -> Self {
        let app = app::app(Store::open(&url(), 1).unwrap());
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let address = listener.local_addr().unwrap().to_string();
        let limits = Limits {
            controller: Duration::from_millis(200),
            ..Limits::default()
        };
        tokio::spawn(app.serve_with(limits, listener, std::future::pending()));
        Self(address)
    }

    async fn open(&self, path: &str, order: Option<&str>) -> TcpStream {
        let method = if order.is_some() { "POST" } else { "GET" };
        let body = order.unwrap_or("");
        let size = body.len();
        let request = format!(
            "{method} {path} HTTP/1.1\r\nHost: a\r\nConnection: close\r\nAuthorization: Bearer jeton-essai\r\nContent-Type: application/json\r\nContent-Length: {size}\r\n\r\n{body}"
        );
        let mut client = TcpStream::connect(&self.0).await.unwrap();
        client.write_all(request.as_bytes()).await.unwrap();
        client
    }

    /// The status and the body.
    async fn send(&self, path: &str, order: Option<&str>) -> (u16, String) {
        let mut response = String::new();
        let mut client = self.open(path, order).await;
        client.read_to_string(&mut response).await.unwrap();
        let (head, body) = response.split_once("\r\n\r\n").unwrap();
        (head[9..12].parse().unwrap(), body.into())
    }
}

async fn counts(connection: &mut Conn) -> (i64, i64) {
    let sql = "SELECT (SELECT count(*) FROM orders), (SELECT count(*) FROM order_lines)";
    connection.query_first(sql).await.unwrap().unwrap()
}

#[tokio::test]
#[ignore = "needs MariaDB"]
async fn the_products_come_from_the_database() {
    let shop = Shop::start().await;
    let product = shop.send("/api/products/42", None).await;
    assert_eq!(product, (200, PRODUCT.into()));
    assert_eq!(shop.send("/api/products/1001", None).await.0, 404);
    let path = "/api/products?page=42&limit=1&sort=price";
    let list =
        format!(r#"{{"items":[{PRODUCT}],"next":"\/api\/products?page=43\u0026sort=price"}}"#);
    assert_eq!(shop.send(path, None).await, (200, list));
    let path = format!("/api/products?page={}&limit=3", 1_i64 << 62);
    assert_eq!(shop.send(&path, None).await.0, 500);
}

#[tokio::test]
#[ignore = "needs MariaDB"]
async fn an_order_is_saved_with_all_its_lines_or_not_at_all() {
    let (shop, mut other) = (Shop::start().await, Conn::from_url(url()).await.unwrap());
    let (orders, lines) = counts(&mut other).await;
    let refuse = "CREATE TRIGGER refuse BEFORE INSERT ON order_lines FOR EACH ROW IF new.position = 1 THEN SIGNAL SQLSTATE '45000'; END IF";
    other.query_drop(refuse).await.unwrap();
    assert_eq!(shop.send("/api/orders", Some(ORDER)).await.0, 500);
    other.query_drop("DROP TRIGGER refuse").await.unwrap();
    assert_eq!(shop.send("/api/orders", Some(ORDER)).await.0, 201);
    assert_eq!(counts(&mut other).await, (orders + 1, lines + 2));
}

/// The client would send its order again after this error.
#[tokio::test]
#[ignore = "needs MariaDB"]
async fn an_order_with_an_error_503_is_not_saved() {
    let (shop, mut other) = (Shop::start().await, Conn::from_url(url()).await.unwrap());
    let before = counts(&mut other).await;
    let lock = "LOCK TABLES orders READ, order_lines READ";
    other.query_drop(lock).await.unwrap();
    // The first one waits for the other connection, and the second for the first.
    let order = || shop.send("/api/orders", Some(ORDER));
    let (first, second) = tokio::join!(order(), order());
    assert_eq!((first.0, second.0), (503, 503));
    other.query_drop("UNLOCK TABLES").await.unwrap();
    assert_eq!(shop.send("/api/products/42", None).await.0, 200);
    assert_eq!(counts(&mut other).await, before);
}

/// The answer of a query that was stopped must not stay in its connection.
#[tokio::test]
#[ignore = "needs MariaDB"]
async fn a_request_never_reads_the_answer_of_the_one_before() {
    let (shop, mut other) = (Shop::start().await, Conn::from_url(url()).await.unwrap());
    assert_eq!(shop.send("/api/products/1", None).await.0, 200);
    for client_leaves in [false, true] {
        let lock = "LOCK TABLES products WRITE, tags WRITE";
        other.query_drop(lock).await.unwrap();
        if client_leaves {
            let client = shop.open("/api/products/1", None).await;
            tokio::time::sleep(Duration::from_millis(50)).await;
            drop(client);
            tokio::time::sleep(Duration::from_millis(50)).await;
        } else {
            assert_eq!(shop.send("/api/products/1", None).await.0, 503);
        }
        other.query_drop("UNLOCK TABLES").await.unwrap();
        let product = shop.send("/api/products/42", None).await;
        assert_eq!(product, (200, PRODUCT.into()));
    }
}
