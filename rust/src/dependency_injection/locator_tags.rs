//! Key inheritance for unwrapped service locator entries.

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub(super) enum Key<T> {
    Name(T),
    Index(i64),
}

/// Explicit string keys leave the next index alone. After an integer gap
/// all subsequent keys are literal, even if they resume the original list.
pub(super) struct Cursor(Option<i64>);

impl Cursor {
    pub fn new() -> Self {
        Self(Some(0))
    }

    pub fn key<T>(&mut self, key: Key<T>, reference: Option<T>) -> Key<T> {
        let Key::Index(index) = key else {
            return key;
        };
        if self.0 != Some(index) {
            self.0 = None;
            return key;
        }
        self.0 = index.checked_add(1);
        reference.map_or(key, Key::Name)
    }

    /// The caller compares this with the number of *distinct* PHP keys
    /// after numeric-string conversion and all overwrites.
    pub fn sort_count(self) -> Option<i64> {
        self.0
    }
}

#[cfg(test)]
mod tests {
    use super::{Cursor, Key::*};

    #[test]
    fn string_keys_do_not_consume_a_position() {
        let mut cursor = Cursor::new();
        assert_eq!(cursor.key(Name("label"), Some("a")), Name("label"));
        assert_eq!(cursor.key(Index(0), Some("a")), Name("a"));
        assert_eq!(cursor.key(Name("db"), Some("b")), Name("db"));
        assert_eq!(cursor.key(Index(1), Some("b")), Name("b"));
        assert_eq!(cursor.sort_count(), Some(2));
    }

    #[test]
    fn a_gap_never_restarts_numbering() {
        for gap in [-1, 3, i64::MIN, i64::MAX] {
            let mut cursor = Cursor::new();
            assert_eq!(cursor.key(Index(0), Some("x")), Name("x"));
            assert_eq!(cursor.key(Index(gap), Some("y")), Index(gap));
            assert_eq!(cursor.key(Index(1), Some("z")), Index(1));
            assert_eq!(cursor.sort_count(), None);
        }
    }

    #[test]
    fn scalars_advance_the_counter_without_inheriting_a_key() {
        let mut cursor = Cursor::new();
        assert_eq!(cursor.key(Index(0), None::<&str>), Index(0));
        assert_eq!(cursor.key(Index(1), Some("007")), Name("007"));
        assert_eq!(cursor.sort_count(), Some(2));
    }

    #[test]
    fn collisions_preserve_both_writes_and_the_original_count() {
        let mut cursor = Cursor::new();
        let id = b"bin\0\xff";
        assert_eq!(cursor.key(Index(0), Some(id)), Name(id));
        assert_eq!(cursor.key(Index(1), Some(id)), Name(id));
        assert_eq!(cursor.sort_count(), Some(2));
    }

    #[test]
    fn empty_maps_still_reach_the_sort_hook() {
        assert_eq!(Cursor::new().sort_count(), Some(0));
    }
}
