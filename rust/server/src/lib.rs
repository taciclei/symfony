//! An application server for Symfony. It owns the network and hands complete
//! requests to PHP workers that keep the booted kernel in memory. Run it
//! behind a web server such as Caddy, which handles TLS and static files.

mod cache;
mod connections;
mod multipart;
mod pool;
mod routes;

use std::convert::Infallible;
use std::io;
use std::os::unix::fs::FileTypeExt;
use std::path::{Path, PathBuf};
use std::sync::Arc;
use std::time::Duration;

use http_body_util::combinators::BoxBody;
use http_body_util::{BodyExt, Channel, Full, LengthLimitError, Limited};
use hyper::body::{Body as _, Bytes, Incoming};
use hyper::header::{self, HeaderMap, HeaderName, HeaderValue};
use hyper::http::request::Parts;
use hyper::{Method, Request, Response, StatusCode, Version};
use hyper_util::rt::{TokioIo, TokioTimer};
use hyper_util::server::graceful::GracefulShutdown;
use tokio::io::{AsyncRead, AsyncWrite};
use tokio::net::{TcpListener, UnixListener};
use tokio::sync::{oneshot, watch};
use tokio::time::timeout;

use cache::{Cache, Stored, Turn};
use multipart::Form;
use pool::{Config, Frame, Lease, Pool};
use routes::{Outcome, Routes};

pub use connections::Connections;
pub use hyper;
pub use hyper::body::Bytes as Payload;
pub use routes::Call;

type Body = BoxBody<Bytes, io::Error>;

const USAGE: &str = "Usage: symfony-server [options] <app.php>

The application file returns the kernel, for example:
    <?php require __DIR__.'/vendor/autoload.php'; return new App\\Kernel('prod', false);

Options:
    --listen <address>      host:port or unix:/path (default 127.0.0.1:8080)
    --workers <count>       PHP processes (default: number of CPUs)
    --php <path>            PHP CLI binary (default: php)
    --php-arg <argument>    extra PHP argument, repeatable
    --timeout <seconds>     wait for a worker and for its response (default 30)
    --max-requests <count>  replace a worker after this many requests (default 0, never)
    --max-body <bytes>      largest request body (default 8388608)
    --cache <bytes>         shared cache for public responses (default 0, off)
    --check-routes          list the Symfony routes hidden by Rust routes, then stop";

struct Options {
    listen: String,
    workers: usize,
    max_body: usize,
    cache: usize,
    check_routes: bool,
    pool: Config,
}

fn options(mut args: impl Iterator<Item = String>) -> Result<Options, String> {
    let mut options = Options {
        listen: "127.0.0.1:8080".into(),
        workers: std::thread::available_parallelism().map_or(4, usize::from),
        max_body: 8 << 20,
        cache: 0,
        check_routes: false,
        pool: Config {
            php: "php".into(),
            php_args: Vec::new(),
            app: PathBuf::new(),
            max_requests: 0,
            request_timeout: Duration::from_secs(30),
        },
    };
    let mut app = None;
    while let Some(name) = args.next() {
        if !name.starts_with("--") {
            if app.replace(name).is_some() {
                return Err("Pass a single application file.".into());
            }
            continue;
        }
        if name == "--check-routes" {
            options.check_routes = true;
            continue;
        }
        let value = args.next().ok_or(format!("Missing value for {name}."))?;
        let number = || {
            value
                .parse::<usize>()
                .map_err(|_| format!("Invalid number for {name}."))
        };
        match name.as_str() {
            "--listen" => options.listen = value,
            "--workers" => options.workers = number()?,
            "--php" => options.pool.php = value,
            "--php-arg" => options.pool.php_args.push(value),
            "--timeout" => options.pool.request_timeout = Duration::from_secs(number()? as u64),
            "--max-requests" => options.pool.max_requests = number()?,
            "--max-body" => options.max_body = number()?,
            "--cache" => options.cache = number()?,
            _ => return Err(format!("Unknown option {name}.")),
        }
    }
    if !(1..=1024).contains(&options.workers) {
        return Err("Choose between 1 and 1024 workers.".into());
    }
    if options.max_body > 1 << 30 {
        return Err("The largest request body is limited to 1 GiB.".into());
    }
    options.pool.app = app.ok_or("Missing application file.")?.into();
    Ok(options)
}

