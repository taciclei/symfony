//! Serve an application on HTTP/1.1.

use std::convert::Infallible;
use std::sync::Arc;
use std::time::Duration;

use bytes::Bytes;
use http::StatusCode;
use http_body_util::{BodyExt, Full, LengthLimitError, Limited};
use hyper::body::{Body, Incoming};
use hyper::server::conn::http1;
use hyper::service::service_fn;
use hyper_util::rt::{TokioIo, TokioTimer};
use hyper_util::server::graceful::GracefulShutdown;
use tokio::net::TcpListener;

use crate::app::{App, log};
use crate::error::Error;
use crate::patient::Patient;
use crate::request::Request;
use crate::response::Response;

/// The default of "post_max_size" in PHP.
const BODY: usize = 8 * 1024 * 1024;
/// How long a client can take to send its headers.
const HEADERS: Duration = Duration::from_secs(30);
/// How long a client can take to send its body.
const BODY_TIME: Duration = Duration::from_secs(60);
/// How long a client can stop reading its responses.
const READING: Duration = Duration::from_secs(30);
/// How long the open requests can take after the end.
const SHUTDOWN: Duration = Duration::from_secs(30);

impl<S: Send + Sync + 'static> App<S> {
    /// Answer the clients of this socket until the future ends, then finish the
    /// open requests. Use `std::future::pending()` to never stop.
    pub async fn serve(self, listener: TcpListener, end: impl Future<Output = ()>) {
        let app = Arc::new(self);
        let connections = GracefulShutdown::new();
        let mut end = std::pin::pin!(end);
        loop {
            let stream = tokio::select! {
                accepted = listener.accept() => match accepted {
                    Ok((stream, _)) => stream,
                    Err(error) => {
                        // Too many open files, for example: let some of them close.
                        log(&format!("[error] Cannot accept a connection: {error}"));
                        tokio::time::sleep(Duration::from_millis(100)).await;
                        continue;
                    }
                },
                () = &mut end => break,
            };
            let _ = stream.set_nodelay(true);
            let app = app.clone();
            let service = service_fn(move |request| {
                let app = app.clone();
                async move { Ok::<_, Infallible>(answer(&app, request).await) }
            });
            let connection = http1::Builder::new()
                .timer(TokioTimer::new())
                .header_read_timeout(HEADERS)
                .serve_connection(TokioIo::new(Patient::new(stream, READING)), service);
            let connection = connections.watch(connection);
            // An error here is a client that left or that does not speak HTTP.
            tokio::spawn(async move { drop(connection.await) });
        }
        drop(listener);
        let _ = tokio::time::timeout(SHUTDOWN, connections.shutdown()).await;
    }
}

async fn answer<S: Send + Sync + 'static>(
    app: &App<S>,
    request: hyper::Request<Incoming>,
) -> hyper::Response<Full<Bytes>> {
    let (head, body) = request.into_parts();
    let uri = head.uri.path_and_query().map_or("/", |uri| uri.as_str());
    let mut request = Request::new(head.method, uri);
    request.headers = head.headers;
    let result = match read(body).await {
        Ok(body) => {
            request.body = body;
            return output(app.handle(request).await);
        }
        Err(status) => Err(Error::http(status)),
    };
    output(app.finish(&request, result))
}

async fn read(body: Incoming) -> Result<Bytes, StatusCode> {
    // Refuse a large body before the client sends it.
    if body.size_hint().lower() > BODY as u64 {
        return Err(StatusCode::PAYLOAD_TOO_LARGE);
    }
    match tokio::time::timeout(BODY_TIME, Limited::new(body, BODY).collect()).await {
        Ok(Ok(body)) => Ok(body.to_bytes()),
        Ok(Err(error)) if error.is::<LengthLimitError>() => Err(StatusCode::PAYLOAD_TOO_LARGE),
        Ok(Err(_)) => Err(StatusCode::BAD_REQUEST),
        Err(_) => Err(StatusCode::REQUEST_TIMEOUT),
    }
}

fn output(response: Response) -> hyper::Response<Full<Bytes>> {
    let mut output = hyper::Response::new(Full::new(response.body));
    *output.status_mut() = response.status;
    *output.headers_mut() = response.headers;
    output
}
