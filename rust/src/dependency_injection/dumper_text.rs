//! PhpDumper handles a complete parameter before exporting the string.
//! The exported form has a different rule for quotes and adjacent percent signs.

fn space(byte: u8) -> bool {
    matches!(byte, b' ' | b'\t'..=b'\r')
}

pub(super) fn whole(text: &[u8]) -> Option<&[u8]> {
    let [b'%', name @ .., b'%'] = text else {
        return None;
    };
    (!name.is_empty() && !name.iter().any(|&b| b == b'%' || space(b))).then_some(name)
}

pub(super) struct Parts<'a> {
    source: &'a [u8],
    cursor: usize,
}

impl<'a> Parts<'a> {
    pub(super) fn new(source: &'a [u8]) -> Self {
        Self { source, cursor: 0 }
    }

    pub(super) fn tail(&self) -> &'a [u8] {
        &self.source[self.cursor..]
    }

    pub(super) fn next(&mut self) -> Option<(&'a [u8], &'a [u8])> {
        let mut at = self.cursor;
        let text = self.source;
        while let Some(delta) = memchr::memchr(b'%', &text[at..]) {
            let open = at + delta;
            at = open + 1;
            // Look behind in the whole export, including the previous match.
            if open != 0 && text[open - 1] == b'%' {
                continue;
            }
            let close = at
                + text[at..]
                    .iter()
                    .position(|&b| b == b'%' || b == b'\'' || space(b))?;
            if text[close] == b'%' && close > at {
                let literal = &text[self.cursor..open];
                self.cursor = close + 1;
                return Some((literal, &text[at..close]));
            }
            at = close + 1;
        }
        None
    }
}

#[cfg(test)]
mod tests {
    use super::{Parts, whole};

    #[test]
    fn a_whole_name_is_read_before_quoting() {
        assert_eq!(whole(b"%one'two%"), Some(b"one'two".as_slice()));
        assert_eq!(whole(b"%\0\xff%"), Some(b"\0\xff".as_slice()));
        for input in [
            b"".as_slice(),
            b"%",
            b"%%",
            b"%%%a%",
            b"%a%%b%",
            b"%x%\n",
            b"x%a%",
        ] {
            assert_eq!(whole(input), None);
        }
    }

    #[test]
    fn embedded_names_exclude_quotes_and_all_six_ascii_spaces() {
        for byte in [9, 10, 11, 12, 13, 32, b'\''] {
            let text = [b'%', b'a', byte, b'x', b'%', b'b', b'%'];
            let mut parts = Parts::new(&text);
            assert_eq!(parts.next(), Some((&text[..4], b"b".as_slice())));
            assert_eq!(parts.tail(), b"");
            if byte != b'\'' {
                assert_eq!(whole(&[b'%', b'a', byte, b'%']), None);
            }
        }
    }

    #[test]
    fn adjacent_percent_signs_cannot_open_a_second_name() {
        let mut parts = Parts::new(b"%%q%%:%a%%b% %c%!!");
        assert_eq!(parts.next(), Some((b"%%q%%:".as_slice(), b"a".as_slice())));
        assert_eq!(parts.next(), Some((b"%b% ".as_slice(), b"c".as_slice())));
        assert_eq!(parts.next(), None);
        assert_eq!(parts.tail(), b"!!");
    }

    #[test]
    fn preserve_binary_literals_and_a_trailing_delimiter() {
        let mut parts = Parts::new(b"\0%\xff% %name");
        assert_eq!(parts.next(), Some((b"\0".as_slice(), b"\xff".as_slice())));
        assert_eq!(parts.next(), None);
        assert_eq!(parts.tail(), b" %name");
    }
}