struct App {
    pool: Arc<Pool>,
    cache: Option<Cache>,
    max_body: usize,
    routes: Routes,
}

fn whole(body: Bytes) -> Body {
    Full::new(body).map_err(|never| match never {}).boxed()
}

fn plain(status: StatusCode) -> Response<Body> {
    let text = status.canonical_reason().unwrap_or("Error");
    let mut response = Response::new(whole(Bytes::from(text)));
    *response.status_mut() = status;
    response.headers_mut().insert(
        header::CONTENT_TYPE,
        HeaderValue::from_static("text/plain; charset=utf-8"),
    );
    response
}

/// Name an HTTP header as PHP does. Underscores are ambiguous once mapped,
/// and "Proxy" would set HTTP_PROXY.
fn server_name(name: &HeaderName) -> Option<String> {
    let name = name.as_str();
    if name.contains('_') || name == "proxy" {
        return None;
    }
    let upper = name.replace('-', "_").to_ascii_uppercase();
    Some(match upper.as_str() {
        "CONTENT_TYPE" | "CONTENT_LENGTH" => upper,
        _ => format!("HTTP_{upper}"),
    })
}

/// Encode $_SERVER with PHP's serialization format, read by one C function.
#[derive(Default)]
struct ServerParams {
    count: usize,
    data: Vec<u8>,
}

impl ServerParams {
    fn string(&mut self, bytes: &[u8]) {
        self.data
            .extend_from_slice(format!("s:{}:\"", bytes.len()).as_bytes());
        self.data.extend_from_slice(bytes);
        self.data.extend_from_slice(b"\";");
    }

    fn add(&mut self, name: &str, value: &[u8]) {
        self.count += 1;
        self.string(name.as_bytes());
        self.string(value);
    }

    fn finish(self) -> Vec<u8> {
        let mut result = format!("a:{}:{{", self.count).into_bytes();
        result.extend_from_slice(&self.data);
        result.push(b'}');
        result
    }
}

/// Internal names contain a space, which no request header can produce.
fn form_params(params: &mut ServerParams, form: &Form) {
    params.add("symfony form", form.fields.as_bytes());
    for (index, file) in form.files.iter().enumerate() {
        let position = format!("{} {}", file.start, file.length);
        params.add(&format!("symfony file {index}"), position.as_bytes());
        params.add(&format!("symfony name {index}"), &file.filename);
        params.add(&format!("symfony type {index}"), &file.media_type);
        params.add(&format!("symfony field {index}"), file.name.as_bytes());
    }
}

fn server_params(
    head: &hyper::http::request::Parts,
    peer: &str,
    body: usize,
    form: Option<&Form>,
) -> Vec<u8> {
    let mut params = ServerParams::default();
    let target = head.uri.path_and_query().map_or("/", |v| v.as_str());
    let host = head
        .headers
        .get(header::HOST)
        .and_then(|v| v.to_str().ok())
        .and_then(|v| v.parse::<hyper::http::uri::Authority>().ok());
    let port = host.as_ref().and_then(|h| h.port_u16()).unwrap_or(80);
    let protocol = match head.version {
        Version::HTTP_10 => "HTTP/1.0",
        _ => "HTTP/1.1",
    };
    params.add("REQUEST_METHOD", head.method.as_str().as_bytes());
    params.add("REQUEST_URI", target.as_bytes());
    params.add("QUERY_STRING", head.uri.query().unwrap_or("").as_bytes());
    params.add("SERVER_PROTOCOL", protocol.as_bytes());
    params.add("SERVER_SOFTWARE", b"symfony-server");
    params.add("REMOTE_ADDR", peer.as_bytes());
    let name = host.as_ref().map_or("localhost", |h| h.host());
    params.add("SERVER_NAME", name.as_bytes());
    params.add("SERVER_PORT", port.to_string().as_bytes());
    for name in head.headers.keys() {
        let Some(key) = server_name(name) else {
            continue;
        };
        if name == header::CONTENT_LENGTH {
            continue;
        }
        let glue: &[u8] = if name == header::COOKIE { b"; " } else { b", " };
        let values: Vec<_> = head
            .headers
            .get_all(name)
            .iter()
            .map(|v| v.as_bytes())
            .collect();
        params.add(&key, &values.join(glue));
    }
    if body > 0 || head.headers.contains_key(header::CONTENT_LENGTH) {
        params.add("CONTENT_LENGTH", body.to_string().as_bytes());
    }
    if let Some(form) = form {
        form_params(&mut params, form);
    }
    params.finish()
}

