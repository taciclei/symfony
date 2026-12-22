//! Convert a quoted, exported PHP class name into a fully qualified name.
//! The caller falls back to PHP for dynamic expressions and diagnostics.

pub(super) const MAX_LITERAL: usize = 4096;

pub(super) fn qualified(input: &[u8]) -> Option<Vec<u8>> {
    if input.len() > MAX_LITERAL {
        return None;
    }
    let mut out = Vec::with_capacity(input.len());
    write(input, |byte| out.push(byte))?;
    Some(out)
}

/// Write into a caller's private buffer. Discard its contents on failure.
#[inline]
pub(super) fn write(input: &[u8], mut emit: impl FnMut(u8)) -> Option<()> {
    if input.len() > MAX_LITERAL {
        return None;
    }
    let raw = input.strip_prefix(b"'")?.strip_suffix(b"'")?;
    let mut bytes = raw.strip_prefix(b"\\\\").unwrap_or(raw);
    emit(b'\\');
    let mut start = true;
    while let Some((&byte, tail)) = bytes.split_first() {
        if !start && byte == b'\\' {
            bytes = tail.strip_prefix(b"\\")?;
            emit(b'\\');
            start = true;
        } else if byte == b'_'
            || byte >= 0x7f
            || byte.is_ascii_alphabetic()
            || (!start && byte.is_ascii_digit())
        {
            bytes = tail;
            emit(byte);
            start = false;
        } else {
            return None;
        }
    }
    (!start).then_some(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn root_and_namespace_separators_are_normalized_once() {
        for input in [br"'Shop\\A_2'" as &[u8], br"'\\Shop\\A_2'"] {
            assert_eq!(qualified(input).unwrap(), br"\Shop\A_2");
        }
        assert_eq!(qualified(b"'_\x7f\\\\\xff'").unwrap(), b"\\_\x7f\\\xff");
    }

    #[test]
    fn identifier_rules_restart_after_each_separator() {
        for byte in 0..=255u8 {
            let head = byte == b'_' || byte.is_ascii_alphabetic() || byte >= 127;
            assert_eq!(qualified(&[39, byte, 39]).is_some(), head);
            assert_eq!(qualified(&[39, 65, 92, 92, byte, 39]).is_some(), head);
            assert_eq!(
                qualified(&[39, 65, byte, 39]).is_some(),
                head || byte.is_ascii_digit()
            );
        }
    }

    #[test]
    fn leave_partial_names_expressions_and_large_inputs_to_php() {
        for raw in [
            "",
            "''",
            "Shop",
            "'A'\n",
            "'B$'",
            r"'A\B'",
            r"'A\\'",
            r"'A\\\\B'",
            r"'\\'",
        ] {
            assert!(qualified(raw.as_bytes()).is_none());
        }
        let mut full = vec![b'A'; MAX_LITERAL];
        full[0] = 39;
        full[MAX_LITERAL - 1] = 39;
        assert!(qualified(&full).is_some());
        full.insert(1, b'A');
        assert!(qualified(&full).is_none());
    }
}
