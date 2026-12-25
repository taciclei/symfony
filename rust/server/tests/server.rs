//! Run the real server and PHP workers. PHP selects the interpreter.

use std::io::{BufRead, BufReader, Read, Write};
use std::net::TcpStream;
use std::process::{Child, Command, Stdio};
use std::time::Duration;

const KERNEL_CACHE: &str = concat!(env!("CARGO_TARGET_TMPDIR"), "/kernel");

struct Server {
    process: Child,
    address: String,
}

impl Server {
    fn start(options: &[&str]) -> Self {
        Self::start_app("app.php", options)
    }

    fn start_app(app: &str, options: &[&str]) -> Self {
        Self::start_program(env!("CARGO_BIN_EXE_symfony-server").as_ref(), app, options)
    }

    fn start_program(program: &std::path::Path, app: &str, options: &[&str]) -> Self {
        let php = std::env::var("PHP").unwrap_or_else(|_| "php".into());
        let mut process = Command::new(program)
            .args(["--listen", "127.0.0.1:0", "--php", &php, "--php-arg", "-n"])
            .args(options)
            .arg(format!("{}/tests/{app}", env!("CARGO_MANIFEST_DIR")))
            .env("KERNEL_CACHE", KERNEL_CACHE)
            .stderr(Stdio::piped())
            .spawn()
            .unwrap();
        let mut log = BufReader::new(process.stderr.take().unwrap());
        let mut line = String::new();
        log.read_line(&mut line).unwrap();
        let address = line
            .strip_prefix("symfony-server: listening on ")
            .unwrap_or_else(|| panic!("{line}"));
        let address = address.split(' ').next().unwrap().to_owned();
        std::thread::spawn(move || std::io::copy(&mut log, &mut std::io::sink()));
        Self { process, address }
    }

    fn open(&self, request: &str, body: &[u8]) -> TcpStream {
        let mut stream = TcpStream::connect(&self.address).unwrap();
        stream
            .set_read_timeout(Some(Duration::from_secs(20)))
            .unwrap();
        let (line, headers) = request.split_once('\n').unwrap_or((request, ""));
        let mut head = format!("{line} HTTP/1.1\r\nHost: example.org\r\nConnection: close\r\n");
        for header in headers.lines() {
            head += &format!("{header}\r\n");
        }
        if !body.is_empty() {
            head += &format!("Content-Length: {}\r\n", body.len());
        }
        stream.write_all((head + "\r\n").as_bytes()).unwrap();
        stream.write_all(body).unwrap();
        stream
    }

    fn send(&self, request: &str, body: &[u8]) -> (u16, String, Vec<u8>) {
        let mut data = Vec::new();
        self.open(request, body).read_to_end(&mut data).unwrap();
        let end = data.windows(4).position(|w| w == b"\r\n\r\n").unwrap();
        let head = String::from_utf8_lossy(&data[..end]).to_ascii_lowercase();
        let mut body = data.split_off(end + 4);
        if head.contains("transfer-encoding: chunked") {
            body = unchunk(&body).expect("complete body");
        }
        (head[9..12].parse().unwrap(), head, body)
    }

    fn text(&self, request: &str) -> String {
        String::from_utf8(self.send(request, b"").2).unwrap()
    }

    fn signal(&self) {
        let pid = self.process.id().to_string();
        assert!(
            Command::new("kill")
                .args(["-TERM", &pid])
                .status()
                .unwrap()
                .success()
        );
    }
}

impl Drop for Server {
    fn drop(&mut self) {
        let _ = self.process.kill();
        let _ = self.process.wait();
    }
}

fn unchunk(mut data: &[u8]) -> Option<Vec<u8>> {
    let mut body = Vec::new();
    loop {
        let end = data.windows(2).position(|w| w == b"\r\n")?;
        let size = usize::from_str_radix(std::str::from_utf8(&data[..end]).ok()?, 16).ok()?;
        if size == 0 {
            return Some(body);
        }
        body.extend_from_slice(data.get(end + 2..end + 2 + size)?);
        data = &data[end + 4 + size..];
    }
}

