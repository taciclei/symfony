//! Decide which class-table keys belong to ReflectionClass::getMethods().
//! A subclass inherits public and protected methods. Private methods
//! reserve a name only on the class that declares them.

pub(super) const VISIBLE: u8 = 1;
pub(super) const PRIVATE: u8 = 2;
pub(super) const OWN: u8 = 4;

pub(super) fn include(flags: u8, key: &[u8], name: &[u8]) -> Option<bool> {
    if flags & VISIBLE == 0 || flags & (PRIVATE | OWN) == PRIVATE {
        return Some(false);
    }
    // Zend normally indexes methods by the folded declaration. Defer to
    // reflection for a noncanonical table instead of guessing the name.
    if key.len() != name.len()
        || !key
            .iter()
            .zip(name)
            .all(|(&k, &n)| k == n.to_ascii_lowercase())
    {
        return None;
    }
    Some(true)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn inherited_private_methods_are_excluded() {
        for (flags, expected) in [
            (0, false),
            (OWN, false),
            (VISIBLE, true),
            (VISIBLE | PRIVATE, false),
            (VISIBLE | PRIVATE | OWN, true),
        ] {
            assert_eq!(include(flags, b"get", b"Get"), Some(expected));
        }
    }

    #[test]
    fn name_comparison_folds_only_ascii() {
        assert_eq!(include(VISIBLE, b"a\xff", b"A\xff"), Some(true));
        assert_eq!(include(VISIBLE, b"get", b"get2"), None);
        assert_eq!(include(VISIBLE, b"set", b"Get"), None);
        assert_eq!(include(VISIBLE, b"GET", b"GET"), None);
    }
}