/// Read "status NUL (name NUL value NUL)*" as written by the worker.
fn response_head(bytes: &[u8]) -> Option<(StatusCode, HeaderMap)> {
    let mut fields = bytes.strip_suffix(&[0])?.split(|b| *b == 0);
    let status = StatusCode::from_bytes(fields.next()?).ok()?;
    let mut headers = HeaderMap::new();
    while let Some(name) = fields.next() {
        let name = HeaderName::from_bytes(name).ok()?;
        let value = HeaderValue::from_bytes(fields.next()?).ok()?;
        // The connection and the message framing belong to this server.
        if name != header::CONNECTION && name != header::TRANSFER_ENCODING {
            headers.append(name, value);
        }
    }
    Some((status, headers))
}

enum Reply {
    Full(StatusCode, HeaderMap, Bytes),
    Stream(StatusCode, HeaderMap, Channel<Bytes, io::Error>),
    Failed(StatusCode),
}

fn full(frame: &Frame) -> Option<Reply> {
    let size = u32::from_le_bytes(*frame.payload.first_chunk::<4>()?) as usize;
    let end = size.checked_add(4)?;
    let (status, headers) = response_head(frame.payload.get(4..end)?)?;
    Some(Reply::Full(status, headers, frame.payload.slice(end..)))
}

// This task outlives the connection. A client that leaves early must not
// cost a worker, unless the response is a stream that may never end.
async fn exchange(
    mut lease: Lease,
    server: Vec<u8>,
    body: Bytes,
    limit: Duration,
    reply: oneshot::Sender<Reply>,
) {
    let first = timeout(limit, async {
        lease.write(&server, &body).await?;
        lease.read().await
    });
    let frame = match first.await {
        Ok(Ok(frame)) => frame,
        Ok(Err(_)) => {
            let _ = reply.send(Reply::Failed(StatusCode::BAD_GATEWAY));
            return;
        }
        Err(_) => {
            let _ = reply.send(Reply::Failed(StatusCode::GATEWAY_TIMEOUT));
            return;
        }
    };
    if matches!(frame.kind, b'F' | b'G') {
        let result = full(&frame).unwrap_or(Reply::Failed(StatusCode::BAD_GATEWAY));
        let _ = reply.send(result);
        // "G" also means that nothing is left to do for this request.
        if frame.kind == b'G' {
            return lease.release();
        }
        return lease.finish().await;
    }
    let Some((status, headers)) = response_head(&frame.payload).filter(|_| frame.kind == b'H')
    else {
        let _ = reply.send(Reply::Failed(StatusCode::BAD_GATEWAY));
        return;
    };
    let (mut sender, channel) = Channel::new(8);
    if reply.send(Reply::Stream(status, headers, channel)).is_err() {
        return;
    }
    loop {
        match lease.read().await {
            Ok(frame) if frame.kind == b'D' => {
                if sender.send_data(frame.payload).await.is_err() {
                    return;
                }
            }
            Ok(frame) if frame.kind == b'E' => break,
            // Break the connection rather than end a partial response. An
            // error discards the data that is not written yet, so wait a
            // moment. The next worker does not wait.
            _ => {
                drop(lease);
                tokio::time::sleep(Duration::from_millis(100)).await;
                return sender.abort(io::ErrorKind::BrokenPipe.into());
            }
        }
    }
    drop(sender);
    lease.finish().await;
}

fn respond(status: StatusCode, headers: HeaderMap, body: Body) -> Response<Body> {
    let mut response = Response::new(body);
    *response.status_mut() = status;
    *response.headers_mut() = headers;
    response
}

fn cached(request: &HeaderMap, page: cache::Stored) -> Response<Body> {
    let age = HeaderValue::from(page.age().as_secs());
    let fresh = cache::not_modified(request, &page);
    let mut headers = page.headers;
    headers.insert(header::AGE, age);
    if fresh {
        headers.remove(header::CONTENT_TYPE);
        headers.remove(header::CONTENT_LENGTH);
        return respond(StatusCode::NOT_MODIFIED, headers, whole(Bytes::new()));
    }
    respond(page.status, headers, whole(page.body))
}

