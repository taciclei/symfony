//! PHP workers. Each one keeps a booted kernel and serves a request at a time.

use std::io;
use std::os::fd::OwnedFd;
use std::path::PathBuf;
use std::process::Stdio;
use std::sync::Arc;
use std::sync::Mutex;
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::Duration;

use bytes::BytesMut;
use hyper::body::{Buf, Bytes};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::UnixStream;
use tokio::process::{Child, Command};
use tokio::sync::Semaphore;
use tokio::time::timeout;

const WORKER: &str = include_str!("worker.php");
const MAX_FRAME: usize = 256 << 20;
const BOOT: Duration = Duration::from_secs(60);

pub struct Config {
    pub php: String,
    pub php_args: Vec<String>,
    pub app: PathBuf,
    pub max_requests: usize,
    pub request_timeout: Duration,
}

struct Worker {
    // Dropping the worker kills its process.
    _child: Child,
    socket: UnixStream,
    // Bytes received after the last complete frame.
    received: BytesMut,
    served: usize,
}

pub struct Frame {
    pub kind: u8,
    pub payload: Bytes,
}

impl Worker {
    async fn start(config: &Config) -> io::Result<Self> {
        let (server, worker) = std::os::unix::net::UnixStream::pair()?;
        server.set_nonblocking(true)?;
        let code = WORKER.trim_start_matches("<?php");
        let child = Command::new(&config.php)
            .args(["-d", "opcache.enable_cli=1", "-d", "display_errors=stderr"])
            .args(["-d", "implicit_flush=0", "-d", "max_execution_time=0"])
            .args(&config.php_args)
            .args(["-r", code, "--"])
            .arg(&config.app)
            .stdin(Stdio::from(OwnedFd::from(worker)))
            .stdout(Stdio::null())
            // A terminal's Ctrl-C must reach the server only.
            .process_group(0)
            .kill_on_drop(true)
            .spawn()?;
        let mut worker = Self {
            _child: child,
            socket: UnixStream::from_std(server)?,
            received: BytesMut::new(),
            served: 0,
        };
        match timeout(BOOT, worker.read()).await {
            Ok(Ok(frame)) if frame.kind == b'R' => Ok(worker),
            Ok(Ok(_)) => Err(io::ErrorKind::InvalidData.into()),
            Ok(Err(_)) => Err(io::Error::other("the PHP worker stopped during startup")),
            Err(_) => Err(io::ErrorKind::TimedOut.into()),
        }
    }

    async fn read(&mut self) -> io::Result<Frame> {
        self.fill(5).await?;
        let size = self.received.get_u32_le() as usize;
        if size == 0 || size > MAX_FRAME {
            return Err(io::ErrorKind::InvalidData.into());
        }
        self.fill(size).await?;
        let kind = self.received.get_u8();
        Ok(Frame {
            kind,
            payload: self.received.split_to(size - 1).freeze(),
        })
    }

    /// Most frames arrive whole, so one system call usually reads them.
    async fn fill(&mut self, size: usize) -> io::Result<()> {
        while self.received.len() < size {
            self.received
                .reserve((size - self.received.len()).max(16 << 10));
            if self.socket.read_buf(&mut self.received).await? == 0 {
                return Err(io::ErrorKind::UnexpectedEof.into());
            }
        }
        Ok(())
    }
}

pub struct Pool {
    config: Config,
    idle: Mutex<Vec<Worker>>,
    ready: Semaphore,
    closing: AtomicBool,
}

impl Pool {
    pub async fn start(config: Config, count: usize) -> io::Result<Arc<Self>> {
        let config = Arc::new(config);
        let starts: Vec<_> = (0..count)
            .map(|_| {
                let config = config.clone();
                tokio::spawn(async move { Worker::start(&config).await })
            })
            .collect();
        let mut idle = Vec::with_capacity(count);
        for start in starts {
            idle.push(start.await.map_err(io::Error::other)??);
        }
        let config = Arc::into_inner(config).ok_or(io::ErrorKind::Other)?;
        Ok(Arc::new(Self {
            config,
            ready: Semaphore::new(idle.len()),
            idle: Mutex::new(idle),
            closing: AtomicBool::new(false),
        }))
    }

