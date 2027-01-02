//! The memory of the responses that the clients have not read yet.
//!
//! A controller has already done its work when its response is too large for the
//! server: an error 503 would say the opposite to the client. So the new response
//! always goes out, and the slowest clients lose their connection instead.

use std::collections::BTreeMap;
use std::sync::atomic::{AtomicU64, AtomicUsize, Ordering::Relaxed};
use std::sync::{Arc, Mutex, MutexGuard, OnceLock, PoisonError};
use std::time::Instant;

use bytes::Bytes;
use tokio::task::AbortHandle;

use crate::app::log;
use crate::limits::FREE;

/// What a client could read before it counts as slow: a new response has not
/// started yet.
const START: u64 = 64 * 1024;

/// The connection of a client, and the response that it reads. hyper finishes a
/// response before it asks for the next one of the same connection.
#[derive(Debug, Default)]
pub(crate) struct Client {
    /// The bytes of the response in memory, or 0 without a large one.
    bytes: AtomicUsize,
    /// The ones that the system has accepted since the start of the response.
    sent: AtomicU64,
    /// When the response started, in microseconds after the server.
    start: AtomicU64,
    /// What stops the connection.
    task: OnceLock<AbortHandle>,
}

impl Client {
    pub(crate) fn sent(&self, bytes: usize) {
        self.sent.fetch_add(bytes as u64, Relaxed);
    }

    pub(crate) fn runs(&self, task: AbortHandle) {
        let _ = self.task.set(task);
    }
}

#[derive(Debug)]
pub(crate) struct Unread {
    limit: usize,
    bytes: AtomicUsize,
    start: Instant,
    clients: Mutex<BTreeMap<u64, Arc<Client>>>,
    next: AtomicU64,
}

impl Unread {
    pub(crate) fn new(limit: usize) -> Arc<Self> {
        Arc::new(Self {
            limit,
            bytes: AtomicUsize::new(0),
            start: Instant::now(),
            clients: Mutex::default(),
            next: AtomicU64::new(0),
        })
    }

    /// Know a client until its connection closes.
    pub(crate) fn connect(self: &Arc<Self>, client: &Arc<Client>) -> Connected {
        let number = self.next.fetch_add(1, Relaxed);
        self.clients().insert(number, client.clone());
        Connected {
            unread: self.clone(),
            number,
        }
    }

    fn clients(&self) -> MutexGuard<'_, BTreeMap<u64, Arc<Client>>> {
        self.clients.lock().unwrap_or_else(PoisonError::into_inner)
    }

    fn now(&self) -> u64 {
        self.start.elapsed().as_micros() as u64
    }

    /// Count a response until its client has read it. A small one is free. The
    /// bytes that something else also has, such as a cache, stay in memory anyway.
    pub(crate) fn keep(self: &Arc<Self>, client: &Arc<Client>, body: Bytes) -> Bytes {
        let bytes = body.len();
        if bytes <= FREE || !body.is_unique() {
            return body;
        }
        if self.bytes.fetch_add(bytes, Relaxed) + bytes > self.limit {
            self.close_the_slowest();
        }
        client.sent.store(0, Relaxed);
        client.start.store(self.now(), Relaxed);
        client.bytes.store(bytes, Relaxed);
        Bytes::from_owner(Kept {
            body,
            client: client.clone(),
            unread: self.clone(),
        })
    }

    /// Close connections until the others are below the limit.
    fn close_the_slowest(&self) {
        let now = self.now();
        let mut slow = Vec::new();
        let clients = self.clients();
        while self.bytes.load(Relaxed) > self.limit {
            let clients = clients.values();
            let reading = clients.filter(|client| client.bytes.load(Relaxed) > 0);
            let speed = |client: &Client| {
                let time = now.saturating_sub(client.start.load(Relaxed)).max(1);
                (client.sent.load(Relaxed) + START) as f64 / time as f64
            };
            let speeds = reading.map(|client| (client, speed(client)));
            let Some((client, _)) = speeds.min_by(|one, other| one.1.total_cmp(&other.1)) else {
                break;
            };
            // Nothing if it has just read the end.
            if self.forget(client) > 0 {
                slow.extend(client.task.get().cloned());
            }
        }
        drop(clients);
        // A connection that stops needs the lock.
        for task in &slow {
            task.abort();
        }
        if !slow.is_empty() {
            let count = slow.len();
            log(&format!(
                "[error] The responses that nobody reads take too much memory, slow connections closed: {count}"
            ));
        }
    }

    /// Give the bytes of a response back, only once.
    fn forget(&self, client: &Client) -> usize {
        let bytes = client.bytes.swap(0, Relaxed);
        self.bytes.fetch_sub(bytes, Relaxed);
        bytes
    }
}

