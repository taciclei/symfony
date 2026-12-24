//! The compiler treats a single placeholder as a typed value. In a longer
//! string, only unescaped placeholders are substituted, in source order.

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub(super) struct Placeholder<'a> {
    pub literal: &'a [u8],
    pub name: &'a [u8],
    pub tail: &'a [u8],
}

impl Placeholder<'_> {
    pub fn whole(&self) -> bool {
        self.literal.is_empty() && self.tail.is_empty()
    }
}

// The patterns use byte semantics without the Unicode modifier. PCRE's
// whitespace set includes vertical tab, which is not ASCII whitespace in Rust.
#[inline]
fn whitespace(byte: u8) -> bool {
    matches!(byte, b'\t'..=b'\r' | b' ')
}

pub(super) fn next(text: &[u8]) -> Option<Placeholder<'_>> {
    let mut cursor = 0;
    while let Some(delta) = super::percent(&text[cursor..]) {
        let opening = cursor + delta;
        let start = opening + 1;
        if text.get(start) == Some(&b'%') {
            // Keep the original pair for the later unescapeValue pass.
            cursor = start + 1;
            continue;
        }

        let end = start
            + text[start..]
                .iter()
                .position(|&b| b == b'%' || whitespace(b))?;
        if text[end] == b'%' {
            return Some(Placeholder {
                literal: &text[..opening],
                name: &text[start..end],
                tail: &text[end + 1..],
            });
        }
        cursor = end + 1;
    }
    None
}

#[cfg(test)]
mod tests {
    use super::next;

    #[test]
    fn only_the_whole_input_preserves_the_parameter_type() {
        assert!(next(b"%port%").unwrap().whole());
        for text in [
            b"%port%\n".as_slice(),
            b"%port%\r\n",
            b":%port%",
            b"%port%%",
        ] {
            assert!(!next(text).unwrap().whole());
        }
    }

    #[test]
    fn adjacent_markers_are_not_an_escape() {
        let host = next(b"tcp://%host%:%port%%path%").unwrap();
        assert_eq!(b"tcp://", host.literal);
        assert_eq!(b"host", host.name);
        let port = next(host.tail).unwrap();
        assert_eq!(b":", port.literal);
        assert_eq!(b"port", port.name);
        assert_eq!(b"path", next(port.tail).unwrap().name);
    }

    #[test]
    fn paired_percents_remain_in_the_literal() {
        assert!(next(b"%%x%% %%%%").is_none());
        let found = next(b"%%%x%%%").unwrap();
        assert_eq!(b"%%", found.literal);
        assert_eq!(b"x", found.name);
        assert_eq!(b"%%", found.tail);
    }

    #[test]
    fn malformed_prefixes_do_not_consume_the_next_opener() {
        for byte in [9, 10, 11, 12, 13, 32] {
            let text = [b'%', b'a', byte, b'%', b'x', b'%'];
            assert_eq!(b"x", next(&text).unwrap().name);
        }
        for text in [b"%".as_slice(), b"%a", b"{% block body %}", b"50% of 100%"] {
            assert!(next(text).is_none());
        }
    }

    #[test]
    fn identifiers_need_not_be_unicode() {
        let found = next(b"x%\0\xff%y").unwrap();
        assert_eq!(b"\0\xff", found.name);
        assert_eq!(b"y", found.tail);
    }
}
