//! Workers forked from one PHP process, which share its OPcache.

use std::io::{BufRead, BufReader, Read, Write};
use std::net::TcpStream;
use std::path::{Path, PathBuf};
use std::process::{Child, Command, Stdio};
use std::time::{Duration, Instant};

struct Server {
    process: Child,
    address: String,
}

impl Server {
    fn start(options: &[&str]) -> Self {
        Self::start_in(&std::env::temp_dir(), options)
    }

    fn start_in(directory: &Path, options: &[&str]) -> Self {
        let mut process = Command::new(env!("CARGO_BIN_EXE_symfony-server"))
            .env("TMPDIR", directory)
            .args(["--listen", "127.0.0.1:0", "--php", &php()])
            .args(options)
            .arg(concat!(env!("CARGO_MANIFEST_DIR"), "/tests/workers.php"))
            .stderr(Stdio::piped())
            .spawn()
            .unwrap();
        let mut log = BufReader::new(process.stderr.take().unwrap());
        let mut line = String::new();
        while !line.contains("listening on ") {
            line.clear();
            assert_ne!(log.read_line(&mut line).unwrap(), 0);
        }
        let address = line.split("listening on ").nth(1).unwrap();
        let address = address.split(' ').next().unwrap().to_owned();
        std::thread::spawn(move || std::io::copy(&mut log, &mut std::io::sink()));
        Self { process, address }
    }

    fn open(&self, path: &str) -> TcpStream {
        let mut stream = TcpStream::connect(&self.address).unwrap();
        stream
            .set_read_timeout(Some(Duration::from_secs(20)))
            .unwrap();
        write!(
            stream,
            "GET {path} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n"
        )
        .unwrap();
        stream
    }

    fn text(&self, path: &str) -> String {
        let mut text = String::new();
        self.open(path).read_to_string(&mut text).unwrap();
        text
    }

    /// The private directory of a parent.
    fn files(&self, number: usize) -> PathBuf {
        std::env::temp_dir().join(format!("symfony-server-{}-{number}", self.process.id()))
    }

    /// The identifiers of a worker and of its parent.
    fn worker(&self) -> (String, String) {
        let text = self.text("/");
        assert!(text.starts_with("HTTP/1.1 200 "), "{text}");
        let body = text.split("\r\n\r\n").nth(1).unwrap();
        let (id, parent) = body.split_once(' ').unwrap_or_else(|| panic!("{text}"));
        (id.to_owned(), parent.to_owned())
    }
}

impl Drop for Server {
    fn drop(&mut self) {
        let _ = self.process.kill();
        let _ = self.process.wait();
    }
}

fn php() -> String {
    std::env::var("PHP").unwrap_or_else(|_| "php".into())
}

/// These extensions are optional: without them, workers are separate.
fn can_fork() -> bool {
    let code = "exit((int) !(function_exists('pcntl_fork') && function_exists('posix_getppid')));";
    let status = Command::new(php()).args(["-r", code]).status().unwrap();
    if !status.success() {
        eprintln!("skipped: pcntl or posix is missing");
    }
    status.success()
}

fn wait_for_end(id: &str) {
    let start = Instant::now();
    loop {
        let output = Command::new("ps")
            .args(["-o", "stat=", "-p", id])
            .output()
            .unwrap();
        let state = String::from_utf8(output.stdout).unwrap();
        // A process that ended may wait for its parent to collect it.
        if state.trim().is_empty() || state.trim().starts_with('Z') {
            return;
        }
        assert!(start.elapsed() < Duration::from_secs(10), "{id} is running");
        std::thread::sleep(Duration::from_millis(20));
    }
}

fn kill(id: &str) {
    assert!(
        Command::new("kill")
            .args(["-9", id])
            .status()
            .unwrap()
            .success()
    );
}