/// An open connection.
pub(crate) struct Connected {
    unread: Arc<Unread>,
    number: u64,
}

impl Drop for Connected {
    fn drop(&mut self) {
        self.unread.clients().remove(&self.number);
    }
}

struct Kept {
    body: Bytes,
    client: Arc<Client>,
    unread: Arc<Unread>,
}

impl AsRef<[u8]> for Kept {
    fn as_ref(&self) -> &[u8] {
        &self.body
    }
}

impl Drop for Kept {
    fn drop(&mut self) {
        self.unread.forget(&self.client);
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::time::Duration;

    const SIZE: usize = 100 * 1024;

    fn client(unread: &Arc<Unread>) -> (Arc<Client>, tokio::task::JoinHandle<()>) {
        let client = Arc::new(Client::default());
        let connected = unread.connect(&client);
        let task = tokio::spawn(async move {
            std::future::pending::<()>().await;
            drop(connected);
        });
        client.runs(task.abort_handle());
        (client, task)
    }

    #[tokio::test]
    async fn the_slowest_client_leaves_its_place() {
        let unread = Unread::new(3 * SIZE);
        let body = || Bytes::from(vec![1; SIZE]);
        let bytes = || unread.bytes.load(Relaxed);
        let clients: Vec<_> = (0..4).map(|_| client(&unread)).collect();
        // The first one is older, but it reads.
        let _first = unread.keep(&clients[0].0, body());
        std::thread::sleep(Duration::from_millis(20));
        let second = unread.keep(&clients[1].0, body());
        std::thread::sleep(Duration::from_millis(20));
        clients[0].0.sent(10 * SIZE);
        let third = unread.keep(&clients[2].0, body());
        let _fourth = unread.keep(&clients[3].0, body());
        tokio::task::yield_now().await;
        let stopped: Vec<_> = clients.iter().map(|(_, task)| task.is_finished()).collect();
        assert_eq!(stopped, [false, true, false, false]);
        assert_eq!(unread.clients().len(), 3);
        // Its bytes are not given back twice.
        assert_eq!(bytes(), 3 * SIZE);
        drop(second);
        assert_eq!(bytes(), 3 * SIZE);
        drop(third);
        assert_eq!(bytes(), 2 * SIZE);
    }

    #[tokio::test]
    async fn only_the_large_bytes_of_a_response_count() {
        let unread = Unread::new(SIZE);
        let bytes = || unread.bytes.load(Relaxed);
        let (client, task) = client(&unread);
        let small = unread.keep(&client, vec![1; FREE].into());
        let cached = Bytes::from(vec![1; 2 * SIZE]);
        let shared = unread.keep(&client, cached.clone());
        let fixed = unread.keep(&client, Bytes::from_static(&[1; 2 * SIZE]));
        assert_eq!(bytes(), 0);
        // Alone, a response that is larger than the limit goes out.
        let large = unread.keep(&client, vec![1; 2 * SIZE].into());
        assert_eq!(bytes(), 2 * SIZE);
        assert_eq!(small.len() + shared.len() + fixed.len(), FREE + 4 * SIZE);
        drop(large);
        assert_eq!(bytes(), 0);
        tokio::task::yield_now().await;
        assert!(!task.is_finished());
    }
}
