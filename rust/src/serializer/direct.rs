//! What a list remembers about the values that no normalizer supports.
use super::KINDS;
use crate::registry::copy;
use ext_php_rs::types::{ZendHashTable, ZendObject, Zval};
use std::cell::{Cell, OnceCell};

/// The kinds of values that a serializer returns as they are, until it learns
/// something. PHP publishes the answers for a type before it has asked all the
/// normalizers, and another fiber can be suspended in one of them.
#[derive(Default)]
pub(super) struct Direct {
    kinds: [Cell<bool>; KINDS.len()],
    // Whether PHP code could change the answers without being noticed.
    open: Cell<bool>,
    // Most lists have no PHP code to run.
    held: OnceCell<Box<Held>>,
}

/// The answers of a serializer before PHP code runs.
struct Held {
    // The property of the serializer.
    place: *const Zval,
    // The array that it had. PHP copies a shared array before it changes it, so
    // the new one has another address as long as this reference exists.
    answers: Cell<Zval>,
    seen: Cell<*const ZendHashTable>,
}

impl Direct {
    #[inline]
    pub(super) fn has(&self, kind: usize) -> bool {
        self.kinds[kind].get()
    }

    #[inline]
    pub(super) fn add(&self, kind: usize) {
        self.kinds[kind].set(true);
        self.open.set(true);
    }

    #[inline]
    pub(super) fn is_open(&self) -> bool {
        self.open.get()
    }

    /// Hold the answers while PHP code runs. The offset is the one of their
    /// property. The serializer must live longer than this value.
    #[cold]
    pub(super) fn hold(&self, serializer: &ZendObject, offset: usize) {
        self.open.set(false);
        self.held.get_or_init(|| {
            let held = Held {
                place: std::ptr::from_ref(serializer)
                    .wrapping_byte_add(offset)
                    .cast(),
                answers: Cell::new(Zval::new()),
                seen: Cell::new(std::ptr::null()),
            };
            held.update();
            Box::new(held)
        });
    }

    /// Forget the kinds if PHP code has changed the answers.
    #[inline]
    pub(super) fn check(&self) {
        if let Some(held) = self.held.get()
            && !std::ptr::eq(held.current(), held.seen.get())
        {
            self.forget(held);
        }
    }

    #[cold]
    fn forget(&self, held: &Held) {
        for kind in &self.kinds {
            kind.set(false);
        }
        held.update();
    }
}

impl Held {
    fn update(&self) {
        self.seen.set(self.current());
        // SAFETY: The serializer owns this property.
        self.answers.set(copy(unsafe { &*self.place }));
    }

    /// The address in the property. No reference has the one of an array.
    #[inline]
    fn current(&self) -> *const ZendHashTable {
        // SAFETY: The serializer owns this property.
        unsafe { (*self.place).value.arr }
    }
}
