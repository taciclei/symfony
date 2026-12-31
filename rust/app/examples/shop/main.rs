//! cargo run --release --example shop -- 127.0.0.1:8000

mod app;

use tokio::net::TcpListener;

#[tokio::main]
async fn main() -> std::io::Result<()> {
    let address = std::env::args().nth(1);
    let listener = TcpListener::bind(address.as_deref().unwrap_or("127.0.0.1:8000")).await?;
    let end = async { drop(tokio::signal::ctrl_c().await) };
    app::app().serve(listener, end).await;
    Ok(())
}
