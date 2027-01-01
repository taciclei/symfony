//! Lists whose values take more memory than their JSON, for `benchmarks/memory.py`:
//! cargo run --release --example lists -- 127.0.0.1:8000

use symfony_app::validator::Valid;
use symfony_app::{App, Json, MapRequestPayload, Route, payload};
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

#[tokio::main]
async fn main() -> std::io::Result<()> {
    let address = std::env::args().nth(1).unwrap_or("127.0.0.1:8000".into());
    let listener = TcpListener::bind(address).await?;
    let app = App::new(()).route(Route::post("order", "/api/orders", order));
    app.serve(listener, std::future::pending()).await;
    Ok(())
}
