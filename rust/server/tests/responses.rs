//! Responses whose class writes something else than the content that it stores.

use std::io::{BufRead, BufReader, Read, Write};
use std::net::TcpStream;
use std::process::{Child, Command, Stdio};
use std::time::Duration;

struct Server {
    process: Child,
    address: String,
}

impl Server {
    fn start() -> Self {
        let php = std::env::var("PHP").unwrap_or_else(|_| "php".into());
        let mut process = Command::new(env!("CARGO_BIN_EXE_symfony-server"))
            .args(["--listen", "127.0.0.1:0", "--php", &php, "--workers", "1"])
            .args(["--php-arg", "-n"])
            .arg(concat!(env!("CARGO_MANIFEST_DIR"), "/tests/responses.php"))
            .stderr(Stdio::piped())
            .spawn()
            .unwrap();
        let mut log = BufReader::new(process.stderr.take().unwrap());
        let mut line = String::new();
        log.read_line(&mut line).unwrap();
        let address = line.split("listening on ").nth(1).expect(&line);
        let address = address.split(' ').next().unwrap().to_owned();
        std::thread::spawn(move || std::io::copy(&mut log, &mut std::io::sink()));
        Self { process, address }
    }

    /// The head and the body, with HTTP/1.0 so that the body has no chunks.
    fn get(&self, path: &str) -> (String, String) {
        let mut stream = TcpStream::connect(&self.address).unwrap();
        stream
            .set_read_timeout(Some(Duration::from_secs(20)))
            .unwrap();
        write!(stream, "GET {path} HTTP/1.0\r\nHost: localhost\r\n\r\n").unwrap();
        let mut text = String::new();
        stream.read_to_string(&mut text).unwrap();
        let (head, body) = text.split_once("\r\n\r\n").unwrap();
        (head.to_ascii_lowercase(), body.to_owned())
    }
}

impl Drop for Server {
    fn drop(&mut self) {
        let _ = self.process.kill();
        let _ = self.process.wait();
    }
}

#[test]
fn a_class_can_write_its_own_body() {
    let server = Server::start();
    // The second turn uses what the worker knows about each class. The end of
    // the body is the number of calls so far.
    for turn in 1..=2 {
        let (head, body) = server.get("/written");
        assert!(head.contains(" 201 "), "{head}");
        assert!(head.contains("x-invoice: 42"), "{head}");
        assert_eq!(body, format!("Invoice 42, call {turn}"));
        assert_eq!(server.get("/read").1, "42");
        let (head, body) = server.get("/sent");
        assert!(head.contains(" 202 "), "{head}");
        assert!(head.contains("x-invoice: 42"), "{head}");
        assert!(head.contains("set-cookie: seen=1"), "{head}");
        assert_eq!(body, "Sent 42");
        let (head, body) = server.get("/headers");
        assert!(head.contains(" 203 "), "{head}");
        assert!(head.contains("x-invoice: 42"), "{head}");
        assert_eq!(body, "42");
        let (head, body) = server.get("/empty");
        assert!(head.contains(" 204 "), "{head}");
        assert!(!head.contains("x-invoice"), "{head}");
        assert_eq!(body, "");
        assert_eq!(server.get("/inherited").1, "{\"id\":42}");
        assert_eq!(server.get("/plain").1, "42");
    }
}
