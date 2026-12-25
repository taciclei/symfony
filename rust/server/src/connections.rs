//! Connections shared by the routes, for libraries that block their thread.

use std::sync::{Arc, Mutex, PoisonError};

use tokio::sync::Semaphore;

type Open<T, E> = Box<dyn Fn() -> Result<T, E> + Send + Sync>;

struct Inner<T, E> {
    open: Open<T, E>,
    idle: Mutex<Vec<T>>,
    // One permit per connection in use.
    free: Arc<Semaphore>,
}

/// A limited number of connections, opened when a route first needs them.
pub struct Connections<T, E>(Arc<Inner<T, E>>);

impl<T, E> Clone for Connections<T, E> {
    fn clone(&self) -> Self {
        Self(self.0.clone())
    }
}

impl<T: Send + 'static, E: Send + 'static> Connections<T, E> {
    /// # Panics
    ///
    /// If the limit is zero.
    pub fn new(limit: usize, open: impl Fn() -> Result<T, E> + Send + Sync + 'static) -> Self {
        assert!(limit > 0, "At least one connection is required.");
        Self(Arc::new(Inner {
            open: Box::new(open),
            idle: Mutex::default(),
            free: Arc::new(Semaphore::new(limit)),
        }))
    }

    /// Wait for a connection and use it on a thread that may block. After an
    /// error or a panic, the connection is closed: its state is unknown.
    ///
    /// The work goes on if the client leaves or the route takes too long, and
    /// keeps its connection until it ends. Set a time limit in the database.
    pub async fn run<R, F>(&self, work: F) -> Result<R, E>
    where
        R: Send + 'static,
        F: FnOnce(&mut T) -> Result<R, E> + Send + 'static,
    {
        let permit = self.0.free.clone().acquire_owned().await;
        let inner = self.0.clone();
        let task = tokio::task::spawn_blocking(move || {
            let _permit = permit;
            let idle = || inner.idle.lock().unwrap_or_else(PoisonError::into_inner);
            let known = idle().pop();
            let mut connection = match known {
                Some(connection) => connection,
                None => (inner.open)()?,
            };
            let result = work(&mut connection)?;
            idle().push(connection);
            Ok(result)
        });
        match task.await {
            Ok(result) => result,
            // The panic belongs to the route, which answers with a 500.
            Err(error) => std::panic::resume_unwind(error.into_panic()),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::sync::atomic::{AtomicUsize, Ordering};
    use std::time::Duration;

    fn counted(limit: usize) -> (Connections<usize, &'static str>, Arc<AtomicUsize>) {
        let opened = Arc::new(AtomicUsize::new(0));
        let count = opened.clone();
        let open = move || Ok(count.fetch_add(1, Ordering::SeqCst));
        (Connections::new(limit, open), opened)
    }

    #[tokio::test]
    async fn connections_are_reused_and_limited() {
        let (connections, opened) = counted(2);
        let active = Arc::new(AtomicUsize::new(0));
        let tasks: Vec<_> = (0..20)
            .map(|_| {
                let (connections, active) = (connections.clone(), active.clone());
                tokio::spawn(async move {
                    connections
                        .run(move |_| {
                            let now = active.fetch_add(1, Ordering::SeqCst) + 1;
                            std::thread::sleep(Duration::from_millis(5));
                            active.fetch_sub(1, Ordering::SeqCst);
                            Ok(now)
                        })
                        .await
                })
            })
            .collect();
        for task in tasks {
            assert!(task.await.unwrap().unwrap() <= 2);
        }
        assert_eq!(opened.load(Ordering::SeqCst), 2);
    }

    #[tokio::test]
    async fn a_failed_connection_is_closed() {
        let (connections, _) = counted(1);
        let number = || connections.run(|connection| Ok(*connection));
        assert_eq!((number().await, number().await), (Ok(0), Ok(0)));
        assert_eq!(connections.run(|_| Err::<(), _>("lost")).await, Err("lost"));
        assert_eq!(number().await, Ok(1));
        let other = connections.clone();
        let panicked = tokio::spawn(async move { other.run::<(), _>(|_| panic!("bug")).await });
        assert!(panicked.await.unwrap_err().is_panic());
        assert_eq!(number().await, Ok(2));
    }

    #[tokio::test]
    async fn a_connection_that_cannot_open_is_tried_again() {
        let tries = AtomicUsize::new(0);
        let connections = Connections::new(1, move || match tries.fetch_add(1, Ordering::SeqCst) {
            0 => Err("refused"),
            n => Ok(n),
        });
        assert_eq!(connections.run(|n| Ok(*n)).await, Err("refused"));
        assert_eq!(connections.run(|n| Ok(*n)).await, Ok(1));
    }
}
