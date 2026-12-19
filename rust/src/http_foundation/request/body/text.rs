use std::borrow::Cow;

// No escapes or unescaped control bytes are allowed in a plain string.
// A bitwise reduction lets the compiler check an entire block at a time.
#[inline]
fn special(byte: u8) -> bool {
    (byte < 32) | (byte == b'"') | (byte == b'\\')
}

#[inline]
fn first(bytes: &[u8]) -> usize {
    let mut offset = 0;
    for block in bytes.as_chunks::<32>().0 {
        if block
            .iter()
            .fold(0_u8, |flags, &byte| flags | u8::from(special(byte)))
            != 0
        {
            break;
        }
        offset += 32;
    }
    bytes[offset..]
        .iter()
        .position(|&b| special(b))
        .map_or(bytes.len(), |n| offset + n)
}

#[inline]
fn validate(bytes: &[u8]) -> Option<&str> {
    if bytes.len() < 64 {
        std::str::from_utf8(bytes).ok()
    } else {
        simdutf8::basic::from_utf8(bytes).ok()
    }
}

// The opening quote has already been consumed. Return the remainder only
// after validating the complete string, even across a multibyte boundary.
pub(super) fn quoted(bytes: &[u8]) -> Option<(Cow<'_, str>, &[u8])> {
    let end = first(bytes);
    match bytes.get(end)? {
        b'"' => Some((Cow::Borrowed(validate(&bytes[..end])?), &bytes[end + 1..])),
        b'\\' => escaped(bytes, end),
        _ => None,
    }
}

// Decode simple escapes only. A Unicode escape, control byte or invalid
// UTF-8 sends the original document to PHP, including any earlier escapes.
fn escaped(bytes: &[u8], start: usize) -> Option<(Cow<'_, str>, &[u8])> {
    let mut value = Vec::with_capacity(bytes.len().min(4096));
    value.extend_from_slice(&bytes[..start]);
    let mut input = &bytes[start..];
    while let Some((&byte, rest)) = input.split_first() {
        input = rest;
        match byte {
            b'"' => {
                return Some((Cow::Owned(String::from_utf8(value).ok()?), rest));
            }
            b'\\' => {
                let (&escaped, tail) = input.split_first()?;
                input = tail;
                value.push(match escaped {
                    b'"' | b'\\' | b'/' => escaped,
                    b'b' => 8,
                    b'f' => 12,
                    b'n' => b'\n',
                    b'r' => b'\r',
                    b't' => b'\t',
                    _ => return None,
                });
            }
            0..=31 => return None,
            _ => value.push(byte),
        }
    }
    None
}

#[cfg(test)]
mod tests {
    use super::quoted;
    use std::borrow::Cow;

    #[test]
    fn blocks_do_not_hide_delimiters_or_control_bytes() {
        for index in 0..130 {
            let mut input = [b'a'; 132];
            input[131] = b'"';
            for byte in [b'"', 0, 31, b'\\'] {
                input[index] = byte;
                match quoted(&input) {
                    Some((name, tail)) => {
                        assert_eq!(byte, b'"');
                        assert_eq!(name.len(), index);
                        assert_eq!(tail, &input[index + 1..]);
                    }
                    None => assert_ne!(byte, b'"'),
                }
            }
        }
    }

    #[test]
    fn validate_complete_multibyte_sequences_on_both_sides_of_a_block() {
        for length in [31, 32, 61, 62, 63, 64, 65, 127, 128, 4095, 65_520] {
            let value = format!("{}🐘é", "x".repeat(length));
            let field = format!("{value}\",");
            assert_eq!(
                quoted(field.as_bytes()),
                Some((Cow::Borrowed(value.as_str()), &b","[..]))
            );
            let mut invalid = field.into_bytes();
            invalid[length + 1] = 0xff;
            assert_eq!(quoted(&invalid), None);
        }
    }

    #[test]
    fn escaped_bytes_and_the_unconsumed_suffix_are_distinct() {
        let (text, rest) = quoted(br#"a\n\"\\\/\b\f\r\t",42"#).unwrap();
        assert_eq!(text, "a\n\"\\/\x08\x0c\r\t");
        assert_eq!(rest, b",42");
        for bad in [
            br#"\u0000""#.as_slice(),
            b"\\n\xff\"",
            b"\\n\n\"",
            b"\\x\"",
            b"\\",
        ] {
            assert!(quoted(bad).is_none());
        }
    }
}