/// Closing a connection with unread data resets it, and the client can lose
/// the response. Read a refused body for a moment, without keeping it.
async fn refuse(body: &mut Incoming, status: StatusCode) -> Response<Body> {
    let _ = timeout(Duration::from_secs(2), async {
        let mut left = 64_usize << 20;
        while let Some(Ok(frame)) = body.frame().await {
            left = left.saturating_sub(frame.data_ref().map_or(0, Bytes::len));
            if left == 0 {
                break;
            }
        }
    })
    .await;
    plain(status)
}

/// Send a complete request to a PHP worker.
async fn forward(app: &App, head: &Parts, peer: &str, body: Bytes) -> Reply {
    let form = if multipart::is_form(&head.headers) {
        match multipart::parse(&head.headers, &body) {
            Some(form) => Some(form),
            None => return Reply::Failed(StatusCode::BAD_REQUEST),
        }
    } else {
        None
    };
    let server = server_params(head, peer, body.len(), form.as_ref());
    let Some(lease) = app.pool.lease().await else {
        return Reply::Failed(StatusCode::SERVICE_UNAVAILABLE);
    };
    let (sender, reply) = oneshot::channel();
    let limit = app.pool.request_timeout();
    tokio::spawn(exchange(lease, server, body, limit, sender));
    reply
        .await
        .unwrap_or(Reply::Failed(StatusCode::BAD_GATEWAY))
}

/// Answer from an expired page. One request replaces it and the others wait,
/// so a popular page does not take every worker when it expires. None sends
/// this request to PHP: the page is not shared anymore, or its replacement
/// failed.
async fn expired(
    app: &Arc<App>,
    head: &Parts,
    peer: &Arc<str>,
    key: &[u8],
    page: Stored,
    turn: Turn,
) -> Option<Response<Body>> {
    let usable = page.while_revalidate();
    match turn {
        Turn::Lead(done) => {
            // This task finishes even if the client leaves.
            let task = tokio::spawn(replace(
                app.clone(),
                head.clone(),
                peer.clone(),
                key.to_vec(),
                page.clone(),
                done,
            ));
            if usable {
                return Some(cached(&head.headers, page));
            }
            let failed = |_| plain(StatusCode::INTERNAL_SERVER_ERROR);
            Some(task.await.unwrap_or_else(failed))
        }
        Turn::Wait(_) if usable => Some(cached(&head.headers, page)),
        Turn::Wait(mut done) => {
            let result = timeout(app.pool.request_timeout(), done.changed()).await;
            if matches!(result, Ok(Ok(()))) && *done.borrow() && page.if_error() {
                return Some(cached(&head.headers, page));
            }
            let page = app.cache.as_ref()?.get(key, &head.headers)?;
            Some(cached(&head.headers, page))
        }
    }
}

async fn replace(
    app: Arc<App>,
    mut head: Parts,
    peer: Arc<str>,
    key: Vec<u8>,
    old: Stored,
    done: watch::Sender<bool>,
) -> Response<Body> {
    let Some(cache) = app.cache.as_ref() else {
        return plain(StatusCode::INTERNAL_SERVER_ERROR);
    };
    let asked = head.headers.clone();
    // The other clients need the page, not a 304 for this one.
    head.headers.remove(header::IF_NONE_MATCH);
    head.headers.remove(header::IF_MODIFIED_SINCE);
    let reply = forward(&app, &head, &peer, Bytes::new()).await;
    let (Reply::Full(status, ..) | Reply::Stream(status, ..) | Reply::Failed(status)) = &reply;
    if matches!(status.as_u16(), 500 | 502 | 503 | 504) {
        let _ = done.send(true);
        if old.if_error() {
            return cached(&asked, old);
        }
    }
    match reply {
        Reply::Failed(status) => plain(status),
        Reply::Stream(status, mut headers, channel) => {
            headers.remove(header::CONTENT_LENGTH);
            cache.remove(&key, &old);
            respond(status, headers, channel.boxed())
        }
        Reply::Full(status, mut headers, body) => {
            headers.remove(header::CONTENT_LENGTH);
            cache.put(&key, &head.headers, status, &headers, &body, Some(&old));
            if let Some(page) = cache.get(&key, &asked) {
                return cached(&asked, page);
            }
            if !*done.borrow() {
                cache.remove(&key, &old);
            }
            respond(status, headers, whole(body))
        }
    }
}

