//! Check positional and named keys without reading service argument values.
//! Returning false preserves PHP's diagnostic order and unusual PCRE cases.

#[derive(Clone, Copy, Debug)]
pub(super) enum Key<'a> {
    Position(u64),
    Name(&'a [u8]),
}

fn identifier(name: &[u8]) -> bool {
    fn initial(c: u8) -> bool {
        c.is_ascii_alphabetic() || c == b'_' || c >= 0x7f
    }

    // Leave the final newline accepted by some PCRE modes to the PHP call.
    let Some((&first, rest)) = name.split_first() else {
        return false;
    };
    name.len() <= 4096 && initial(first) && rest.iter().all(|&c| initial(c) || c.is_ascii_digit())
}

/// Each constructor or method has its own sequence, starting at zero.
pub(super) fn ordered<'a>(keys: impl IntoIterator<Item = Key<'a>>) -> bool {
    let mut named = false;
    keys.into_iter().enumerate().all(|(index, key)| match key {
        Key::Position(position) => !named && position == index as u64,
        Key::Name(name) => {
            named = true;
            identifier(name)
        }
    })
}

#[cfg(test)]
mod tests {
    use super::{Key::*, *};

    #[test]
    fn checks_each_sequence_independently() {
        assert!(ordered([]));
        assert!(ordered([
            Position(0),
            Position(1),
            Name(b"_2"),
            Name(b"key")
        ]));
        assert!(ordered([Name(b"key")]));
        assert!(ordered([Position(0)]));
    }

    #[test]
    fn positional_arguments_cannot_follow_a_name_or_leave_a_gap() {
        assert!(!ordered([Name(b"key"), Position(1)]));
        assert!(!ordered([Position(1)]));
        assert!(!ordered([Position(0), Position(2)]));
        assert!(!ordered([Position(u64::MAX)]));
    }

    #[test]
    fn names_use_byte_ranges() {
        for c in 0..=255 {
            let first = matches!(c, b'a'..=b'z' | b'A'..=b'Z' | b'_' | 127..=255);
            assert_eq!(ordered([Name(&[c])]), first);
            assert_eq!(ordered([Name(&[b'a', c])]), first || c.is_ascii_digit());
        }
    }

    #[test]
    fn ambiguous_or_oversized_names_return_to_php() {
        for name in [
            b"".as_slice(),
            b"key\n",
            b"a\0b",
            b"09",
            b"not-valid",
            &[b'x'; 4097],
        ] {
            assert!(!ordered([Name(name)]));
        }
        assert!(ordered([Name(&[b'x'; 4096])]));
    }

    #[test]
    fn stops_at_the_first_invalid_key() {
        assert!(!ordered(
            [Position(2)]
                .into_iter()
                .chain(std::iter::once_with(|| panic!("unexpected key")))
        ));
    }
}
