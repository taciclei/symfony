//! Subscriber types allow a leading question mark and one kind of
//! composition. Keep the identifier rules shared with autowiring.
use super::autowiring;

/// A line ending can match PCRE's end assertion. Unusually large inputs
/// and long chains can depend on engine limits. Let PHP decide those.
pub(super) fn valid(input: &[u8]) -> Option<bool> {
    if input.len() > 512 || input.contains(&b'\n') || input.contains(&b'\r') {
        return None;
    }
    let ty = input.strip_prefix(b"?").unwrap_or(input);
    let mut operator = None;
    let mut start = 0;
    let mut parts = 1;
    for (index, &byte) in ty.iter().enumerate() {
        if matches!(byte, b'\\' | b'&' | b'|') {
            parts += 1;
            if parts > 32 {
                return None;
            }
        }
        if matches!(byte, b'&' | b'|') {
            if operator.is_some_and(|op| op != byte) || !class(&ty[start..index]) {
                return Some(false);
            }
            operator = Some(byte);
            start = index + 1;
        }
    }
    Some(class(&ty[start..]))
}

fn class(name: &[u8]) -> bool {
    matches!(autowiring::alias(name), Some((_, [])))
}

#[cfg(test)]
mod tests {
    use super::valid;

    #[test]
    fn optional_types_and_groups() {
        for name in [
            br"A\B" as &[u8],
            b"?A",
            br"?A\B|C|D\E",
            br"A&B\C&_2",
            b"\xff\\\x7f0",
        ] {
            assert_eq!(valid(name), Some(true));
        }
    }

    #[test]
    fn malformed_or_mixed_groups() {
        for name in [
            b"" as &[u8],
            b"?",
            b"??A",
            br"\A",
            br"A\",
            br"A\\B",
            b"A&&B",
            b"A&",
            b"A|B&C",
            b"A&B|C",
            b"A|?B",
            b"A $name",
            b"A\0",
            b"2Foo",
            b"A|3",
        ] {
            assert_eq!(valid(name), Some(false));
        }
    }

    #[test]
    fn initial_and_following_bytes_are_distinct() {
        for c in 0..=255u8 {
            if matches!(c, b'\n' | b'\r') {
                continue;
            }
            let initial = c.is_ascii_alphabetic() || c == b'_' || c >= 127;
            assert_eq!(valid(&[c]), Some(initial));
            assert_eq!(valid(&[b'A', c]), Some(initial || c.is_ascii_digit()));
            assert_eq!(valid(&[b'A', b'|', c]), Some(initial));
        }
    }

    #[test]
    fn pcre_edge_cases_stay_with_the_caller() {
        assert_eq!(valid(b"A\n"), None);
        assert_eq!(valid(b"A\r\n"), None);
        assert_eq!(valid(&[b'A'; 512]), Some(true));
        assert_eq!(valid(&[b'A'; 513]), None);
        assert_eq!(valid(["A"; 32].join("|").as_bytes()), Some(true));
        assert_eq!(valid(["A"; 33].join("\\").as_bytes()), None);
    }
}
