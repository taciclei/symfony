//! cargo run --release --example shop_sqlite -- shop.sqlite 127.0.0.1:8000

mod app;
mod store;

use std::error::Error;

use tokio::net::TcpListener;

#[tokio::main]
async fn main() -> Result<(), Box<dyn Error>> {
    let mut arguments = std::env::args().skip(1);
    let path = arguments.next().unwrap_or("shop.sqlite".into());
    let address = arguments.next().unwrap_or("127.0.0.1:8000".into());
    let store = store::Store::open(path.as_ref())?;
    let listener = TcpListener::bind(address).await?;
    let end = async { drop(tokio::signal::ctrl_c().await) };
    app::app(store).serve(listener, end).await;
    Ok(())
}