async fn handle(app: Arc<App>, peer: Arc<str>, request: Request<Incoming>) -> Response<Body> {
    let (head, mut body) = request.into_parts();
    if head.method == Method::CONNECT {
        return plain(StatusCode::METHOD_NOT_ALLOWED);
    }
    let cache = app.cache.as_ref();
    let key = cache
        .map(|_| cache::key(&head.uri, &head.headers))
        .unwrap_or_default();
    let readable = cache::readable(&head.method, &head.headers);
    let native = app.routes.find(&head.method, head.uri.path());
    if native.is_none()
        && let Some(cache) = cache
        && readable
    {
        // Only a GET without a body can replace a page.
        if head.method == Method::GET && body.is_end_stream() {
            match cache.claim(&key, &head.headers) {
                Some((page, None)) => return cached(&head.headers, page),
                Some((page, Some(turn))) => {
                    if let Some(response) = expired(&app, &head, &peer, &key, page, turn).await {
                        return response;
                    }
                }
                None => {}
            }
        } else if let Some(page) = cache.get(&key, &head.headers) {
            return cached(&head.headers, page);
        }
    }
    let limit = app.pool.request_timeout();
    let body = match timeout(limit, Limited::new(&mut body, app.max_body).collect()).await {
        Ok(Ok(body)) => body.to_bytes(),
        Ok(Err(e)) if e.is::<LengthLimitError>() => {
            return refuse(&mut body, StatusCode::PAYLOAD_TOO_LARGE).await;
        }
        Ok(Err(_)) => return plain(StatusCode::BAD_REQUEST),
        Err(_) => return plain(StatusCode::REQUEST_TIMEOUT),
    };
    if let Some(native) = native {
        let answer = native.call(&head, body.clone(), peer.clone());
        match timeout(limit, answer).await {
            Ok(Outcome::Answer(response)) => {
                if let Some(cache) = cache
                    && !head.method.is_safe()
                    && response.status().as_u16() < 400
                {
                    cache.forget(&key);
                }
                return response.map(whole);
            }
            Ok(Outcome::Php) => {}
            Ok(Outcome::Panicked) => return plain(StatusCode::INTERNAL_SERVER_ERROR),
            Err(_) => return plain(StatusCode::GATEWAY_TIMEOUT),
        }
    }
    let reply = forward(&app, &head, &peer, body).await;
    let is_head = head.method == Method::HEAD;
    match reply {
        Reply::Failed(status) => plain(status),
        Reply::Stream(status, mut headers, channel) => {
            headers.remove(header::CONTENT_LENGTH);
            respond(status, headers, channel.boxed())
        }
        Reply::Full(status, mut headers, body) => {
            // A HEAD response keeps the length of the omitted body.
            if !is_head {
                headers.remove(header::CONTENT_LENGTH);
            }
            if let Some(cache) = cache {
                if readable && !is_head {
                    cache.put(&key, &head.headers, status, &headers, &body, None);
                } else if !head.method.is_safe() && status.as_u16() < 400 {
                    cache.forget(&key);
                }
            }
            respond(status, headers, whole(body))
        }
    }
}

fn serve<S>(app: &Arc<App>, graceful: &GracefulShutdown, stream: S, peer: Arc<str>)
where
    S: AsyncRead + AsyncWrite + Unpin + Send + 'static,
{
    let app = app.clone();
    let service = hyper::service::service_fn(move |request| {
        let (app, peer) = (app.clone(), peer.clone());
        async move { Ok::<_, Infallible>(handle(app, peer, request).await) }
    });
    let connection = hyper::server::conn::http1::Builder::new()
        .timer(TokioTimer::new())
        .header_read_timeout(Duration::from_secs(30))
        .serve_connection(TokioIo::new(stream), service);
    let connection = graceful.watch(connection);
    tokio::spawn(async move {
        // A closed or invalid connection only concerns its client.
        let _ = connection.await;
    });
}

enum Listener {
    Tcp(TcpListener),
    Unix(UnixListener, PathBuf),
}

