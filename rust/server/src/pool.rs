//! PHP workers. Each one keeps a booted kernel and serves a request at a time.

use std::io::{self, Write};
use std::os::fd::AsRawFd;
use std::os::unix::fs::DirBuilderExt;
use std::os::unix::net::UnixStream as Control;
use std::path::{Path, PathBuf};
use std::process::Stdio;
use std::sync::Arc;
use std::sync::Mutex;
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::time::Duration;

use bytes::BytesMut;
use hyper::body::{Buf, Bytes};
use rustix::io::{FdFlags, fcntl_setfd};
use rustix::process::{Pid, Signal, getpgid, kill_process};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{UnixListener, UnixStream};
use tokio::process::{Child, Command};
use tokio::sync::Semaphore;
use tokio::time::timeout;

const WORKER: &str = include_str!("worker.php");
const MAX_FRAME: usize = 256 << 20;
const BOOT: Duration = Duration::from_secs(60);
// A forked worker connects before it loads the application.
const CONNECT: Duration = Duration::from_secs(10);

pub struct Config {
    pub php: String,
    pub php_args: Vec<String>,
    pub app: PathBuf,
    pub max_requests: usize,
    pub request_timeout: Duration,
}

/// Start PHP with one end of a socket. Its standard input is empty: commands
/// that the application runs must not read the messages of the server.
fn php(config: &Config, socket: Option<&Path>, kill: bool) -> io::Result<(Child, Control)> {
    let (server, input) = Control::pair()?;
    // Pool holds a lock here, so no other PHP process inherits this end.
    fcntl_setfd(&input, FdFlags::empty())?;
    let mut command = Command::new(&config.php);
    command
        .args(["-d", "opcache.enable_cli=1", "-d", "display_errors=stderr"])
        .args(["-d", "implicit_flush=0", "-d", "max_execution_time=0"])
        // OPcache reads the time once per PHP process. It would otherwise
        // ignore every file written or changed after the workers' parent
        // started.
        .args(["-d", "opcache.revalidate_freq=0"])
        .args(["-d", "opcache.file_update_protection=0"])
        .args(&config.php_args)
        .args(["-r", WORKER.trim_start_matches("<?php"), "--"])
        .arg(&config.app)
        .arg(input.as_raw_fd().to_string())
        .args(socket)
        .stdin(Stdio::null())
        .stdout(Stdio::null())
        .kill_on_drop(kill)
        // A terminal's Ctrl-C must reach the server only.
        .process_group(0);
    Ok((command.spawn()?, server))
}

fn stopped() -> io::Error {
    io::Error::other("the PHP worker stopped during startup")
}

/// A PHP process that forks the workers, for them to share its OPcache. It
/// never loads the application, and stops them all when its input closes.
struct Parent {
    child: Child,
    group: Pid,
    control: Arc<Control>,
    listener: UnixListener,
    directory: PathBuf,
}

impl Parent {
    /// A private directory and its socket. An earlier parent may still run
    /// and remove its own directory later, so no name is used twice.
    fn listen() -> io::Result<(PathBuf, UnixListener)> {
        static NUMBER: AtomicUsize = AtomicUsize::new(0);
        let mut builder = std::fs::DirBuilder::new();
        builder.mode(0o700);
        let directory = loop {
            let number = NUMBER.fetch_add(1, Ordering::Relaxed);
            let name = format!("symfony-server-{}-{number}", std::process::id());
            let directory = std::env::temp_dir().join(name);
            match builder.create(&directory) {
                Ok(()) => break directory,
                Err(e) if e.kind() == io::ErrorKind::AlreadyExists => {}
                Err(e) => return Err(e),
            }
        };
        match UnixListener::bind(directory.join("workers")) {
            Ok(listener) => Ok((directory, listener)),
            Err(e) => {
                let _ = std::fs::remove_dir_all(&directory);
                Err(e)
            }
        }
    }

    /// None if PHP cannot fork.
    async fn start(
        config: &Config,
        directory: PathBuf,
        listener: UnixListener,
    ) -> io::Result<Option<Self>> {
        let result = Self::spawn(config, &directory, listener).await;
        if !matches!(result, Ok(Some(_))) {
            let _ = std::fs::remove_dir_all(&directory);
        }
        result
    }

    async fn spawn(
        config: &Config,
        directory: &Path,
        listener: UnixListener,
    ) -> io::Result<Option<Self>> {
        let (child, control) = php(config, Some(&directory.join("workers")), false)?;
        let group = child
            .id()
            .and_then(|id| Pid::from_raw(id.cast_signed()))
            .ok_or_else(stopped)?;
        control.set_nonblocking(true)?;
        let mut control = UnixStream::from_std(control)?;
        let mut answer = [0];
        match timeout(BOOT, control.read_exact(&mut answer)).await {
            Ok(Ok(_)) => {}
            Ok(Err(_)) => return Err(stopped()),
            Err(_) => return Err(io::ErrorKind::TimedOut.into()),
        }
        if answer != *b"1" {
            return Ok(None);
        }
        let control = control.into_std()?;
        control.set_nonblocking(false)?;
        Ok(Some(Self {
            child,
            group,
            control: Arc::new(control),
            listener,
            directory: directory.to_owned(),
        }))
    }

