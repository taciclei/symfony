//! Serve an application on HTTP/1.1.

use std::convert::Infallible;
use std::sync::Arc;
use std::time::Duration;

use bytes::{Bytes, BytesMut};
use http::StatusCode;
use http_body_util::{BodyExt, Full};
use hyper::body::{Body, Incoming};
use hyper::server::conn::http1;
use hyper::service::service_fn;
use hyper_util::rt::{TokioIo, TokioTimer};
use hyper_util::server::graceful::GracefulShutdown;
use tokio::net::TcpListener;
use tokio::sync::Semaphore;

use crate::app::{App, log};
use crate::error::Error;
use crate::limits::{Budget, Share};
use crate::patient::Patient;
use crate::request::Request;
use crate::response::Response;
use crate::unread::{Client, Unread};

/// What a client can use of the server. The time limits are for one request of a
/// connection.
///
/// ```
/// use std::time::Duration;
/// use symfony_app::Limits;
///
/// let limits = Limits {
///     body: 1024 * 1024,
///     controller: Duration::from_secs(5),
///     ..Limits::default()
/// };
/// ```
#[derive(Clone, Debug)]
pub struct Limits {
    /// The open connections. The next ones wait until one of them closes: the
    /// system keeps them, and the server has not accepted them yet.
    pub connections: usize,
    /// The bytes of the first line and of the headers, or a 431. The server can
    /// keep as much for each connection.
    pub head: usize,
    /// The bytes of a body, or a 413. The default is "post_max_size" in PHP.
    pub body: usize,
    /// The bytes of the bodies of all the open requests, or a 503. Reading a
    /// JSON body can take more: see the README.
    pub bodies: usize,
    /// The bytes of the lists and the texts that are made from a body, or a 413.
    /// A list of "{}" takes much more memory than its JSON. The first 16 KiB are
    /// not counted.
    pub values: usize,
    /// The same for all the open requests, or a 503. It includes the validation
    /// errors that the clients have not read yet, from 16 KiB.
    pub all_values: usize,
    /// The bytes of the responses that the clients have not read yet, from 16 KiB
    /// each. After it, the slowest clients lose their connection: the controllers
    /// have already done their work, so an error would be wrong.
    pub responses: usize,
    /// The time to send the headers. An idle connection closes after it.
    pub head_time: Duration,
    /// The time to send the body, or a 408.
    pub body_time: Duration,
    /// The time of the listeners, the firewall and the controller, or a 503.
    /// The default is "max_execution_time" in PHP. It only stops a controller
    /// that waits: nothing can interrupt the one that blocks its thread.
    pub controller: Duration,
    /// How long a client can stop reading its responses.
    pub reading: Duration,
    /// The time of the open requests when the server stops.
    pub shutdown: Duration,
}

impl Default for Limits {
    fn default() -> Self {
        Self {
            // Linux gives 1024 files at most to a program by default.
            connections: 512,
            head: 64 * 1024,
            body: 8 * 1024 * 1024,
            bodies: 64 * 1024 * 1024,
            // The "memory_limit" of PHP, which takes more memory for a value.
            values: 128 * 1024 * 1024,
            all_values: 256 * 1024 * 1024,
            responses: 128 * 1024 * 1024,
            head_time: Duration::from_secs(30),
            body_time: Duration::from_secs(60),
            controller: Duration::from_secs(30),
            reading: Duration::from_secs(30),
            shutdown: Duration::from_secs(30),
        }
    }
}

