//! The memory that the bodies of the requests can take together.

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

/// The bytes that the server still accepts.
pub(crate) struct Budget(AtomicUsize);

impl Budget {
    pub(crate) fn new(bytes: usize) -> Arc<Self> {
        Arc::new(Self(AtomicUsize::new(bytes)))
    }

    /// The part of a request, which gives its bytes back at its end.
    pub(crate) fn share(self: &Arc<Self>) -> Share {
        Share {
            budget: self.clone(),
            bytes: 0,
        }
    }
}

pub(crate) struct Share {
    budget: Arc<Budget>,
    bytes: usize,
}

impl Share {
    /// Take more bytes, if there are enough of them.
    #[must_use]
    pub(crate) fn take(&mut self, bytes: usize) -> bool {
        let rest = &self.budget.0;
        let update = |rest: usize| rest.checked_sub(bytes);
        let taken = rest.fetch_update(Ordering::Relaxed, Ordering::Relaxed, update);
        if taken.is_ok() {
            self.bytes += bytes;
        }
        taken.is_ok()
    }
}

impl Drop for Share {
    fn drop(&mut self) {
        self.budget.0.fetch_add(self.bytes, Ordering::Relaxed);
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_bytes_are_given_back() {
        let budget = Budget::new(10);
        let (mut first, mut second) = (budget.share(), budget.share());
        assert!(first.take(4) && first.take(2));
        assert!(!second.take(5) && second.take(4));
        drop(first);
        assert!(second.take(6) && !second.take(1));
    }
}
