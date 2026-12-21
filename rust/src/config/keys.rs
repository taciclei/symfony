//! PHP array keys can be arbitrary bytes, including NUL and invalid UTF-8.
use std::borrow::Cow;

#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord)]
#[repr(u8)]
pub(super) enum Site {
    Plain = 1,
    Mixed = 2,
    Replace = 3,
}

pub(super) fn classify(name: &[u8]) -> Site {
    if !name.contains(&b'-') {
        Site::Plain
    } else if name.contains(&b'_') {
        Site::Mixed
    } else {
        Site::Replace
    }
}

// A renamed key always contains an underscore and cannot be a numeric PHP key.
// Short names fit in the caller's buffer. Longer names keep their exact length.
pub(super) fn replacement<'a>(name: &[u8], scratch: &'a mut [u8]) -> Cow<'a, [u8]> {
    fn convert(bytes: &mut [u8]) {
        for b in bytes {
            if *b == b'-' {
                *b = b'_';
            }
        }
    }
    if let Some(space) = scratch.get_mut(..name.len()) {
        space.copy_from_slice(name);
        convert(space);
        Cow::Borrowed(space)
    } else {
        let mut data = name.to_vec();
        convert(&mut data);
        Cow::Owned(data)
    }
}

pub(super) fn negative(index: i64) -> String {
    format!("_{}", index.unsigned_abs())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_dash_only_names_change() {
        assert_eq!(classify(b""), Site::Plain);
        assert_eq!(classify(b"child_name"), Site::Plain);
        assert_eq!(classify(b"some-child_name"), Site::Mixed);
        assert_eq!(classify(b"child--name"), Site::Replace);
    }

    #[test]
    fn exact_binary_keys() {
        let mut scratch = [0; 8];
        let name = b"-\0\xff--";
        let key = replacement(name, &mut scratch);
        assert!(matches!(key, Cow::Borrowed(_)));
        assert_eq!(&*key, b"_\0\xff__");
    }

    #[test]
    fn long_keys_keep_all_bytes() {
        let mut scratch = [0; 2];
        assert_eq!(&*replacement(b"a-b-c-", &mut scratch), b"a_b_c_");
    }

    #[test]
    fn negative_indices_cover_the_whole_php_integer_range() {
        assert_eq!(negative(-1), "_1");
        assert_eq!(negative(i64::MIN), "_9223372036854775808");
    }
}