#[test]
fn workers_have_the_same_parent() {
    if !can_fork() {
        return;
    }
    let server = Server::start(&["--workers", "2", "--max-requests", "1"]);
    let own = server.process.id().to_string();
    let first = server.worker();
    let second = server.worker();
    let third = server.worker();
    assert_ne!(first.0, second.0);
    assert_ne!(second.0, third.0);
    assert_ne!(first.1, own);
    assert_eq!((&first.1, &first.1), (&second.1, &third.1));
}

#[test]
fn a_php_without_pcntl_keeps_separate_workers() {
    if !can_fork() {
        return;
    }
    let options = ["--workers", "2", "--php-arg", "-d", "--php-arg"];
    let server = Server::start(&[&options[..], &["disable_functions=pcntl_fork"]].concat());
    let text = server.text("/");
    assert!(
        text.ends_with(&format!(" {}", server.process.id())),
        "{text}"
    );
}

#[test]
fn a_stuck_worker_is_killed() {
    if !can_fork() {
        return;
    }
    let server = Server::start(&["--workers", "1", "--timeout", "1"]);
    let parent = server.worker().1;
    // The second path leaves the process group.
    for path in ["/stuck", "/leave"] {
        let stuck = server.worker().0;
        assert!(server.text(path).starts_with("HTTP/1.1 504 "));
        let next = server.worker();
        assert_ne!(next.0, stuck);
        assert_eq!(next.1, parent);
        wait_for_end(&stuck);
    }
}

#[test]
fn another_parent_replaces_a_stopped_one() {
    if !can_fork() {
        return;
    }
    let server = Server::start(&["--workers", "1", "--max-requests", "2"]);
    let (first, parent) = server.worker();
    kill(&parent);
    // The current worker still answers. Its replacement has a new parent.
    assert_eq!(server.worker().0, first);
    let next = server.worker();
    assert_ne!(next.0, first);
    assert_ne!(next.1, parent);
}

#[test]
fn nothing_survives_a_killed_server() {
    if !can_fork() {
        return;
    }
    let mut server = Server::start(&["--workers", "1"]);
    let files = server.files(0);
    assert!(files.exists());
    let (worker, parent) = server.worker();
    let request = server.open("/stuck");
    std::thread::sleep(Duration::from_millis(300));
    server.process.kill().unwrap();
    server.process.wait().unwrap();
    drop(request);
    wait_for_end(&worker);
    wait_for_end(&parent);
    assert!(!files.exists());
}

#[test]
fn an_idle_worker_has_no_time_limit() {
    if !can_fork() {
        return;
    }
    let options = ["--workers", "1", "--php-arg", "-d", "--php-arg"];
    for functions in ["", "pcntl_fork"] {
        let disabled = format!("disable_functions={functions}");
        let server = Server::start(
            &[
                &options[..],
                &["default_socket_timeout=1", "--php-arg", "-d", "--php-arg"],
                &[&disabled],
            ]
            .concat(),
        );
        let first = server.worker();
        std::thread::sleep(Duration::from_millis(1500));
        assert_eq!(first, server.worker());
    }
}

#[test]
fn a_stuck_worker_is_killed_without_its_parent() {
    if !can_fork() {
        return;
    }
    let server = Server::start(&["--workers", "1", "--timeout", "1"]);
    let (stuck, parent) = server.worker();
    let mut request = server.open("/stuck");
    std::thread::sleep(Duration::from_millis(300));
    kill(&parent);
    // The answer proves that the worker received the request.
    let mut text = String::new();
    request.read_to_string(&mut text).unwrap();
    assert!(text.starts_with("HTTP/1.1 504 "), "{text}");
    wait_for_end(&stuck);
    assert_ne!(server.worker().1, parent);
}

