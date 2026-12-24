use super::super::internal::symfony_zend_match_cached;
use super::pattern::symfony_rust_matcher_pattern;
use ext_php_rs::types::Zval;

unsafe extern "C" {
    fn symfony_zend_pcre_defaults() -> bool;
    fn symfony_zend_path_frame(source: &Zval, frame: *mut Zval) -> bool;
    fn symfony_zend_path_remember(source: &Zval, frame: &Zval);
}

// Symfony uses the sD modifiers. An end anchor requires the true end of
// the subject. Reject escapes and metacharacters before making a decision.
fn literal_match(source: &[u8], path: &[u8]) -> Option<bool> {
    let start = source.strip_prefix(b"^");
    let body = start.unwrap_or(source);
    let end = body.strip_suffix(b"$");
    let literal = end.unwrap_or(body);
    if literal.len() > 128
        || !literal
            .iter()
            .all(|c| c.is_ascii_alphanumeric() || matches!(c, b'_' | b'-' | b'/' | b' '))
    {
        return None;
    }
    Some(match (start, end) {
        (Some(_), Some(_)) => path == literal,
        (Some(_), None) => path.starts_with(literal),
        (None, Some(_)) => path.ends_with(literal),
        (None, None) if literal.is_empty() => true,
        (None, None) if path.len() <= 32 => path.windows(literal.len()).any(|s| s == literal),
        _ => return None,
    })
}

#[unsafe(no_mangle)]
extern "C" fn symfony_matcher_path_test(source: &Zval, decoded: &Zval) -> i32 {
    let (Some(regexp), Some(path)) = (source.zend_str(), decoded.zend_str()) else {
        return -1;
    };
    if let Some(matches) = literal_match(regexp.as_bytes(), path.as_bytes())
        // SAFETY: Only inspect the current thread's error, observer and limit flags.
        && unsafe { symfony_zend_pcre_defaults() }
    {
        return i32::from(matches);
    }
    // Include the four framing bytes in the 4 KiB cache limit.
    if regexp.as_bytes().len() > 4092 {
        return -1;
    }
    let mut frame = Zval::new();
    let mut result = Zval::new();
    // SAFETY: The caller roots the strings. Zend retains independent string
    // references and releases them on eviction or at request shutdown.
    unsafe {
        if !symfony_zend_path_frame(source, &mut frame) {
            let Ok(pattern) = symfony_rust_matcher_pattern(source, false) else {
                return -1;
            };
            symfony_zend_path_remember(source, &pattern);
            frame = pattern;
        }
        if !symfony_zend_match_cached(&frame, decoded, &mut result) {
            return -1;
        }
    }
    i32::from(result.long() == Some(1))
}

#[cfg(test)]
mod tests {
    use super::literal_match;

    #[test]
    fn path_anchors_match_bytes() {
        assert_eq!(literal_match(b"^/v1/", b"/v1/foo"), Some(true));
        assert_eq!(literal_match(b"foo$", b"/foo\n"), Some(false));
        assert_eq!(literal_match(b"^foo$", b"/foo"), Some(false));
        assert_eq!(literal_match(b"foo", b"\xff\0foo\n"), Some(true));
        assert_eq!(literal_match(b"", b""), Some(true));
        assert_eq!(literal_match(b"^$", b"/"), Some(false));
    }

    #[test]
    fn skip_ambiguous_or_expensive_literal_checks() {
        for rule in [
            br"foo\$".as_slice(),
            b"^a|b$",
            b"..",
            b"[]",
            b"^foo$$",
            b"\xff",
        ] {
            assert_eq!(literal_match(rule, b"/foo"), None);
        }
        assert_eq!(literal_match(b"x", &[b'x'; 32]), Some(true));
        assert_eq!(literal_match(b"x", &[b'x'; 33]), None);
        assert_eq!(literal_match(&[b'x'; 129], b""), None);
    }
}
