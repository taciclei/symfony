//! Match the byte traversal of RouteCompiler for ordinary and named groups.
use std::borrow::Cow;

// Each bit identifies a conditional PHP call site in the compiler.
pub(super) const MATCH: i64 = 1;
pub(super) const PLAIN: i64 = 2;
pub(super) const NAMED: i64 = 4;

// A failed search for a closing delimiter exhausts it for the rest
// of the input. Repeated incomplete names still take linear time.
#[derive(Default)]
struct Delimiters {
    angle_missing: bool,
    quote_missing: bool,
}

impl Delimiters {
    fn name_width(&mut self, tail: &[u8]) -> usize {
        let (offset, delimiter, missing) = match tail {
            [b'?', b'P', b'<', b'=' | b'!', ..] | [b'?', b'<', b'=' | b'!', ..] => return 0,
            [b'?', b'P', b'<', ..] => (3, b'>', &mut self.angle_missing),
            [b'?', b'<', ..] => (2, b'>', &mut self.angle_missing),
            [b'?', b'\'', ..] => (2, b'\'', &mut self.quote_missing),
            _ => return 0,
        };
        if *missing {
            return 0;
        }
        match tail[offset..].iter().position(|&b| b == delimiter) {
            Some(0) => 0,
            Some(n) => offset + n + 1,
            None => {
                *missing = true;
                0
            }
        }
    }
}

// Read the original bytes once. Insertions never affect the next
// position in the input. Preserve the compiler's skip after '(?'.
pub(super) fn convert(rule: &[u8]) -> (Cow<'_, [u8]>, i64) {
    let mut output = Vec::new();
    let mut delimiters = Delimiters::default();
    let mut from = 0;
    let mut i = 0;
    let mut sites = 0;
    while i + 2 < rule.len() {
        match rule[i] {
            b'\\' => {
                i += 2;
                continue;
            }
            b'(' => {}
            _ => {
                i += 1;
                continue;
            }
        }
        let tail = &rule[i + 1..];
        let width = if matches!(tail[0], b'*' | b'?') {
            sites |= MATCH;
            let n = delimiters.name_width(tail);
            if n == 0 {
                i += 3;
                continue;
            }
            sites |= NAMED;
            n
        } else {
            sites |= PLAIN;
            0
        };
        if output.is_empty() {
            output.reserve(rule.len() + 8);
        }
        output.extend_from_slice(&rule[from..=i]);
        output.extend_from_slice(b"?:");
        i += width + 1;
        from = i;
    }
    if from == 0 {
        return (Cow::Borrowed(rule), sites);
    }
    output.extend_from_slice(&rule[from..]);
    (Cow::Owned(output), sites)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn unchanged_bytes_are_borrowed() {
        for rule in [br"a\(b\)".as_slice(), b"ab()", b"\xff\0(", b""] {
            let (out, sites) = convert(rule);
            assert!(matches!(out, Cow::Borrowed(_)));
            assert_eq!(out.as_ref(), rule);
            assert_eq!(sites, 0);
        }
    }

    #[test]
    fn named_groups_keep_their_contents() {
        let (out, sites) = convert(b"(?P<n>(?<a>x)|(?'\xff'yz))");
        assert_eq!(out.as_ref(), b"(?:(?:x)|(?:yz))");
        assert_eq!(sites, MATCH | NAMED);
    }

    #[test]
    fn nested_and_escaped_groups_use_the_original_positions() {
        let (out, sites) = convert(b"((a)\\(b\\))(?<name>\xff\0)\\\\(c)");
        assert_eq!(out.as_ref(), b"(?:(?:a)\\(b\\))(?:\xff\0)\\\\(?:c)");
        assert_eq!(sites, MATCH | NAMED | PLAIN);
        assert_eq!(convert(b"()()").0.as_ref(), b"(?:)()");
        assert_eq!(convert(b"[(x)]").0.as_ref(), b"[(?:x)]");
    }

    #[test]
    fn preserves_lookarounds_and_special_prefixes() {
        let rule = b"(?<=a)(?<!b)(?=c)(?!d)(?:e)(?>f)(*FAIL)(?P<=z)(?<>a)(?''b)";
        let (out, sites) = convert(rule);
        assert!(matches!(out, Cow::Borrowed(_)));
        assert_eq!(sites, MATCH);
        assert_eq!(convert(b"(a)").1, PLAIN);
    }

    #[test]
    fn incomplete_names_do_not_hide_later_groups() {
        let mut rule = b"(?<".repeat(8192);
        let mut expected = rule.clone();
        rule.extend_from_slice(b"(?'y'x)(z)");
        expected.extend_from_slice(b"(?:x)(?:z)");
        assert_eq!(convert(&rule).0.as_ref(), expected);
        assert_eq!(convert(b"(?'x(?<a>y)(z)").0.as_ref(), b"(?'x(?:y)(?:z)");
    }
}
