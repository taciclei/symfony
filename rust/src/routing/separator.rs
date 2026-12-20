//! Build the default path or host requirement used by RouteCompiler.
const SEPARATORS: &[u8] = b"/,;.:-_~+*=@|";

// Each flag corresponds to a separate conditional call in the PHP compiler.
pub(super) const QUOTE_DEFAULT: i64 = 1;
pub(super) const REPLACE: i64 = 2;
pub(super) const FIRST: i64 = 4;
pub(super) const CONTAINS: i64 = 8;
pub(super) const QUOTE_NEXT: i64 = 16;
pub(super) const ADJACENT: i64 = 32;

// The separator search strips {name} placeholders. The optional bang
// accepted by the main token parser is deliberately absent here.
fn placeholder(input: &[u8]) -> Option<&[u8]> {
    let tail = input.strip_prefix(b"{")?;
    let width = tail
        .iter()
        .take_while(|&&b| b.is_ascii_alphanumeric() || b == b'_' || b >= 128)
        .count();
    if width == 0 {
        return None;
    }
    tail[width..].strip_prefix(b"}")
}

// Two quoted separators and a possessive quantifier fit in nine bytes.
pub(super) fn pattern<'a>(
    input: &[u8],
    host: bool,
    utf8: bool,
    out: &'a mut [u8; 9],
) -> Option<(&'a [u8], i64)> {
    let mut sites = QUOTE_DEFAULT;
    if !input.is_empty() {
        sites |= REPLACE;
    }
    // Only the first remaining character matters. Avoid materializing
    // the whole suffix with its placeholders removed.
    let mut tail = input;
    while let Some(rest) = placeholder(tail) {
        tail = rest;
    }
    if !tail.is_empty() {
        sites |= CONTAINS;
        if utf8 {
            // Leave failed /^./u matches and their diagnostics to PHP.
            if tail[0] == b'\n' || std::str::from_utf8(input).is_err() {
                return None;
            }
            sites |= FIRST;
        }
    }
    let sep = tail.first().copied().filter(|b| SEPARATORS.contains(b));
    let (default, initial): (u8, &[u8]) = if host {
        (b'.', br"[^\.")
    } else {
        (b'/', b"[^/")
    };
    let mut n = initial.len();
    out[..n].copy_from_slice(initial);
    if let Some(b) = sep {
        sites |= ADJACENT;
        if b != default {
            sites |= QUOTE_NEXT;
            if b".:-+*=|".contains(&b) {
                out[n] = b'\\';
                n += 1;
            }
            out[n] = b;
            n += 1;
        }
    }
    out[n..n + 2].copy_from_slice(b"]+");
    n += 2;
    if input.is_empty() || (sep.is_some() && tail.len() == input.len()) {
        out[n] = b'+';
        n += 1;
    }
    Some((&out[..n], sites))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn default_separators_are_quoted_once() {
        let mut out = [0; 9];
        for (host, suffix, expected) in [
            (false, b"".as_slice(), br"[^/]++".as_slice()),
            (true, b"", br"[^\.]++"),
            (false, b"/next", br"[^/]++"),
            (true, b".org", br"[^\.]++"),
            (false, b".html", br"[^/\.]++"),
            (true, b"/end", br"[^\./]++"),
            (true, b"+{part}", br"[^\.\+]++"),
            (false, b"~", br"[^/~]++"),
        ] {
            assert_eq!(pattern(suffix, host, true, &mut out).unwrap().0, expected);
        }
    }

    #[test]
    fn adjacent_names_keep_backtracking() {
        let mut out = [0; 9];
        for suffix in [
            b"{page}".as_slice(),
            b"{a}{b}",
            b"{!a}.",
            b"{}.html",
            b"{bad.name}.txt",
            b"{{a}}.",
            b"{a}z/",
        ] {
            assert_eq!(pattern(suffix, false, true, &mut out).unwrap().0, br"[^/]+");
        }
        let suffix = "{a_0}{été}-{format}".as_bytes();
        assert_eq!(
            pattern(suffix, false, true, &mut out).unwrap().0,
            br"[^/\-]+"
        );
        let mut long = b"{a}".repeat(8192);
        long.extend_from_slice(b".end");
        assert_eq!(
            pattern(&long, false, true, &mut out).unwrap().0,
            br"[^/\.]+"
        );
    }

    #[test]
    fn tracks_independent_calls_in_both_branches() {
        let mut out = [0; 9];
        let mut sites = |s: &[u8], utf8| pattern(s, false, utf8, &mut out).unwrap().1;
        let stripped = QUOTE_DEFAULT | REPLACE;
        assert_eq!(sites(b"", true), QUOTE_DEFAULT);
        assert_eq!(sites(b"{a}", true), stripped);
        assert_eq!(sites(b"ab", false), stripped | CONTAINS);
        assert_eq!(sites(b"ab", true), stripped | CONTAINS | FIRST);
        assert_eq!(sites(b"/", true), stripped | CONTAINS | FIRST | ADJACENT);
        assert_eq!(
            sites(b"{a}.", true),
            stripped | CONTAINS | FIRST | ADJACENT | QUOTE_NEXT
        );
    }

    #[test]
    fn utf8_and_byte_modes_preserve_failure_boundaries() {
        let mut out = [0; 9];
        assert!(pattern(b"{a}\n", false, true, &mut out).is_none());
        assert!(pattern(b".\xff", true, true, &mut out).is_none());
        assert_eq!(pattern(b"\n", false, false, &mut out).unwrap().0, br"[^/]+");
        assert_eq!(
            pattern(b"{\xff}+", false, false, &mut out).unwrap().0,
            br"[^/\+]+"
        );
        assert_eq!(
            pattern("📖.{ext}".as_bytes(), true, true, &mut out)
                .unwrap()
                .0,
            br"[^\.]+"
        );
    }
}
