//! Lists whose values take more memory than their JSON, for `benchmarks/memory.py`,
//! and responses of any size, for `benchmarks/unread.py`:
//! cargo run --release --example lists -- 127.0.0.1:8000

use symfony_app::validator::Valid;
use symfony_app::{App, Json, MapRequestPayload, Path, Route, payload};
use tokio::net::TcpListener;

payload! {
    struct Line {
        sku: Option<String>,
        name: Option<String>,
        color: Option<String>,
        size: Option<String>,
    }
}

payload! {
    struct Order {
        #[assert(Valid)]
        lines: Vec<Line> = Vec::new(),
        codes: Vec<String> = Vec::new(),
        groups: Vec<Vec<i64>> = Vec::new(),
    }
}

async fn order(MapRequestPayload(order): MapRequestPayload<Order>) -> Json<[usize; 3]> {
    Json([order.lines.len(), order.codes.len(), order.groups.len()])
}

/// A list of texts of 1 KiB.
async fn texts(Path(count): Path<i64>) -> Json<Vec<String>> {
    Json((0..count).map(|_| "a".repeat(1021)).collect())
}

#[tokio::main]
async fn main() -> std::io::Result<()> {
    let address = std::env::args().nth(1).unwrap_or("127.0.0.1:8000".into());
    let listener = TcpListener::bind(address).await?;
    let app = App::new(())
        .route(Route::post("order", "/api/orders", order))
        .route(Route::get("texts", "/api/texts/{count}", texts));
    app.serve(listener, std::future::pending()).await;
    Ok(())
}
