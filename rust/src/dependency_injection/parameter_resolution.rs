//! Non-recursive parameter values that can be copied without calling PHP.
//! Literal keys stay byte-for-byte intact. PHP handles conversion of any
//! placeholder used as a key, including duplicates after substitution.

use super::{percent, placeholders};

pub(super) fn literal(bytes: &[u8]) -> bool {
    percent(bytes).is_none()
}

/// A whole placeholder preserves the type of the corresponding scalar.
/// Environment entries have their own lazy placeholder registry.
pub(super) fn direct_name(bytes: &[u8]) -> Option<&[u8]> {
    if bytes.len() > 65_536 || bytes.first() != Some(&b'%') {
        return None;
    }
    let token = placeholders::next(bytes)?;
    (token.whole() && !token.name.starts_with(b"env(")).then_some(token.name)
}

/// Rebuilding with array_combine resets the cursor and the append key.
/// Only skip arrays for which both already agree with a new array.
pub(super) fn reusable(cursor: u32, append: i64, size: u32, packed: bool) -> bool {
    cursor == 0 && (size == 0 || append == if packed { i64::from(size) } else { i64::MIN })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn exact_values_include_binary_parameter_names() {
        for (text, name) in [
            (b"%a%".as_slice(), b"a".as_slice()),
            (b"%\0\xff%", b"\0\xff"),
            (b"%12%", b"12"),
        ] {
            assert_eq!(direct_name(text), Some(name));
            assert!(!literal(text));
        }
        assert!(literal(b""));
        assert!(literal(b"plain\0\xff"));
    }

    #[test]
    fn defers_escaping_environment_and_partial_tokens() {
        for text in [
            b"%env(PORT)%".as_slice(),
            b"%x%\n",
            b"%%%x%%%",
            b"%%",
            b"prefix%key%",
            b"%a%%b%",
            b"%a b%",
        ] {
            assert_eq!(direct_name(text), None);
            assert!(!literal(text));
        }
        assert_eq!(direct_name(&[b'%'; 65_537]), None);
    }

    #[test]
    fn array_cursor_and_append_history_must_match() {
        assert!(reusable(0, 3, 3, true));
        assert!(!reusable(1, 3, 3, true));
        assert!(!reusable(0, 4, 3, true));
        assert!(reusable(0, i64::MIN, 2, false));
        assert!(!reusable(0, 0, 2, false));
        // PHP does not rebuild an empty array.
        assert!(reusable(0, 4, 0, false));
    }
}
