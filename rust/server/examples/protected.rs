//! Routes in Rust that share connections and check a token first.

use std::process::ExitCode;

use symfony_server::hyper::{Response, StatusCode, header};
use symfony_server::{Connections, Server};

fn main() -> ExitCode {
    // Replace this with a real connection, such as rusqlite::Connection.
    let database = Connections::new(4, || Ok::<_, std::io::Error>(vec![10, 20, 30]));

    Server::new()
        .get("/open", async |_| Some(Response::new("open".into())))
        .check(async |mut call| {
            // Only Symfony can read its sessions.
            if call.headers.contains_key(header::COOKIE) {
                return Err(None);
            }
            let token = call.headers.get(header::AUTHORIZATION);
            if token.is_none_or(|token| token != "Bearer example") {
                let mut response = Response::default();
                *response.status_mut() = StatusCode::UNAUTHORIZED;
                return Err(Some(response));
            }
            call.set_parameter("user", "ada".into());
            Ok(call)
        })
        .get("/stock/{id}", move |call| {
            let database = database.clone();
            async move {
                let id: usize = call.parameter("id").parse().ok()?;
                let stock = database.run(move |rows| Ok(rows.get(id).copied())).await;
                let text = format!("{} {}", call.parameter("user"), stock.ok()??);
                Some(Response::new(text.into()))
            }
        })
        .run()
}
