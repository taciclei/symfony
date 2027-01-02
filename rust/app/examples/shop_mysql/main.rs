//! The API of `examples/shop_sqlite` with MariaDB. Create the database with
//! `schema.sql`, then:
//! cargo run --release --example shop_mysql -- mysql://root@127.0.0.1/shop 127.0.0.1:8000 16

#[path = "../shop_sqlite/app.rs"]
mod app;
mod store;

use std::error::Error;

use tokio::net::TcpListener;

#[tokio::main]
async fn main() -> Result<(), Box<dyn Error>> {
    let mut arguments = std::env::args().skip(1);
    let url = arguments.next();
    let url = url.unwrap_or("mysql://root@127.0.0.1/shop".into());
    let address = arguments.next().unwrap_or("127.0.0.1:8000".into());
    let connections = arguments.next().unwrap_or("16".into()).parse()?;
    let store = store::Store::open(&url, connections)?;
    let listener = TcpListener::bind(address).await?;
    let end = async { drop(tokio::signal::ctrl_c().await) };
    app::app(store).serve(listener, end).await;
    Ok(())
}
