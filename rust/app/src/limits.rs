//! The memory that the requests can take together: their bodies, and the values
//! that are made from them.

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use http::StatusCode;

/// The bytes that the server still accepts.
#[derive(Debug)]
pub(crate) struct Budget(AtomicUsize);

impl Budget {
    pub(crate) fn new(bytes: usize) -> Arc<Self> {
        Arc::new(Self(AtomicUsize::new(bytes)))
    }

    /// The part of a request, which gives its bytes back at its end.
    pub(crate) fn share(self: &Arc<Self>, limit: usize) -> Share {
        Share {
            budget: self.clone(),
            limit,
            bytes: AtomicUsize::new(0),
        }
    }
}

#[derive(Debug)]
pub(crate) struct Share {
    budget: Arc<Budget>,
    limit: usize,
    bytes: AtomicUsize,
}

impl Share {
    /// Take more bytes. The error is a 413 if this request has too many of them,
    /// or a 503 if the others have left too few.
    pub(crate) fn take(&self, bytes: usize) -> Result<(), StatusCode> {
        // Only the thread of the request takes bytes here.
        if bytes > self.limit - self.bytes.load(Ordering::Relaxed) {
            return Err(StatusCode::PAYLOAD_TOO_LARGE);
        }
        let rest = &self.budget.0;
        let update = |rest: usize| rest.checked_sub(bytes);
        rest.fetch_update(Ordering::Relaxed, Ordering::Relaxed, update)
            .map_err(|_| StatusCode::SERVICE_UNAVAILABLE)?;
        self.bytes.fetch_add(bytes, Ordering::Relaxed);
        Ok(())
    }
}

impl Drop for Share {
    fn drop(&mut self) {
        self.budget
            .0
            .fetch_add(*self.bytes.get_mut(), Ordering::Relaxed);
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_bytes_are_given_back() {
        let budget = Budget::new(10);
        let (first, second) = (budget.share(7), budget.share(20));
        let others = Err(StatusCode::SERVICE_UNAVAILABLE);
        assert_eq!((first.take(4), first.take(2)), (Ok(()), Ok(())));
        assert_eq!(first.take(2), Err(StatusCode::PAYLOAD_TOO_LARGE));
        assert_eq!((second.take(5), second.take(4)), (others, Ok(())));
        drop(first);
        assert_eq!((second.take(6), second.take(1)), (Ok(()), others));
    }
}
