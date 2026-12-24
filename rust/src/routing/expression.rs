//! Render Symfony route expressions from text and variable tokens.
pub(super) const TEXT: i64 = 1;
pub(super) const FIRST: i64 = 2;
pub(super) const VARIABLE: i64 = 4;
pub(super) const CLOSE: i64 = 8;

pub(super) enum Token<'a> {
    Text(&'a [u8]),
    Variable {
        separator: &'a [u8],
        rule: &'a [u8],
        name: &'a [u8],
    },
}

// RouteCompiler calls preg_quote() without a delimiter. NUL becomes an octal
// escape, while each other marked byte needs a single leading backslash.
const QUOTE: [bool; 256] = {
    let escaped = b"\0!#$()*+-.:<=>?[\\]^{|}";
    let mut table = [false; 256];
    let mut i = 0;
    while i < escaped.len() {
        table[escaped[i] as usize] = true;
        i += 1;
    }
    table
};

fn quote(raw: &[u8], out: &mut Vec<u8>) {
    if raw.len() >= 64 {
        // Leave space for escaped punctuation and the following token.
        out.reserve(raw.len() + raw.len() / 4 + 32);
    }
    let mut start = 0;
    for (i, &byte) in raw.iter().enumerate() {
        if !QUOTE[byte as usize] {
            continue;
        }
        if start != i {
            out.extend_from_slice(&raw[start..i]);
        }
        if byte == 0 {
            out.extend_from_slice(br"\000");
        } else {
            out.extend_from_slice(&[b'\\', byte]);
        }
        start = i + 1;
    }
    out.extend_from_slice(&raw[start..]);
}

pub(super) fn render<'a>(
    tokens: impl ExactSizeIterator<Item = Option<Token<'a>>>,
    first: usize,
    host: bool,
) -> Option<(Vec<u8>, i64)> {
    let count = tokens.len();
    let mut out = Vec::with_capacity(16 + count.min(256) * 16);
    let mut sites = 0;
    out.extend_from_slice(b"{^");
    for (index, token) in tokens.enumerate() {
        match token? {
            Token::Text(text) => {
                sites |= TEXT;
                quote(text, &mut out);
            }
            Token::Variable {
                separator,
                rule,
                name,
            } => {
                let leading = index == 0 && first == 0;
                let optional = index >= first && !leading;
                if optional {
                    out.extend_from_slice(b"(?:");
                }
                // Keep the closing parenthesis and modifiers in the
                // same allocation even when the rule is much longer
                // than a typical segment.
                out.reserve(separator.len() + name.len() + rule.len() + 14);
                quote(separator, &mut out);
                out.extend_from_slice(b"(?P<");
                out.extend_from_slice(name);
                out.push(b'>');
                out.extend_from_slice(rule);
                out.push(b')');
                if leading {
                    sites |= FIRST;
                    out.push(b'?');
                } else {
                    sites |= VARIABLE;
                    if optional && index + 1 == count {
                        sites |= CLOSE;
                        for _ in first.max(1)..count {
                            out.extend_from_slice(b")?");
                        }
                    }
                }
            }
        }
    }
    out.extend_from_slice(b"$}sD");
    if host {
        out.push(b'i');
    }
    Some((out, sites))
}

#[cfg(test)]
mod tests {
    use super::{CLOSE, FIRST, TEXT, Token, VARIABLE, render};

    fn segment(name: &[u8]) -> Option<Token<'_>> {
        Some(Token::Variable {
            separator: b"/",
            rule: br"\d+",
            name,
        })
    }

    #[test]
    fn text_escapes_only_preg_quote_bytes() {
        let tokens = [Some(Token::Text(b"/\0\xff!#$()*+-.:<=>?[\\]^{|}~@,;"))];
        let (pattern, sites) = render(tokens.into_iter(), usize::MAX, false).unwrap();
        assert_eq!(
            b"{^/\\000\xff\\!\\#\\$\\(\\)\\*\\+\\-\\.\\:\\<\\=\\>\\?\\[\\\\\\]\\^\\{\\|\\}~@,;$}sD"
                .as_slice(),
            pattern
        );
        assert_eq!(TEXT, sites);
    }

    #[test]
    fn first_optional_keeps_the_leading_separator() {
        let (pattern, sites) = render([segment(b"id")].into_iter(), 0, false).unwrap();
        assert_eq!(br"{^/(?P<id>\d+)?$}sD".as_slice(), pattern);
        assert_eq!(FIRST, sites);
        let tokens = [segment(b"year"), segment(b"month"), segment(b"day")];
        let (pattern, sites) = render(tokens.into_iter(), 0, false).unwrap();
        assert_eq!(
            br"{^/(?P<year>\d+)?(?:/(?P<month>\d+)(?:/(?P<day>\d+))?)?$}sD".as_slice(),
            pattern
        );
        assert_eq!(FIRST | VARIABLE | CLOSE, sites);
    }

    #[test]
    fn trailing_optionals_include_the_separators() {
        let tokens = [
            Some(Token::Text(b"/news")),
            segment(b"year"),
            segment(b"month"),
        ];
        let (pattern, sites) = render(tokens.into_iter(), 1, false).unwrap();
        assert_eq!(
            br"{^/news(?:/(?P<year>\d+)(?:/(?P<month>\d+))?)?$}sD".as_slice(),
            pattern
        );
        assert_eq!(TEXT | VARIABLE | CLOSE, sites);
    }

    #[test]
    fn host_rules_are_copied_verbatim() {
        let tokens = [
            Some(Token::Text(b"api")),
            Some(Token::Variable {
                separator: b".",
                rule: br"(?:en|fr)",
                name: b"lang",
            }),
        ];
        let (pattern, sites) = render(tokens.into_iter(), usize::MAX, true).unwrap();
        assert_eq!(br"{^api\.(?P<lang>(?:en|fr))$}sDi".as_slice(), pattern);
        assert_eq!(TEXT | VARIABLE, sites);
    }

    #[test]
    fn an_unknown_token_discards_the_partial_expression() {
        assert!(render([segment(b"id"), None].into_iter(), usize::MAX, false).is_none());
    }
}
