//! Choose the next removal from the live container. Dropping a public
//! instance can replace the private map, so a second lookup must follow it.
#[repr(i32)]
#[derive(Debug, PartialEq, Eq)]
pub(super) enum Removal {
    Done = 0,
    Private = 1,
    Public = 2,
}

#[inline]
pub(super) fn removal(public: bool, private: impl FnOnce() -> bool) -> Removal {
    if public {
        Removal::Public
    } else if private() {
        Removal::Private
    } else {
        Removal::Done
    }
}

#[cfg(test)]
mod tests {
    use super::{Removal::*, removal};

    #[test]
    fn public_removal_precedes_every_private_lookup() {
        assert_eq!(Public, removal(true, || panic!("stale private lookup")));
    }

    #[test]
    fn private_keys_are_optional_even_after_public_removal() {
        assert_eq!(Private, removal(false, || true));
        assert_eq!(Done, removal(false, || false));
    }
}