#[test]
fn requests_reach_the_kernel_unchanged() {
    let server = Server::start(&["--workers", "1"]);
    let request = "POST /echo?a[]=1&a[]=%C3%A9\nContent-Type: application/x-www-form-urlencoded\nCookie: n=1+2; n=9; q=%26x; a.b=c\nX-Test: one\nX-Test: two\nX_Test: forged\nProxy: evil";
    let (status, head, body) = server.send(request, b"b[k]=v+w&c=%00");
    let body = String::from_utf8(body).unwrap();
    assert_eq!(status, 200, "{head}");
    for part in [
        r#""method":"POST""#,
        r#""uri":"http:\/\/example.org\/echo?a%5B0%5D=1\u0026a%5B1%5D=%C3%A9""#,
        r#""base":"","ip":"127.0.0.1""#,
        r#""query":{"a":["1","\u00e9"]}"#,
        r#""post":{"b":{"k":"v w"},"c":"\u0000"}"#,
        r#""cookies":{"n":"1+2","q":"\u0026x","a_b":"c"}"#,
        r#""body":"YltrXT12K3cmYz0lMDA=""#,
        r#""x":"one, two""#,
    ] {
        assert!(body.contains(part), "{part} in {body}");
    }
    // Nothing leaks into the next request of the same worker.
    let next = server.text("GET /echo");
    assert!(
        next.contains(
            r#""query":[],"post":[],"cookies":[],"body":"","x":null,"globals":[[],[],[]]"#
        ),
        "{next}"
    );
}

#[test]
fn one_kernel_serves_successive_requests() {
    let server = Server::start(&["--workers", "1"]);
    let first = server.text("GET /count");
    let (pid, count) = first.split_once(' ').unwrap();
    assert_eq!(
        (count, server.text("GET /count")),
        ("1", format!("{pid} 2"))
    );
}

#[test]
fn bodies_cookies_and_errors_keep_their_shape() {
    let server = Server::start(&["--workers", "2", "--max-body", "1000"]);
    let (status, head, body) = server.send("GET /binary", b"");
    assert_eq!(
        (status, body.len(), &body[..2]),
        (201, 3_000_002, &b"\0\xff"[..])
    );
    assert!(head.contains("content-length: 3000002"));
    let (_, head, body) = server.send("HEAD /binary", b"");
    assert!(
        body.is_empty() && head.contains("content-length: 3000002"),
        "{head}"
    );
    assert_eq!(
        server
            .send("GET /cookies", b"")
            .1
            .matches("set-cookie: ")
            .count(),
        2
    );
    assert_eq!(server.send("GET /missing", b"").0, 404);
    assert_eq!(server.send("POST /echo", &[b'x'; 1001]).0, 413);
    // The client can send everything before it reads the answer.
    assert_eq!(server.send("POST /echo", &vec![b'x'; 5_000_000]).0, 413);
    let truncated = "POST /upload\nContent-Type: multipart/form-data; boundary=x";
    assert_eq!(server.send(truncated, b"--x\r\n").0, 400);
    let (status, head, _) = server.send("GET /bad-header", b"");
    assert_eq!(status, 502);
    assert!(!head.contains("injected"));
}