    pub fn request_timeout(&self) -> Duration {
        self.config.request_timeout
    }

    pub fn close(&self) {
        self.closing.store(true, Ordering::Relaxed);
    }

    /// Wait until every worker is idle or stopped.
    pub async fn drain(&self, count: usize) {
        let _ = self.ready.acquire_many(count as u32).await;
    }

    fn idle(&self) -> std::sync::MutexGuard<'_, Vec<Worker>> {
        self.idle.lock().unwrap_or_else(|e| e.into_inner())
    }

    /// The most recently used worker comes first: its caches are warm.
    pub async fn lease(self: &Arc<Self>) -> Option<Lease> {
        let permit = timeout(self.config.request_timeout, self.ready.acquire())
            .await
            .ok()?
            .ok()?;
        let worker = self.idle().pop()?;
        permit.forget();
        Some(Lease {
            pool: self.clone(),
            worker: Some(worker),
        })
    }

    fn release(&self, worker: Worker) {
        self.idle().push(worker);
        self.ready.add_permits(1);
    }

    fn replace(self: Arc<Self>) {
        if self.closing.load(Ordering::Relaxed) {
            return self.ready.add_permits(1);
        }
        tokio::spawn(async move {
            let mut delay = Duration::from_millis(100);
            loop {
                match Worker::start(&self.config).await {
                    Ok(worker) => return self.release(worker),
                    Err(e) => eprintln!("symfony-server: unable to start a worker: {e}"),
                }
                tokio::time::sleep(delay).await;
                delay = (delay * 2).min(Duration::from_secs(5));
            }
        });
    }
}

/// A worker reserved for one request. Unless finish() succeeds, its state is
/// unknown and another process takes its place.
pub struct Lease {
    pool: Arc<Pool>,
    worker: Option<Worker>,
}

impl Lease {
    fn worker(&mut self) -> io::Result<&mut Worker> {
        self.worker
            .as_mut()
            .ok_or_else(|| io::ErrorKind::NotConnected.into())
    }

    pub async fn write(&mut self, server: &[u8], body: &[u8]) -> io::Result<()> {
        let size = |bytes: &[u8]| u32::try_from(bytes.len()).map_err(io::Error::other);
        // Send a small body with the head.
        let joined = if body.len() <= 16 << 10 { body } else { &[] };
        let mut head = Vec::with_capacity(server.len() + joined.len() + 8);
        head.extend_from_slice(&size(server)?.to_le_bytes());
        head.extend_from_slice(&size(body)?.to_le_bytes());
        head.extend_from_slice(server);
        head.extend_from_slice(joined);
        let socket = &mut self.worker()?.socket;
        socket.write_all(&head).await?;
        socket.write_all(&body[joined.len()..]).await
    }

    pub async fn read(&mut self) -> io::Result<Frame> {
        self.worker()?.read().await
    }

    /// Wait for kernel.terminate after the client already has its response.
    pub async fn finish(mut self) {
        let limit = self.pool.config.request_timeout;
        if matches!(timeout(limit, self.read()).await, Ok(Ok(f)) if f.kind == b'I') {
            self.release();
        }
    }

    /// The worker already said that it can take another request.
    pub fn release(mut self) {
        let max = self.pool.config.max_requests;
        if let Some(mut worker) = self.worker.take() {
            worker.served += 1;
            if max == 0 || worker.served < max {
                self.pool.release(worker);
            } else {
                drop(worker);
                self.pool.clone().replace();
            }
        }
    }
}

impl Drop for Lease {
    fn drop(&mut self) {
        if self.worker.take().is_some() {
            self.pool.clone().replace();
        }
    }
}
