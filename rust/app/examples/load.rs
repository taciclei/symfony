//! Send the same request again and again, and count the answers. The servers of
//! the measurements only need this: ab has one thread, which is their limit.
//!
//! Each answer must have the same body as the first one. Only the numbers of a 201
//! can change, because each new resource has its identifier.
//!
//! load <address> <connections> <seconds> <method> <path> <status> [body] [token]

use std::time::{Duration, Instant};

use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::TcpStream;

/// Read one answer. Return the status and the body, and keep what follows.
async fn read(stream: &mut TcpStream, buffer: &mut Vec<u8>) -> (u16, Vec<u8>) {
    let mut size = None;
    loop {
        if size.is_none()
            && let Some(end) = buffer.windows(4).position(|bytes| bytes == b"\r\n\r\n")
        {
            let head = std::str::from_utf8(&buffer[..end]).unwrap();
            let length = head.lines().find_map(|line| {
                let (name, value) = line.split_once(':')?;
                let length = name.eq_ignore_ascii_case("content-length");
                length.then(|| value.trim().parse::<usize>().unwrap())
            });
            let status: u16 = head[9..12].parse().unwrap();
            size = Some((status, end + 4, length.expect("An answer without length")));
        }
        if let Some((status, start, length)) = size
            && buffer.len() >= start + length
        {
            let body = buffer[start..start + length].to_vec();
            buffer.drain(..start + length);
            return (status, body);
        }
        assert_ne!(
            stream.read_buf(buffer).await.unwrap(),
            0,
            "Connection closed"
        );
    }
}

/// The body to compare.
fn comparable((status, mut body): (u16, Vec<u8>)) -> (u16, Vec<u8>) {
    if status == 201 {
        body.retain(|byte| !byte.is_ascii_digit());
    }
    (status, body)
}

#[tokio::main]
async fn main() {
    let arguments: Vec<_> = std::env::args().skip(1).collect();
    let [
        address,
        connections,
        seconds,
        method,
        path,
        status,
        options @ ..,
    ] = &arguments[..]
    else {
        panic!("See the comment at the top of this file");
    };
    let body = options.first().map_or("", String::as_str);
    let token = options.get(1).map_or("jeton-essai", String::as_str);
    let request = format!(
        "{method} {path} HTTP/1.1\r\nHost: localhost\r\nAccept: application/json\r\nAuthorization: Bearer {token}\r\nContent-Type: application/json\r\nContent-Length: {}\r\n\r\n{body}",
        body.len()
    );
    let status: u16 = status.parse().unwrap();
    let duration = Duration::from_secs_f64(seconds.parse().unwrap());
    let mut first = TcpStream::connect(address).await.unwrap();
    first.write_all(request.as_bytes()).await.unwrap();
    let expected = comparable(read(&mut first, &mut Vec::new()).await);
    assert_eq!(expected.0, status);
    let start = Instant::now();
    let clients: Vec<_> = (0..connections.parse().unwrap())
        .map(|_| {
            let (address, request, expected) = (address.clone(), request.clone(), expected.clone());
            tokio::spawn(async move {
                let mut stream = TcpStream::connect(address).await.unwrap();
                stream.set_nodelay(true).unwrap();
                let mut buffer = Vec::with_capacity(16 * 1024);
                let mut times = Vec::new();
                while start.elapsed() < duration {
                    let sent = Instant::now();
                    stream.write_all(request.as_bytes()).await.unwrap();
                    let answer = read(&mut stream, &mut buffer).await;
                    times.push(sent.elapsed().as_nanos() as u64);
                    assert!(comparable(answer) == expected, "Another answer");
                }
                times
            })
        })
        .collect();
    let mut times = Vec::new();
    for client in clients {
        times.append(&mut client.await.unwrap());
    }
    let rate = times.len() as f64 / start.elapsed().as_secs_f64();
    times.sort_unstable();
    let at = |percent: usize| times[(times.len() - 1) * percent / 100] as f64 / 1e3;
    // The count, the requests per second, then the latency in microseconds.
    println!("{} {rate:.0} {:.0} {:.0}", times.len(), at(50), at(99));
}