#[test]
fn uploads_reach_the_file_bag() {
    let server = Server::start(&["--workers", "1"]);
    let mut body = b"--x\r\nContent-Disposition: form-data; name=\"a[b]\"\r\n\r\nv&w\r\n".to_vec();
    for (name, file) in [
        ("f[one]", "../\u{e9}.bin"),
        ("f[two][]", "c.txt"),
        ("none", ""),
    ] {
        let head = format!(
            "--x\r\nContent-Disposition: form-data; name=\"{name}\"; filename=\"{file}\"\r\nContent-Type: text/plain\r\n\r\n"
        );
        body.extend_from_slice(head.as_bytes());
        if !file.is_empty() {
            body.extend_from_slice(&b"\0\xff\r\n--".repeat(200_000));
        }
        body.extend_from_slice(b"\r\n");
    }
    body.extend_from_slice(b"--x--\r\n");
    let directory = std::env::temp_dir().join(format!("symfony-upload-{}", server.process.id()));
    let request = "\nContent-Type: multipart/form-data; boundary=x";
    let (status, _, reply) = server.send(&format!("POST /upload{request}"), &body);
    let reply = String::from_utf8(reply).unwrap();
    assert_eq!(status, 200);
    assert!(
        reply.contains(r#""post":{"a":{"b":"v\u0026w"}}"#),
        "{reply}"
    );
    assert!(
        reply.contains(r#""one":["\u00e9.bin","text\/plain",true,1200000,"#),
        "{reply}"
    );
    assert!(
        reply.contains(r#""two":[["c.txt","text\/plain",true,1200000,"#),
        "{reply}"
    );
    assert!(
        reply.contains(r#""none":null},"body":"","extra":[]"#),
        "{reply}"
    );
    // The temporary files disappear once the request is over.
    server.text("GET /count");
    let paths: Vec<_> = reply.split('"').filter(|v| v.contains("\\/php")).collect();
    assert_eq!(paths.len(), 2);
    for path in paths {
        assert!(!std::path::Path::new(&path.replace("\\/", "/")).exists());
    }
    // A moved file stays.
    let moved = format!("POST /upload?move={}{request}", directory.display());
    let part = b"--x\r\nContent-Disposition: form-data; name=f; filename=a\r\n\r\nkept\r\n--x--";
    assert_eq!(server.send(&moved, part).0, 200);
    server.text("GET /count");
    assert_eq!(std::fs::read(directory.join("moved")).unwrap(), b"kept");
    std::fs::remove_file(directory.join("moved")).unwrap();
    std::fs::remove_dir(directory).unwrap();
}

#[test]
fn streams_are_forwarded_as_they_are_written() {
    let server = Server::start(&["--workers", "1"]);
    let (_, head, body) = server.send("GET /stream", b"");
    assert!(head.contains("transfer-encoding: chunked"));
    assert_eq!((body.len(), body[0], body[49_999]), (50_000, b'1', b'5'));

    let mut stream = server.open("GET /events", b"");
    let (mut data, mut buffer) = (Vec::new(), [0; 4096]);
    let has = |data: &[u8], text: &[u8]| data.windows(text.len()).any(|w| w == text);
    while !has(&data, b"event 0") {
        let size = stream.read(&mut buffer).unwrap();
        assert_ne!(size, 0);
        data.extend_from_slice(&buffer[..size]);
    }
    assert!(!has(&data, b"event 1"));
    drop(stream);
}

#[test]
fn an_abandoned_stream_releases_its_worker() {
    let server = Server::start(&["--workers", "1", "--timeout", "10"]);
    let mut stream = server.open("GET /events?n=1000", b"");
    assert_ne!(stream.read(&mut [0; 512]).unwrap(), 0);
    drop(stream);
    assert!(server.text("GET /count").ends_with(" 1"));
}

#[test]
fn a_failed_stream_does_not_look_complete() {
    let server = Server::start(&["--workers", "1"]);
    let mut data = Vec::new();
    let _ = server
        .open("GET /broken-stream", b"")
        .read_to_end(&mut data);
    assert!(data.starts_with(b"HTTP/1.1 200") && !data.ends_with(b"0\r\n\r\n"));
    assert_eq!(server.send("GET /count", b"").0, 200);
}

#[test]
fn a_stopped_worker_is_replaced() {
    let server = Server::start(&["--workers", "1"]);
    for path in ["GET /exit", "GET /throw"] {
        assert_eq!(server.send(path, b"").0, 502);
        assert!(server.text("GET /count").ends_with(" 1"));
    }
}

#[test]
fn a_slow_worker_is_stopped() {
    let server = Server::start(&["--workers", "1", "--timeout", "1"]);
    assert_eq!(server.send("GET /slow", b"").0, 504);
    assert!(server.text("GET /count").ends_with(" 1"));
}

#[test]
fn workers_can_be_recycled() {
    let server = Server::start(&["--workers", "1", "--max-requests", "2"]);
    let counts: Vec<_> = (0..4).map(|_| server.text("GET /count")).collect();
    let counts: Vec<_> = counts
        .iter()
        .map(|v| v.split_once(' ').unwrap().1)
        .collect();
    assert_eq!(counts, ["1", "2", "1", "2"]);
}

#[test]
fn terminate_listeners_never_delay_the_response() {
    let _ = std::fs::remove_dir_all(KERNEL_CACHE);
    let server = Server::start_app("kernel.php", &["--workers", "1"]);
    let (pid, count) = {
        let text = server.text("GET /");
        let (pid, count) = text.split_once(' ').unwrap();
        (pid.to_owned(), count.to_owned())
    };
    assert_eq!(count, "1");
    assert_eq!(server.text("GET /"), format!("{pid} 2"));
    let file = std::env::temp_dir().join(format!("symfony-terminate-{}", server.process.id()));
    let request = format!("GET /?listen={}", file.display());
    assert_eq!(server.text(&request), format!("{pid} 3"));
    assert!(!file.exists());
    // The same worker finishes the listener before the next request.
    assert_eq!(server.text("GET /"), format!("{pid} 4"));
    assert_eq!(std::fs::read_to_string(&file).unwrap(), "done");
    // Large bodies and answers cross the socket in several pieces.
    assert_eq!(server.send("POST /", &vec![b'x'; 300_000]).0, 200);
    drop(server);
    std::fs::remove_file(file).unwrap();
}

#[test]
fn rust_routes_share_the_application_with_php() {
    let program = std::path::Path::new(env!("CARGO_BIN_EXE_symfony-server"))
        .with_file_name("examples")
        .join("routes");
    let server = Server::start_program(&program, "app.php", &["--workers", "1"]);
    let count = || -> u32 {
        let text = server.text("GET /count");
        text.split_once(' ').unwrap().1.parse().unwrap()
    };
    let before = count();
    let (status, head, body) = server.send("GET /native/42", b"");
    assert_eq!((status, &body[..]), (200, &br#"{"id":42}"#[..]));
    assert!(head.contains("content-type: application/json"), "{head}");
    let (status, head, body) = server.send("HEAD /native/42", b"");
    assert_eq!((status, body.len()), (200, 0));
    assert!(head.contains("content-length: 9"), "{head}");
    let (status, _, body) = server.send("POST /native", b"payload");
    assert_eq!((status, &body[..]), (201, &b"payload"[..]));
    assert_eq!(server.send("GET /panic?really", b"").0, 500);
    // None of these requests reached PHP.
    assert_eq!(count(), before + 1);
    // A declined route, another method and other paths do.
    assert_eq!(server.send("GET /native/abc", b"").0, 404);
    assert_eq!(server.send("GET /panic", b"").0, 404);
    assert_eq!(server.send("DELETE /native/42", b"").0, 404);
    assert_eq!(count(), before + 5);
}

#[test]
fn only_public_responses_are_cached() {
    let server = Server::start(&["--workers", "1", "--cache", "1000000"]);
    let first = server.text("GET /shared\nAccept: a");
    assert_eq!(server.text("GET /shared\nAccept: a"), first);
    let (_, head, _) = server.send("HEAD /shared\nAccept: a", b"");
    assert!(head.contains("\r\nage: "), "{head}");
    assert_ne!(server.text("GET /shared\nAccept: b"), first);
    assert_ne!(
        server.text("GET /shared\nAccept: a\nAuthorization: x"),
        first
    );
    assert_eq!(
        server
            .send("GET /shared\nAccept: a\nIf-None-Match: \"tag\"", b"")
            .0,
        304
    );
    assert_ne!(server.text("GET /private"), server.text("GET /private"));
    // A successful write to the same address drops its stored copies.
    assert_eq!(server.send("POST /shared", b"x").0, 200);
    assert_ne!(server.text("GET /shared\nAccept: a"), first);
}

#[test]
fn a_stop_signal_lets_current_work_finish() {
    let mut server = Server::start(&["--workers", "1"]);
    let file = std::env::temp_dir().join(format!("symfony-server-{}", server.process.id()));
    let request = format!("GET /terminate?file={}", file.display());
    assert_eq!(server.send(&request, b"").0, 404);
    server.signal();
    assert!(server.process.wait().unwrap().success());
    assert_eq!(std::fs::read_to_string(&file).unwrap(), "done");
    std::fs::remove_file(file).unwrap();
}

/// A page that expires after a second, with four workers.
struct Expiry {
    server: Server,
    directory: std::path::PathBuf,
}

impl Expiry {
    fn start(name: &str) -> Self {
        let directory = std::path::Path::new(env!("CARGO_TARGET_TMPDIR")).join(name);
        let _ = std::fs::remove_dir_all(&directory);
        std::fs::create_dir_all(&directory).unwrap();
        let variable = format!("EXPIRY_DIR={}", directory.display());
        let php = std::env::var("PHP").unwrap_or_else(|_| "php".into());
        // The workers receive the directory from this script.
        let script = directory.join("php");
        std::fs::write(
            &script,
            format!("#!/bin/sh\n{variable} exec {php} \"$@\"\n"),
        )
        .unwrap();
        let mode = std::os::unix::fs::PermissionsExt::from_mode(0o755);
        std::fs::set_permissions(&script, mode).unwrap();
        let php = script.to_str().unwrap();
        let options = ["--workers", "4", "--cache", "1000000", "--php", php];
        Self {
            server: Server::start_app("expiry.php", &options),
            directory,
        }
    }

    fn calls(&self) -> usize {
        std::fs::read(self.directory.join("log")).map_or(0, |log| log.len())
    }

    fn mode(&self, mode: &str) {
        std::fs::write(self.directory.join("mode"), mode).unwrap();
    }

    fn expire(&self) {
        std::thread::sleep(Duration::from_millis(1100));
    }

    /// Statuses and bodies of twelve simultaneous requests.
    fn together(&self, request: &str) -> Vec<(u16, Vec<u8>)> {
        std::thread::scope(|scope| {
            let send = || {
                let (status, _, body) = self.server.send(request, b"");
                (status, body)
            };
            let all: Vec<_> = (0..12).map(|_| scope.spawn(send)).collect();
            all.into_iter().map(|v| v.join().unwrap()).collect()
        })
    }
}

#[test]
fn one_request_replaces_an_expired_page() {
    let site = Expiry::start("expiry-one");
    let old = site.server.text("GET /page");
    site.expire();
    // A client with a copy must not deprive the others of the page.
    let (all, first) = std::thread::scope(|scope| {
        let first = scope.spawn(|| site.server.send("GET /page\nIf-None-Match: \"tag\"", b"").0);
        std::thread::sleep(Duration::from_millis(100));
        (site.together("GET /page"), first.join().unwrap())
    });
    assert_eq!((first, site.calls()), (304, 2));
    assert!(all.iter().all(|v| *v == all[0]) && all[0].1 != old.into_bytes());
}

#[test]
fn a_page_that_became_private_is_not_shared() {
    for mode in ["private", "stream"] {
        let site = Expiry::start(&format!("expiry-{mode}"));
        site.server.text("GET /page");
        site.mode(mode);
        site.expire();
        let mut all = site.together("GET /page");
        all.sort();
        all.dedup();
        assert_eq!((all.len(), site.calls()), (12, 13), "{mode}");
        // Nobody waits for another request now.
        let start = std::time::Instant::now();
        std::thread::scope(|scope| {
            for _ in 0..4 {
                scope.spawn(|| site.server.text("GET /page"));
            }
        });
        assert!(start.elapsed() < Duration::from_millis(900), "{mode}");
    }
}

#[test]
fn an_expired_page_can_answer_during_its_replacement() {
    let site = Expiry::start("expiry-while");
    let old = site.server.text("GET /while-revalidate").into_bytes();
    site.expire();
    let start = std::time::Instant::now();
    let all = site.together("GET /while-revalidate");
    assert!(start.elapsed() < Duration::from_millis(250));
    assert!(all.iter().all(|v| *v == (200, old.clone())));
    std::thread::sleep(Duration::from_millis(600));
    assert_ne!(site.server.text("GET /while-revalidate").into_bytes(), old);
    assert_eq!(site.calls(), 2);
}

#[test]
fn an_expired_page_can_hide_an_error() {
    for mode in ["error", "exit"] {
        let site = Expiry::start(&format!("expiry-{mode}"));
        let old = site.server.text("GET /if-error").into_bytes();
        site.server.text("GET /page");
        site.mode(mode);
        site.expire();
        let all = site.together("GET /if-error");
        assert!(all.iter().all(|v| *v == (200, old.clone())), "{mode}");
        assert_eq!(site.calls(), 3, "{mode}");
        // This page did not allow it.
        assert!(site.server.send("GET /page", b"").0 >= 500, "{mode}");
        site.mode("");
        assert_eq!(site.server.send("GET /page", b"").0, 200, "{mode}");
        assert_ne!(site.server.text("GET /if-error").into_bytes(), old);
    }
}

#[test]
fn a_client_that_leaves_does_not_stop_the_replacement() {
    let site = Expiry::start("expiry-leave");
    site.server.text("GET /page");
    site.expire();
    drop(site.server.open("GET /page", b""));
    std::thread::sleep(Duration::from_millis(100));
    let all = site.together("GET /page");
    assert!(all.iter().all(|v| *v == all[0]));
    assert_eq!(site.calls(), 2);
}

#[test]
fn hidden_symfony_routes_are_listed() {
    let program = std::path::Path::new(env!("CARGO_BIN_EXE_symfony-server"))
        .with_file_name("examples")
        .join("routes");
    let check = |app: &str| {
        let php = std::env::var("PHP").unwrap_or_else(|_| "php".into());
        Command::new(&program)
            .args(["--check-routes", "--php", &php, "--php-arg", "-n"])
            .arg(format!("{}/tests/{app}", env!("CARGO_MANIFEST_DIR")))
            .env("KERNEL_CACHE", KERNEL_CACHE)
            .output()
            .unwrap()
    };
    let output = check("hidden-routes.php");
    let text = String::from_utf8(output.stdout).unwrap();
    assert!(output.status.success());
    let expected = r#"GET /native/{id}
  hides "same" /native/{number}, for example /native/1
  hides "static" /native/list (GET)
  hides "optional" /native/{a}/{b}, for example /native/1
  may hide "part" /native/x-{a}.{_format}
  hides "slashes" /{path} (host example.org), for example /native/1
  may hide "unusual" /native/{code}
POST /native
  hides "slashes" /{path} (host example.org), for example /native
  hides "create" /native (POST, with a condition)
GET /panic
  hides "slashes" /{path} (host example.org), for example /panic
"#;
    assert_eq!(text.split_once("\n\n").unwrap().0, expected.trim_end());
    // This kernel has no router.
    let output = check("kernel.php");
    assert!(!output.status.success() && output.stdout.is_empty());
}

#[test]
fn checks_run_before_the_routes_that_follow_them() {
    let program = std::path::Path::new(env!("CARGO_BIN_EXE_symfony-server"))
        .with_file_name("examples")
        .join("protected");
    let server = Server::start_program(&program, "app.php", &["--workers", "1"]);
    assert_eq!(server.text("GET /open"), "open");
    for refused in ["", "\nAuthorization: Bearer other"] {
        let (status, _, body) = server.send(&format!("GET /stock/1{refused}"), b"");
        assert_eq!((status, body.len()), (401, 0));
    }
    let token = "\nAuthorization: Bearer example";
    assert_eq!(server.text(&format!("GET /stock/1{token}")), "ada 20");
    // PHP answers for a session, an unknown row and another method.
    for (method, path, headers) in [
        (
            "GET",
            "/stock/1",
            "\nCookie: PHPSESSID=a\nAuthorization: Bearer example",
        ),
        ("GET", "/stock/9", token),
        ("POST", "/stock/1", ""),
    ] {
        let (status, _, body) = server.send(&format!("{method} {path}{headers}"), b"");
        assert_eq!((status, &body[..]), (404, &b"Not found"[..]), "{path}");
    }
}
