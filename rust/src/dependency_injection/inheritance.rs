//! Service inheritance uses PHP's numeric string rule, even for keys like
//! "01" that stay strings in a PHP array. Property keys never use this rule.

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Argument {
    Append,
    Replace(i64),
    Named,
}

fn digits(input: &mut &[u8]) -> bool {
    let start = input.len();
    while let [b'0'..=b'9', rest @ ..] = input {
        *input = rest;
    }
    input.len() < start
}

fn unsigned(s: &[u8]) -> &[u8] {
    match s {
        [b'+' | b'-', rest @ ..] => rest,
        _ => s,
    }
}

pub(super) fn numeric(bytes: &[u8]) -> bool {
    let space = |&c: &u8| matches!(c, b' ' | b'\t'..=b'\r');
    let mut bytes = bytes;
    while bytes.first().is_some_and(space) {
        bytes = &bytes[1..];
    }
    while bytes.last().is_some_and(space) {
        bytes = &bytes[..bytes.len() - 1];
    }
    let mut s = unsigned(bytes);
    let mut valid = digits(&mut s);
    if let [b'.', rest @ ..] = s {
        s = rest;
        valid |= digits(&mut s);
    }
    if let [b'e' | b'E', rest @ ..] = s {
        s = unsigned(rest);
        valid &= digits(&mut s);
    }
    valid && s.is_empty()
}

// An unusual suffix requires PHP's full integer conversion. In particular
// "index_1tail" addresses index 1, unlike a strict decimal parser.
pub(super) fn argument(key: Option<&[u8]>) -> Option<Argument> {
    let Some(key) = key else {
        return Some(Argument::Append);
    };
    if let Some(suffix) = key.strip_prefix(b"index_") {
        return std::str::from_utf8(suffix)
            .ok()?
            .parse()
            .ok()
            .map(Argument::Replace);
    }
    if matches!(
        key.first(),
        Some(b'0'..=b'9' | b'.' | b'+' | b'-' | b' ' | b'\t'..=b'\r')
    ) && numeric(key)
    {
        Some(Argument::Append)
    } else {
        Some(Argument::Named)
    }
}

#[cfg(test)]
mod tests {
    use super::{Argument::*, argument};

    #[test]
    fn integer_positions_append() {
        assert_eq!(Some(Append), argument(None));
    }

    #[test]
    fn decimal_keys_keep_php_numeric_semantics() {
        for key in [
            "01",
            "-.5",
            "+3.",
            " 4.2E-9\t",
            ".2e+1",
            "1e9999",
            "\x0b3\x0c",
            "-0",
        ] {
            assert_eq!(Some(Append), argument(Some(key.as_bytes())), "{key:?}");
        }
        for key in [
            "", "-", ".", "0x42", "1e", "e2", ".e1", "1e2.", "0\0", "NaN", "$arg", "１２",
        ] {
            assert_eq!(Some(Named), argument(Some(key.as_bytes())), "{key:?}");
        }
        assert_eq!(Some(Named), argument(Some(b"3\xff")));
    }

    #[test]
    fn positions_are_signed() {
        for (key, n) in [
            ("index_0", 0),
            ("index_+01", 1),
            ("index_-9", -9),
            ("index_-9223372036854775808", i64::MIN),
        ] {
            assert_eq!(Some(Replace(n)), argument(Some(key.as_bytes())));
        }
        assert_eq!(Some(Named), argument(Some(b"Index_1")));
    }

    #[test]
    fn conversions_stay_with_php() {
        for suffix in ["", "9tail", "1e2", "9223372036854775808", " 1.8"] {
            assert_eq!(None, argument(Some(format!("index_{suffix}").as_bytes())));
        }
    }
}
