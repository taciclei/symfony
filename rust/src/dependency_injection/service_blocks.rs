//! Indent generated service blocks without allocating an array of lines.
//! PHP treats the single byte "0" as false, even in the middle of a block.
pub(super) const LIMIT: usize = 1 << 20;

pub(super) fn indent(code: &[u8]) -> Option<Vec<u8>> {
    let mut out = Vec::new();
    indent_into(&mut out, code)?;
    Some(out)
}

pub(super) fn indent_into(out: &mut Vec<u8>, code: &[u8]) -> Option<()> {
    if code.len() > LIMIT {
        return None;
    }
    out.try_reserve(code.len().saturating_add(64).min(LIMIT))
        .ok()?;
    let mut start = 0;
    for end in memchr::memchr_iter(b'\n', code).chain(std::iter::once(code.len())) {
        let next = (end + 1).min(code.len());
        let prefix = !matches!(&code[start..end], b"" | b"0");
        let count = next - start + if prefix { 4 } else { 0 };
        if out.len() + count > LIMIT {
            return None;
        }
        out.try_reserve(count).ok()?;
        if prefix {
            out.extend_from_slice(b"    ");
        }
        out.extend_from_slice(&code[start..next]);
        start = next;
    }
    Some(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn keeps_empty_lines_and_terminal_newlines() {
        assert_eq!(indent(b"").unwrap(), b"");
        assert_eq!(indent(b"\na\n\nb\n").unwrap(), b"\n    a\n\n    b\n");
        assert_eq!(indent(b"a").unwrap(), b"    a");
    }

    #[test]
    fn keeps_php_false_lines_unindented() {
        assert_eq!(indent(b"0\n00\n 0\n0").unwrap(), b"0\n    00\n     0\n0");
    }

    #[test]
    fn treats_input_as_bytes() {
        assert_eq!(
            indent(b"\r\n\0\n\xff").unwrap(),
            b"    \r\n    \0\n    \xff"
        );
    }

    #[test]
    fn checks_the_limit_after_expansion() {
        assert!(indent(&vec![b'x'; LIMIT - 4]).is_some());
        assert!(indent(&vec![b'x'; LIMIT - 3]).is_none());
        assert!(indent(&vec![b'\n'; LIMIT + 1]).is_none());
    }
}