async fn bind(address: &str) -> io::Result<Listener> {
    let Some(path) = address.strip_prefix("unix:") else {
        return Ok(Listener::Tcp(TcpListener::bind(address).await?));
    };
    let path = Path::new(path);
    // Remove the socket of a stopped server, never another kind of file.
    if std::fs::symlink_metadata(path).is_ok_and(|m| m.file_type().is_socket())
        && std::os::unix::net::UnixStream::connect(path).is_err()
    {
        std::fs::remove_file(path)?;
    }
    Ok(Listener::Unix(UnixListener::bind(path)?, path.to_owned()))
}

async fn accept(listener: &Listener, app: &Arc<App>, graceful: &GracefulShutdown) {
    loop {
        let result = match listener {
            Listener::Tcp(listener) => listener.accept().await.map(|(stream, peer)| {
                let _ = stream.set_nodelay(true);
                serve(app, graceful, stream, peer.ip().to_string().into());
            }),
            // The web server runs on this host.
            Listener::Unix(listener, _) => listener
                .accept()
                .await
                .map(|(stream, _)| serve(app, graceful, stream, "127.0.0.1".into())),
        };
        if let Err(e) = result {
            // Out of file descriptors, for example. Do not spin.
            eprintln!("symfony-server: accept: {e}");
            tokio::time::sleep(Duration::from_millis(100)).await;
        }
    }
}

/// Only this program knows its routes, and only PHP knows the others.
fn check_routes(config: &Config, routes: &Routes) -> std::process::ExitCode {
    let code = include_str!("check-routes.php").trim_start_matches("<?php");
    let status = std::process::Command::new(&config.php)
        .args(["-d", "display_errors=stderr"])
        .args(&config.php_args)
        .args(["-r", code, "--"])
        .arg(&config.app)
        .args(routes.list())
        .status();
    match status {
        Ok(status) if status.success() => std::process::ExitCode::SUCCESS,
        Ok(_) => std::process::ExitCode::FAILURE,
        Err(e) => {
            eprintln!("symfony-server: unable to start PHP: {e}");
            std::process::ExitCode::FAILURE
        }
    }
}

async fn run(options: Options, routes: Routes) -> io::Result<()> {
    use tokio::signal::unix::{SignalKind, signal};
    let mut terminate = signal(SignalKind::terminate())?;
    let mut interrupt = signal(SignalKind::interrupt())?;
    let listener = bind(&options.listen).await?;
    let pool = Pool::start(options.pool, options.workers).await?;
    let app = Arc::new(App {
        pool,
        cache: (options.cache > 0).then(|| Cache::new(options.cache)),
        max_body: options.max_body,
        routes,
    });
    let graceful = GracefulShutdown::new();
    let address = match &listener {
        Listener::Tcp(l) => l.local_addr()?.to_string(),
        Listener::Unix(_, path) => format!("unix:{}", path.display()),
    };
    eprintln!(
        "symfony-server: listening on {address} with {} workers",
        options.workers
    );
    if let Some(reason) = app.pool.separate().await {
        eprintln!("symfony-server: the workers do not share OPcache: {reason}");
    }
    tokio::select! {
        () = accept(&listener, &app, &graceful) => {}
        _ = terminate.recv() => {}
        _ = interrupt.recv() => {}
    }
    if let Listener::Unix(_, path) = &listener {
        let _ = std::fs::remove_file(path);
    }
    drop(listener);
    app.pool.close();
    // Finish the current responses, then their kernel.terminate listeners.
    let _ = timeout(app.pool.request_timeout(), async {
        graceful.shutdown().await;
        app.pool.drain(options.workers).await;
    })
    .await;
    Ok(())
}

/// The PHP application, with optional routes written in Rust.
///
/// ```no_run
/// use symfony_server::hyper::Response;
///
/// fn main() -> std::process::ExitCode {
///     symfony_server::Server::new()
///         .get("/hello/{name}", async |call| {
///             Some(Response::new(format!("Hello {}", call.parameter("name")).into()))
///         })
///         .run()
/// }
/// ```
#[derive(Default)]
pub struct Server {
    routes: Routes,
}

impl Server {
    pub fn new() -> Self {
        Self::default()
    }