#[test]
fn commands_do_not_read_the_requests_for_workers() {
    if !can_fork() {
        return;
    }
    // The last case has separate workers.
    for option in [
        "precision=14",
        concat!("open_basedir=", env!("CARGO_MANIFEST_DIR"), "/../.."),
        "disable_functions=pcntl_fork",
    ] {
        let server = Server::start(&[
            "--workers",
            "2",
            "--max-requests",
            "1",
            "--php-arg",
            "-d",
            "--php-arg",
            option,
        ]);
        let mut reader = server.open("/stdin");
        (0..4).for_each(|_| drop(server.worker()));
        let mut text = String::new();
        reader.read_to_string(&mut text).unwrap();
        assert!(text.ends_with("\r\n\r\nread: 0"), "{option}: {text}");
        // PHP cannot remove these files because of open_basedir.
        let files = server.files(0);
        drop(server);
        let _ = std::fs::remove_dir_all(files);
    }
}

#[test]
fn a_lost_socket_only_delays_the_next_worker() {
    if !can_fork() {
        return;
    }
    let server = Server::start(&["--workers", "2", "--max-requests", "2"]);
    let parent = server.worker().1;
    std::fs::remove_file(server.files(0).join("workers")).unwrap();
    // Use both workers. The second one stops the first parent, which must
    // not remove the directory of the next one.
    let start = Instant::now();
    let mut parents = Vec::new();
    while start.elapsed() < Duration::from_secs(40) && parents.len() < 8 {
        if server.text("/").starts_with("HTTP/1.1 200 ") {
            parents.push(server.worker().1);
        }
    }
    assert_eq!(parents.len(), 8);
    assert_ne!(parents[7], parent);
    assert!(server.files(1).exists());
}

#[test]
fn new_workers_run_the_current_code() {
    if !can_fork() {
        return;
    }
    let file = std::env::temp_dir().join(format!("symfony-server-code-{}.php", std::process::id()));
    std::fs::write(&file, "<?php return 'first';").unwrap();
    let server = Server::start(&["--workers", "1", "--max-requests", "1"]);
    let path = format!("/include?{}", file.display());
    assert!(server.text(&path).ends_with("first 1"));
    assert!(server.text(&path).ends_with("first 1"));
    // OPcache compares modification times in seconds.
    std::thread::sleep(Duration::from_millis(1100));
    std::fs::write(&file, "<?php return 'second';").unwrap();
    server.text("/");
    assert!(server.text(&path).ends_with("second 1"));
    assert!(server.text(&path).ends_with("second 1"));
    std::fs::remove_file(&file).unwrap();
}

#[test]
fn an_unusable_temporary_directory_keeps_separate_workers() {
    if !can_fork() {
        return;
    }
    for directory in ["/missing".to_owned(), format!("/tmp/{}", "x".repeat(110))] {
        let server = Server::start_in(Path::new(&directory), &["--workers", "1"]);
        assert_eq!(server.worker().1, server.process.id().to_string());
    }
}

#[test]
fn a_lost_temporary_directory_does_not_stop_the_server() {
    if !can_fork() {
        return;
    }
    let directory = std::env::temp_dir().join(format!("workers-{}", std::process::id()));
    std::fs::create_dir(&directory).unwrap();
    let server = Server::start_in(&directory, &["--workers", "1", "--max-requests", "1"]);
    let parent = server.worker().1;
    std::fs::remove_dir_all(&directory).unwrap();
    kill(&parent);
    // The parent may have started the next worker before it stopped.
    server.text("/");
    for _ in 0..3 {
        assert_eq!(server.worker().1, server.process.id().to_string());
    }
}

#[test]
fn a_failed_stream_keeps_the_data_already_sent() {
    let server = Server::start(&["--workers", "1"]);
    for _ in 0..50 {
        let mut data = Vec::new();
        let _ = server.open("/broken").read_to_end(&mut data);
        assert!(data.starts_with(b"HTTP/1.1 200 "));
        assert!(data.len() > 20_000, "{} bytes", data.len());
        assert!(!data.ends_with(b"0\r\n\r\n"));
    }
}