impl<S: Send + Sync + 'static> App<S> {
    /// Answer the clients of this socket until the future ends, then finish the
    /// open requests. Use `std::future::pending()` to never stop.
    pub async fn serve(self, listener: TcpListener, end: impl Future<Output = ()>) {
        self.serve_with(Limits::default(), listener, end).await;
    }

    /// The same with other limits.
    pub async fn serve_with(
        self,
        limits: Limits,
        listener: TcpListener,
        end: impl Future<Output = ()>,
    ) {
        let places = limits.connections.clamp(1, Semaphore::MAX_PERMITS);
        let places = Arc::new(Semaphore::new(places));
        let server = Arc::new(Server {
            app: self,
            bodies: Budget::new(limits.bodies),
            values: Budget::new(limits.all_values),
            unread: Unread::new(limits.responses),
            limits,
        });
        let limits = &server.limits;
        let mut http = http1::Builder::new();
        http.timer(TokioTimer::new())
            .header_read_timeout(limits.head_time)
            // The smallest value that hyper accepts.
            .max_buf_size(limits.head.max(8192));
        let connections = GracefulShutdown::new();
        let mut end = std::pin::pin!(end);
        loop {
            let accept = async {
                let place = places.clone().acquire_owned().await;
                (place, listener.accept().await)
            };
            let (place, stream) = tokio::select! {
                (place, accepted) = accept => match accepted {
                    Ok((stream, _)) => (place, stream),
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
            let client = Arc::new(Client::default());
            let stream = TokioIo::new(Patient::new(stream, limits.reading, client.clone()));
            let (answers, reader) = (server.clone(), client.clone());
            let service = service_fn(move |request| {
                let (server, reader) = (answers.clone(), reader.clone());
                async move {
                    let mut response = server.answer(request).await;
                    response.body = server.unread.keep(&reader, response.body);
                    Ok::<_, Infallible>(output(response))
                }
            });
            let connection = connections.watch(http.serve_connection(stream, service));
            let connected = server.unread.connect(&client);
            let task = tokio::spawn(async move {
                // An error here is a client that left or that does not speak HTTP.
                drop(connection.await);
                drop((connected, place));
            });
            client.runs(task.abort_handle());
        }
        drop(listener);
        let _ = tokio::time::timeout(limits.shutdown, connections.shutdown()).await;
    }
}

struct Server<S> {
    app: App<S>,
    limits: Limits,
    bodies: Arc<Budget>,
    values: Arc<Budget>,
    unread: Arc<Unread>,
}

impl<S: Send + Sync + 'static> Server<S> {
    async fn answer(&self, request: hyper::Request<Incoming>) -> Response {
        let (head, body) = request.into_parts();
        let uri = head.uri.path_and_query().map_or("/", |uri| uri.as_str());
        let mut request = Request::new(head.method, uri);
        request.headers = head.headers;
        // The bytes of the body are free again when this function returns.
        let share = self.bodies.share(self.limits.body);
        match self.read(body, &share).await {
            Ok(body) => {
                // Only these two give values, and errors that can be large.
                if !(body.is_empty() && request.query.is_empty()) {
                    request.values = Some(Arc::new(self.values.share(self.limits.values)));
                }
                request.body = body;
                self.app
                    .handle_within(request, self.limits.controller)
                    .await
            }
            Err(status) => self.app.finish(&request, Err(Error::http(status))),
        }
    }

    async fn read(&self, body: Incoming, share: &Share) -> Result<Bytes, StatusCode> {
        // Most requests have no body, and no reason to start a timer.
        if body.is_end_stream() {
            return Ok(Bytes::new());
        }
        // Refuse a large body before the client sends it.
        if body.size_hint().lower() > self.limits.body as u64 {
            return Err(StatusCode::PAYLOAD_TOO_LARGE);
        }
        let read = self.collect(body, share);
        tokio::time::timeout(self.limits.body_time, read)
            .await
            .unwrap_or(Err(StatusCode::REQUEST_TIMEOUT))
    }

    /// Count the bytes that the client has sent, and not the ones that it only
    /// announces: it could keep the others out without sending anything.
    async fn collect(&self, mut body: Incoming, share: &Share) -> Result<Bytes, StatusCode> {
        let mut first = Bytes::new();
        let mut all = BytesMut::new();
        while let Some(frame) = body.frame().await {
            let frame = frame.map_err(|_| StatusCode::BAD_REQUEST)?;
            let Ok(data) = frame.into_data() else {
                continue;
            };
            let taken = share.take(data.len());
            if taken == Err(StatusCode::SERVICE_UNAVAILABLE) {
                log("[error] The bodies of the requests take too much memory");
            }
            taken?;
            if first.is_empty() && all.is_empty() {
                // Most bodies have one part, which needs no copy.
                first = data;
            } else {
                all.extend_from_slice(&std::mem::take(&mut first));
                all.extend_from_slice(&data);
            }
        }
        Ok(if all.is_empty() { first } else { all.freeze() })
    }
}

fn output(response: Response) -> hyper::Response<Full<Bytes>> {
    let mut output = hyper::Response::new(Full::new(response.body));
    *output.status_mut() = response.status;
    *output.headers_mut() = response.headers;
    output
}
