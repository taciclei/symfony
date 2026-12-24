//! The PHP application with a few routes answered in Rust.

use std::process::ExitCode;

use symfony_server::Server;
use symfony_server::hyper::{Method, Response, StatusCode, header};

fn main() -> ExitCode {
    Server::new()
        .get("/native/{id}", async |call| {
            // Let PHP answer when the parameter is not a number.
            let id: i64 = call.parameter("id").parse().ok()?;
            Response::builder()
                .header(header::CONTENT_TYPE, "application/json")
                .body(format!("{{\"id\":{id}}}").into())
                .ok()
        })
        .route(Method::POST, "/native", async |call| {
            Response::builder()
                .status(StatusCode::CREATED)
                .body(call.body)
                .ok()
        })
        .get("/panic", async |call| match call.query("really") {
            Some(_) => panic!("requested"),
            None => None,
        })
        .run()
}
