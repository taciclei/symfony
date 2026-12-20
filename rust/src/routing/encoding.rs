//! Byte transformations shared by the regular and compiled URL generators.
//! The query is already encoded by PHP. A fragment is still raw input.
use std::borrow::Cow;

fn replacement(input: &[u8]) -> Option<(&'static [u8], usize)> {
    let literal: &[u8] = match input {
        [b'%', b'2', b'5', b'2', b'F', ..] => return Some((b"%2F", 5)),
        [b'%', b'2', b'F', ..] => b"/",
        [b'%', b'3', b'F', ..] => b"?",
        [b'%', b'4', b'0', ..] => b"@",
        [b'%', b'3', b'A', ..] => b":",
        [b'%', b'2', b'1', ..] => b"!",
        [b'%', b'3', b'B', ..] => b";",
        [b'%', b'2', b'C', ..] => b",",
        [b'%', b'2', b'A', ..] => b"*",
        _ => return None,
    };
    Some((literal, 3))
}

pub(super) fn query(raw: &[u8]) -> Option<Cow<'_, [u8]>> {
    let mut output = Vec::new();
    let mut copied = 0;
    let mut offset = 0;
    while let Some(index) = raw[offset..].iter().position(|&b| b == b'%') {
        offset += index;
        if let Some((literal, consumed)) = replacement(&raw[offset..]) {
            if copied == 0 {
                output.try_reserve_exact(raw.len()).ok()?;
            }
            output.extend_from_slice(&raw[copied..offset]);
            output.extend_from_slice(literal);
            offset += consumed;
            copied = offset;
        } else {
            offset += 1;
        }
    }
    if copied == 0 {
        return Some(Cow::Borrowed(raw));
    }
    output.extend_from_slice(&raw[copied..]);
    Some(Cow::Owned(output))
}

fn allowed(byte: u8) -> bool {
    byte.is_ascii_alphanumeric()
        || matches!(
            byte,
            b'-' | b'.' | b'_' | b'~' | b'/' | b'?' | b'@' | b':' | b'!' | b';' | b',' | b'*'
        )
}

pub(super) fn fragment(raw: &[u8]) -> Option<Cow<'_, [u8]>> {
    const HEX: &[u8; 16] = b"0123456789ABCDEF";
    let mut output = Vec::new();
    let mut copied = 0;
    for (index, &byte) in raw.iter().enumerate() {
        // A pre-escaped uppercase slash survives one encoding pass.
        if allowed(byte) || (byte == b'%' && raw[index..].starts_with(b"%2F")) {
            continue;
        }
        if copied == 0 {
            output.try_reserve_exact(raw.len().checked_mul(3)?).ok()?;
        }
        output.extend_from_slice(&raw[copied..index]);
        output.extend_from_slice(&[
            b'%',
            HEX[usize::from(byte >> 4)],
            HEX[usize::from(byte & 15)],
        ]);
        copied = index + 1;
    }
    if copied == 0 {
        return Some(Cow::Borrowed(raw));
    }
    output.extend_from_slice(&raw[copied..]);
    Some(Cow::Owned(output))
}

#[cfg(test)]
mod tests {
    use super::{Cow, fragment, query};

    #[test]
    fn unchanged_bytes_reuse_the_input() {
        assert!(matches!(
            query(b"a=1&b=%23%3D%2B%2f%"),
            Some(Cow::Borrowed(_))
        ));
        assert!(matches!(
            fragment(b"abc_9-~./%2F?:@!;,*"),
            Some(Cow::Borrowed(_))
        ));
    }

    #[test]
    fn query_replacements_are_case_sensitive_and_non_recursive() {
        assert_eq!(
            query(b"q=%252F%2F%25252F%3F%40%3A%21%3B%2C%2A&v=%2f%2")
                .unwrap()
                .as_ref(),
            b"q=%2F/%25252F?@:!;,*&v=%2f%2"
        );
    }

    #[test]
    fn fragment_encodes_bytes_and_preserves_a_literal_slash_escape() {
        assert_eq!(
            fragment(b"\0a\xff%2f%2F%252F+&=# ?/").unwrap().as_ref(),
            b"%00a%FF%252f%2F%25252F%2B%26%3D%23%20?/"
        );
    }
}
