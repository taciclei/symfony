//! `UrlValidator::PATTERN` for a short ASCII text.

/// A longer text can reach the limits of PCRE.
const LIMIT: usize = 1000;

#[derive(Debug, PartialEq)]
pub(super) enum Url<'a> {
    Invalid,
    /// The host, and whether `parse_url()` certainly finds it.
    Valid(&'a [u8], bool),
}

/// Whether PHP writes this protocol in its pattern as a plain text.
pub(super) fn is_plain(protocol: &[u8]) -> bool {
    !protocol.is_empty() && protocol.iter().all(u8::is_ascii_alphanumeric)
}

/// None leaves the text to PHP. The first function finds the accepted protocols.
pub(super) fn url<'a>(
    text: &'a [u8],
    relative: bool,
    accepts: impl FnOnce(&[u8]) -> bool,
) -> Option<Url<'a>> {
    if text.len() > LIMIT || !text.is_ascii() {
        return None;
    }
    let absolute = !(relative && text.starts_with(b"//"));
    let rest = if absolute {
        let colon = text.iter().position(|&byte| byte == b':');
        let Some((protocol, rest)) = colon.and_then(|colon| text.split_at_checked(colon)) else {
            return Some(Url::Invalid);
        };
        match rest.strip_prefix(b"://") {
            Some(rest) if accepts(protocol) => rest,
            _ => return Some(Url::Invalid),
        }
    } else {
        &text[2..]
    };
    let rest = without_user(rest);
    if rest.starts_with(b"[") {
        return None;
    }
    let (host, rest) = split(rest, |byte| is_symbol(byte) || b"-_.".contains(&byte));
    if !is_host(host) {
        return Some(Url::Invalid);
    }
    let (port, rest) = match rest.strip_prefix(b":") {
        Some(rest) => {
            let (port, rest) = split(rest, |byte| byte.is_ascii_digit());
            if port.is_empty() {
                return Some(Url::Invalid);
            }
            (port, rest)
        }
        None => (&rest[..0], rest),
    };
    if !is_end(rest) {
        return Some(Url::Invalid);
    }
    let found = if absolute {
        port.len() < 5
    } else {
        !text.contains(&b':')
    };
    Some(Url::Valid(host, found))
}

fn split(text: &[u8], accepts: impl Fn(u8) -> bool) -> (&[u8], &[u8]) {
    text.split_at(text.iter().take_while(|&&byte| accepts(byte)).count())
}

/// The ASCII characters of `\pL`, `\pN` and `\pS`.
fn is_symbol(byte: u8) -> bool {
    byte.is_ascii_alphanumeric() || b"$+<=>^`|~".contains(&byte)
}

/// The size of a run of accepted bytes and of percent-encoded ones.
fn encoded(text: &[u8], accepts: impl Fn(u8) -> bool) -> usize {
    let mut size = 0;
    loop {
        size += match text[size..] {
            [b'%', high, low, ..] if high.is_ascii_hexdigit() && low.is_ascii_hexdigit() => 3,
            [byte, ..] if accepts(byte) => 1,
            _ => return size,
        };
    }
}

fn without_user(text: &[u8]) -> &[u8] {
    let accepts = |byte: u8| byte.is_ascii_alphanumeric() || b"-._~!$&'()*+,;=".contains(&byte);
    let mut size = encoded(text, accepts);
    if size != 0 && text.get(size) == Some(&b':') {
        size += encoded(&text[size..], |byte| accepts(byte) || byte == b':');
    }
    match text.get(size) {
        Some(b'@') if size != 0 => &text[size + 1..],
        _ => text,
    }
}

fn is_host(host: &[u8]) -> bool {
    let host = host.strip_suffix(b".").unwrap_or(host);
    let Some(point) = host.iter().rposition(|&byte| byte == b'.') else {
        let accepts = |byte: &u8| byte.is_ascii_alphanumeric() || b"-_".contains(byte);
        return !host.is_empty() && host.iter().all(accepts);
    };
    let last = &host[point + 1..];
    let punycode = |last: &[u8]| {
        last.len() > 4
            && last[..4].eq_ignore_ascii_case(b"xn--")
            && last[4..]
                .iter()
                .all(|byte| byte.is_ascii_alphanumeric() || *byte == b'-')
    };
    host[..point]
        .split(|&byte| byte == b'.')
        .all(|label| !label.is_empty())
        && ((!last.is_empty() && last.iter().all(u8::is_ascii_alphanumeric)) || punycode(last))
}

/// The path, the query and the fragment.
fn is_end(mut text: &[u8]) -> bool {
    if text.starts_with(b"/") {
        let accepts = |byte| is_symbol(byte) || b"/-._!&'()*,;:@".contains(&byte);
        text = &text[encoded(text, accepts)..];
    }
    for (first, others) in [(b'?', b"/?[]".as_slice()), (b'#', b"/?#")] {
        if text.first() == Some(&first) {
            let accepts = |byte: u8| {
                byte.is_ascii_alphanumeric()
                    || b"-._~!$&'()*+,;=:@".contains(&byte)
                    || others.contains(&byte)
            };
            text = &text[1 + encoded(&text[1..], accepts)..];
        }
    }
    text.is_empty()
}

#[cfg(test)]
mod tests {
    use super::{Url, url};

    #[test]
    fn urls() {
        let host = |text: &'static str| match url(text.as_bytes(), true, |name| name == b"http")? {
            Url::Invalid => Some(""),
            Url::Valid(host, _) => std::str::from_utf8(host).ok(),
        };
        for (text, expected) in [
            ("http://a.b/c%20d?e[]=f#g", Some("a.b")),
            ("//u:p@localhost:80", Some("localhost")),
            ("http://a.xn--p1ai.", Some("a.xn--p1ai.")),
            ("http://a$.b", Some("a$.b")),
            ("http://a.b$", Some("")),
            ("http://a..b", Some("")),
            ("http://a.b:", Some("")),
            ("http://a.b?|", Some("")),
            ("http://a.b/%2", Some("")),
            ("http://@a.b", Some("")),
            ("http:/a.b", Some("")),
            ("ftp://a.b", Some("")),
            ("a.b", Some("")),
            ("", Some("")),
            ("http://[::1]", None),
            ("http://é.fr", None),
        ] {
            assert_eq!(host(text), expected, "{text:?}");
        }
    }
}
