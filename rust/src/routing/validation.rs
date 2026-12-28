//! Build URL generator patterns. PHP runs the resulting PCRE expression.

// Symfony removes assertions before validating generated URL parts.
// The original expression balances parentheses and skips escaped bytes.
// Leave ambiguous or incomplete groups to preg_replace.
fn assertion_end(input: &[u8]) -> Option<usize> {
    let mut depth = 1;
    let mut i = 3;
    while i < input.len() {
        match input[i] {
            b'\\' => {
                i += 1;
                if *input.get(i)? == b'\n' {
                    return None;
                }
            }
            b'(' => {
                if depth == 8 {
                    return None;
                }
                depth += 1;
            }
            b')' => {
                depth -= 1;
                if depth == 0 {
                    return Some(i + 1);
                }
            }
            _ => {}
        }
        i += 1;
    }
    None
}

pub(super) fn pattern<'a>(mut raw: &[u8], utf8: bool, out: &'a mut [u8]) -> Option<&'a [u8]> {
    let prefix = b"#^(?:";
    let suffix: &[u8] = if utf8 { b")$#iu" } else { b")$#i" };
    if raw.len() > out.len().checked_sub(prefix.len() + suffix.len())? {
        return None;
    }
    out[..prefix.len()].copy_from_slice(prefix);
    let mut used = prefix.len();
    let mut from = 0;
    while let Some(offset) = raw[from..].iter().position(|&b| b == b'(') {
        let start = from + offset;
        let group = &raw[start..];
        if matches!(
            group,
            [b'(', b'?', b'=' | b'!', ..] | [b'(', b'?', b'<', b'=' | b'!', ..]
        ) {
            let end = assertion_end(group)?;
            out[used..used + start].copy_from_slice(&raw[..start]);
            used += start;
            raw = &group[end..];
            from = 0;
        } else {
            from = start + 1;
        }
    }
    out[used..used + raw.len()].copy_from_slice(raw);
    used += raw.len();
    out[used..used + suffix.len()].copy_from_slice(suffix);
    Some(&out[..used + suffix.len()])
}

/// The requirement without its assertions, as the generator reads it.
pub(super) fn stripped<'a>(raw: &[u8], out: &'a mut [u8]) -> Option<&'a [u8]> {
    let pattern = pattern(raw, false, out)?;
    Some(&pattern[5..pattern.len() - 4])
}

#[cfg(test)]
mod tests {
    use super::pattern;

    #[test]
    fn keeps_anchors_and_case_flags() {
        let mut out = [0; 64];
        assert_eq!(
            pattern(b"foo|bar", false, &mut out),
            Some(&b"#^(?:foo|bar)$#i"[..])
        );
        assert_eq!(
            pattern(b"\\p{L}+", true, &mut out),
            Some(&b"#^(?:\\p{L}+)$#iu"[..])
        );
        assert_eq!(
            pattern(b"\0\xff", false, &mut out),
            Some(&b"#^(?:\0\xff)$#i"[..])
        );
    }

    #[test]
    fn removes_only_assertions() {
        let mut out = [0; 64];
        assert_eq!(
            pattern(b"(?=1)(?!2)(?<=3)(?<!4)", false, &mut out),
            Some(&b"#^(?:)$#i"[..])
        );
        assert_eq!(
            pattern(b"a(?=b)(?:c)(?i:d)(?!e)f", true, &mut out),
            Some(&b"#^(?:a(?:c)(?i:d)f)$#iu"[..])
        );
    }

    #[test]
    fn nested_and_escaped_parentheses() {
        let mut out = [0; 64];
        for rule in [
            br"a(?=b(?:c)(?!d))z".as_slice(),
            br"a(?<!b\(c\)d)z",
            br"a(?=b\\)z",
        ] {
            assert_eq!(pattern(rule, false, &mut out), Some(&b"#^(?:az)$#i"[..]));
        }
    }

    #[test]
    fn malformed_or_deep_groups_return_to_php() {
        let mut out = [0; 64];
        for rule in [
            b"(?=a".as_slice(),
            b"(?=a\\",
            b"(?=a\\\n)",
            b"(?=((((((((x)))))))))",
        ] {
            assert_eq!(pattern(rule, false, &mut out), None);
        }
    }

    #[test]
    fn exact_size_includes_modifiers() {
        let mut out = [0; 10];
        assert_eq!(pattern(b"x", false, &mut out), Some(&b"#^(?:x)$#i"[..]));
        assert_eq!(pattern(b"x", true, &mut out), None);
        assert_eq!(pattern(b"", true, &mut out), Some(&b"#^(?:)$#iu"[..]));
        assert_eq!(pattern(b"", false, &mut []), None);
    }
}