    /// Answer GET and HEAD requests. See [`Server::route`].
    pub fn get<F, A>(self, path: &'static str, handler: F) -> Self
    where
        F: Fn(Call) -> A + Send + Sync + 'static,
        A: Future<Output = Option<Response<Bytes>>> + Send + 'static,
    {
        self.route(Method::GET, path, handler)
    }

    /// Parameters such as "{id}" take a whole path segment. The first match
    /// wins. Return None to let the PHP application handle the request.
    ///
    /// # Panics
    ///
    /// On an invalid path.
    pub fn route<F, A>(mut self, method: Method, path: &'static str, handler: F) -> Self
    where
        F: Fn(Call) -> A + Send + Sync + 'static,
        A: Future<Output = Option<Response<Bytes>>> + Send + 'static,
    {
        self.routes.add(method, path, handler);
        self
    }

    /// Run this before each route added after it. Return the request to go on,
    /// Err(Some(response)) to answer, or Err(None) to let PHP handle it.
    pub fn check<F, A>(mut self, check: F) -> Self
    where
        F: Fn(Call) -> A + Send + Sync + 'static,
        A: Future<Output = Result<Call, Option<Response<Bytes>>>> + Send + 'static,
    {
        self.routes.check(check);
        self
    }

    /// Read the command line and serve until a stop signal.
    pub fn run(self) -> std::process::ExitCode {
        let args: Vec<_> = std::env::args().skip(1).collect();
        if args.iter().any(|v| v == "--help" || v == "-h") {
            println!("{USAGE}");
            return std::process::ExitCode::SUCCESS;
        }
        let options = match options(args.into_iter()) {
            Ok(options) => options,
            Err(e) => {
                eprintln!("{e}\n\n{USAGE}");
                return std::process::ExitCode::from(2);
            }
        };
        if options.check_routes {
            if self.routes.is_empty() {
                println!("This program has no Rust routes.");
                return std::process::ExitCode::SUCCESS;
            }
            return check_routes(&options.pool, &self.routes);
        }
        let mut runtime = tokio::runtime::Builder::new_multi_thread();
        if self.routes.is_empty() {
            // PHP needs the other cores.
            runtime.worker_threads(2);
        }
        let result = runtime
            .enable_all()
            .build()
            .and_then(|runtime| runtime.block_on(run(options, self.routes)));
        if let Err(e) = result {
            eprintln!("symfony-server: {e}");
            return std::process::ExitCode::FAILURE;
        }
        std::process::ExitCode::SUCCESS
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn ambiguous_header_names_never_reach_php() {
        let name = |v: &'static str| server_name(&HeaderName::from_static(v));
        assert_eq!(
            name("x-forwarded-for").as_deref(),
            Some("HTTP_X_FORWARDED_FOR")
        );
        assert_eq!(name("content-type").as_deref(), Some("CONTENT_TYPE"));
        assert_eq!(name("x_forwarded_for"), None);
        assert_eq!(name("proxy"), None);
    }

    #[test]
    fn php_strings_carry_their_byte_length() {
        let mut params = ServerParams::default();
        params.add("A", b"\";s:1:\xff");
        assert_eq!(params.finish(), b"a:1:{s:1:\"A\";s:7:\"\";s:1:\xff\";}");
    }

    #[test]
    fn invalid_response_heads_are_refused() {
        let (status, headers) = response_head(b"201\0a\0b\0A\0c\0connection\0x\0").unwrap();
        assert_eq!(
            (status.as_u16(), headers.get_all("a").iter().count()),
            (201, 2)
        );
        assert_eq!(headers.len(), 2);
        for head in [
            &b""[..],
            b"200",
            b"20\0",
            b"200\0a\0",
            b"200\0a\0b\r\nc: d\0",
            b"200\0a b\0c\0",
        ] {
            assert!(response_head(head).is_none(), "{head:?}");
        }
    }

    #[test]
    fn options_reject_mistakes() {
        let parse = |v: &[&str]| options(v.iter().map(|v| v.to_string()));
        assert_eq!(
            parse(&["--workers", "3", "app.php"]).ok().unwrap().workers,
            3
        );
        for bad in [
            &[][..],
            &["a", "b"],
            &["a", "--workers"],
            &["a", "--workers", "0"],
            &["a", "--x", "1"],
        ] {
            assert!(parse(bad).is_err(), "{bad:?}");
        }
    }
}