    async fn fork(&mut self) -> io::Result<Worker> {
        (&*self.control).write_all(b"fork\n")?;
        let socket = tokio::select! {
            result = self.listener.accept() => result?.0,
            _ = self.child.wait() => return Err(stopped()),
            () = tokio::time::sleep(CONNECT) => return Err(io::ErrorKind::TimedOut.into()),
        };
        let mut worker = Worker {
            process: None,
            socket,
            received: BytesMut::new(),
            served: 0,
        };
        let frame = timeout(CONNECT, worker.read()).await??;
        let id = std::str::from_utf8(&frame.payload)
            .ok()
            .and_then(|id| Pid::from_raw(id.parse().ok()?))
            .filter(|_| frame.kind == b'P')
            .ok_or(io::ErrorKind::InvalidData)?;
        worker.process = Some(Process::Forked {
            id,
            group: self.group,
            control: self.control.clone(),
        });
        Ok(worker)
    }
}

impl Drop for Parent {
    fn drop(&mut self) {
        let _ = std::fs::remove_dir_all(&self.directory);
    }
}

enum Process {
    /// Dropping the child kills it.
    Own { _child: Child },
    Forked {
        id: Pid,
        group: Pid,
        // The parent stops its workers when the last of these closes.
        control: Arc<Control>,
    },
}

impl Drop for Process {
    fn drop(&mut self) {
        let Self::Forked { id, group, control } = self else {
            return;
        };
        // Only the parent and its workers belong to this group, so the
        // identifier of a worker that ended cannot designate another program.
        match getpgid(Some(*id)) {
            Ok(current) if current == *group => {
                let _ = kill_process(*id, Signal::KILL);
            }
            // The application left the group. The parent knows its workers.
            Ok(_) => {
                let _ = (&**control).write_all(format!("{id}\n").as_bytes());
            }
            Err(_) => {}
        }
    }
}

enum Source {
    Unknown,
    Parent(Box<Parent>),
    /// The parent stopped or no longer answers. Start another one.
    Lost,
    /// Each worker has its own OPcache, for this reason.
    Separate(String),
}

struct Worker {
    process: Option<Process>,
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
    async fn start(config: &Config, source: &tokio::sync::Mutex<Source>) -> io::Result<Self> {
        let mut worker = Self::connect(config, &mut *source.lock().await).await?;
        match timeout(BOOT, worker.read()).await {
            Ok(Ok(frame)) if frame.kind == b'R' => Ok(worker),
            Ok(Ok(_)) => Err(io::ErrorKind::InvalidData.into()),
            Ok(Err(_)) => Err(stopped()),
            Err(_) => Err(io::ErrorKind::TimedOut.into()),
        }
    }

    async fn connect(config: &Config, source: &mut Source) -> io::Result<Self> {
        if matches!(source, Source::Unknown | Source::Lost) {
            *source = match Parent::listen() {
                Ok((directory, listener)) => {
                    match Parent::start(config, directory, listener).await? {
                        Some(parent) => Source::Parent(Box::new(parent)),
                        None => Source::Separate(
                            "PHP needs pcntl and posix, and functions that are not disabled".into(),
                        ),
                    }
                }
                Err(e) if matches!(source, Source::Unknown) => {
                    let directory = std::env::temp_dir();
                    Source::Separate(format!("cannot use {}: {e}", directory.display()))
                }
                Err(e) => {
                    let directory = std::env::temp_dir();
                    eprintln!("symfony-server: cannot use {}: {e}", directory.display());
                    Source::Lost
                }
            };
        }
        if let Source::Parent(parent) = source {
            let worker = parent.fork().await;
            if worker.is_err() {
                // Another process will take its place.
                *source = Source::Lost;
            }
            return worker;
        }
        let (child, socket) = php(config, None, true)?;
        socket.set_nonblocking(true)?;
        Ok(Self {
            process: Some(Process::Own { _child: child }),
            socket: UnixStream::from_std(socket)?,
            received: BytesMut::new(),
            served: 0,
        })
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
    source: tokio::sync::Mutex<Source>,
    idle: Mutex<Vec<Worker>>,
    ready: Semaphore,
    closing: AtomicBool,
}

impl Pool {
    pub async fn start(config: Config, count: usize) -> io::Result<Arc<Self>> {
        let shared = Arc::new((config, tokio::sync::Mutex::new(Source::Unknown)));
        // The first worker fills the OPcache that the others share.
        let mut idle = vec![Worker::start(&shared.0, &shared.1).await?];
        let starts: Vec<_> = (1..count)
            .map(|_| {
                let shared = shared.clone();
                tokio::spawn(async move { Worker::start(&shared.0, &shared.1).await })
            })
            .collect();
        for start in starts {
            idle.push(start.await.map_err(io::Error::other)??);
        }
        let (config, source) = Arc::into_inner(shared).ok_or(io::ErrorKind::Other)?;
        Ok(Arc::new(Self {
            config,
            source,
            ready: Semaphore::new(idle.len()),
            idle: Mutex::new(idle),
            closing: AtomicBool::new(false),
        }))
    }

    pub fn request_timeout(&self) -> Duration {
        self.config.request_timeout
    }

    /// Why every worker compiles the application for itself, if it does.
    pub async fn separate(&self) -> Option<String> {
        match &*self.source.lock().await {
            Source::Separate(reason) => Some(reason.clone()),
            _ => None,
        }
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
                match Worker::start(&self.config, &self.source).await {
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
