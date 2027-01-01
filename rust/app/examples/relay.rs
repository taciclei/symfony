//! Put a server farther on the network: give its answers after a delay. A client
//! that waits for each answer, as the ones of a database, sees a longer round trip.
//!
//! relay <address> <server> <microseconds>
//! relay check <microseconds>
//!
//! "check" measures the round trips of a relay to an echo on this machine.

use std::io::{ErrorKind, Write};
use std::net::Shutdown;
use std::sync::Arc;
use std::sync::mpsc;
use std::thread;
use std::time::{Duration, Instant};

use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};

struct Answer {
    due: Instant,
    /// Empty at the end of the connection.
    bytes: Vec<u8>,
    client: Arc<std::net::TcpStream>,
}

/// Write the answers of all the connections. A sleep ends too late, up to several
/// milliseconds on macOS, so this thread takes a whole processor while it waits.
fn write(answers: mpsc::Receiver<Answer>) {
    for answer in answers {
        while Instant::now() < answer.due {
            std::hint::spin_loop();
        }
        let mut bytes = &answer.bytes[..];
        if bytes.is_empty() {
            drop(answer.client.shutdown(Shutdown::Both));
        }
        while !bytes.is_empty() {
            match (&*answer.client).write(bytes) {
                Ok(size) => bytes = &bytes[size..],
                // The buffer of the client is full.
                Err(error) if error.kind() == ErrorKind::WouldBlock => std::hint::spin_loop(),
                Err(_) => break,
            }
        }
    }
}

/// An answer keeps its place behind the ones that arrived before, because all of
/// them have the same delay.
async fn relay(listener: TcpListener, server: String, delay: Duration) {
    let (sender, answers) = mpsc::channel();
    thread::spawn(move || write(answers));
    loop {
        let (client, _) = listener.accept().await.unwrap();
        let server = TcpStream::connect(&server).await.unwrap();
        client.set_nodelay(true).unwrap();
        server.set_nodelay(true).unwrap();
        let client = client.into_std().unwrap();
        let output = Arc::new(client.try_clone().unwrap());
        let mut client = TcpStream::from_std(client).unwrap();
        let (mut answers, mut target) = server.into_split();
        tokio::spawn(async move {
            drop(tokio::io::copy(&mut client, &mut target).await);
            drop(target.shutdown().await);
        });
        let sender = sender.clone();
        tokio::spawn(async move {
            let mut buffer = vec![0; 256 * 1024];
            loop {
                let size = answers.read(&mut buffer).await.unwrap_or(0);
                let answer = Answer {
                    due: Instant::now() + delay,
                    bytes: buffer[..size].to_vec(),
                    client: output.clone(),
                };
                if sender.send(answer).is_err() || size == 0 {
                    return;
                }
            }
        });
    }
}

async fn listen() -> (TcpListener, String) {
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let address = listener.local_addr().unwrap().to_string();
    (listener, address)
}

/// The round trips of connections that each send the next request after its answer.
async fn round_trips(address: &str, connections: usize) -> String {
    const SIZE: usize = 1024;
    let start = Instant::now();
    let clients: Vec<_> = (0..connections)
        .map(|_| {
            let address = address.to_owned();
            tokio::spawn(async move {
                let mut stream = TcpStream::connect(address).await.unwrap();
                stream.set_nodelay(true).unwrap();
                let (mut bytes, mut times) = ([0; SIZE], Vec::new());
                while start.elapsed() < Duration::from_secs(2) {
                    let sent = Instant::now();
                    stream.write_all(&bytes).await.unwrap();
                    stream.read_exact(&mut bytes).await.unwrap();
                    times.push(sent.elapsed().as_nanos() as u64);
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
    format!("p50 {:5.0} µs  p99 {:5.0} µs  {rate:7.0}/s", at(50), at(99))
}

async fn check(delay: Duration) {
    let (listener, echo) = listen().await;
    tokio::spawn(async move {
        loop {
            let (mut stream, _) = listener.accept().await.unwrap();
            stream.set_nodelay(true).unwrap();
            tokio::spawn(async move {
                let (mut input, mut output) = stream.split();
                drop(tokio::io::copy(&mut input, &mut output).await);
            });
        }
    });
    let (listener, address) = listen().await;
    tokio::spawn(relay(listener, echo.clone(), delay));
    for connections in [1, 4, 16, 64] {
        let direct = round_trips(&echo, connections).await;
        println!("{connections:2} direct     {direct}");
        let longer = round_trips(&address, connections).await;
        println!("{connections:2} + {:4} µs  {longer}", delay.as_micros());
    }
}

#[tokio::main]
async fn main() {
    let arguments: Vec<_> = std::env::args().skip(1).collect();
    let delay = |text: &String| Duration::from_micros(text.parse().unwrap());
    match &arguments[..] {
        [word, time] if word == "check" => check(delay(time)).await,
        [address, server, time] => {
            let listener = TcpListener::bind(address).await.unwrap();
            relay(listener, server.clone(), delay(time)).await;
        }
        _ => panic!("See the comment at the top of this file"),
    }
}
