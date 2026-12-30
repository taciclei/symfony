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

/// The bytes that a query or a fragment keeps.
const ALLOWED: [bool; 256] = {
    let mut table = [false; 256];
    let mut index = 0;
    while index < table.len() {
        let byte = index as u8;
        table[index] = byte.is_ascii_alphanumeric()
            || matches!(
                byte,
                b'-' | b'.' | b'_' | b'~' | b'/' | b'?' | b'@' | b':' | b'!' | b';' | b',' | b'*'
            );
        index += 1;
    }
    table
};

fn allowed(byte: u8) -> bool {
    ALLOWED[usize::from(byte)]
}

fn append_escape(output: &mut Vec<u8>, byte: u8) {
    const HEX: &[u8; 16] = b"0123456789ABCDEF";
    output.extend_from_slice(&[
        b'%',
        HEX[usize::from(byte >> 4)],
        HEX[usize::from(byte & 15)],
    ]);
}

// Distinguish the bytes that trigger rawurlencode() in PHP from those
// restored by the default path translation table.
const UNRESERVED: u8 = 0;
const LITERAL: u8 = 1;
const ESCAPE: u8 = 2;
const PATH: [u8; 256] = {
    let mut table = [ESCAPE; 256];
    let mut index = 0;
    while index < table.len() {
        table[index] = match index as u8 {
            b'a'..=b'z' | b'A'..=b'Z' | b'0'..=b'9' | b'-' | b'_' | b'.' | b'~' | b'/' => {
                UNRESERVED
            }
            b'@' | b':' | b';' | b',' | b'=' | b'+' | b'!' | b'*' | b'|' => LITERAL,
            _ => ESCAPE,
        };
        index += 1;
    }
    table
};

/// What a path contains, so that most of them need no other pass.
pub(super) mod traits {
    /// A byte that is not written as is.
    pub const ENCODED: u8 = 1;
    pub const PERCENT: u8 = 1 << 1;
    pub const DOT: u8 = 1 << 2;
    pub const SLASH: u8 = 1 << 3;
}

/// A byte that PHP encodes, then writes as is.
pub(super) fn literal(byte: u8) -> bool {
    PATH[usize::from(byte)] == LITERAL
}

pub(super) fn traits(text: &[u8]) -> u8 {
    const TRAITS: [u8; 256] = {
        let mut table = [0; 256];
        let mut index = 0;
        while index < table.len() {
            table[index] = match index as u8 {
                b'%' => traits::PERCENT | traits::ENCODED,
                b'.' => traits::DOT,
                b'/' => traits::SLASH,
                _ if PATH[index] == ESCAPE => traits::ENCODED,
                _ => 0,
            };
            index += 1;
        }
        table
    };
    text.iter()
        .fold(0, |all, byte| all | TRAITS[usize::from(*byte)])
}

/// `str_replace('%2F', '/', $text)`
pub(super) fn slashes(text: &[u8]) -> Cow<'_, [u8]> {
    if !text.contains(&b'%') {
        return Cow::Borrowed(text);
    }
    let mut output = Vec::with_capacity(text.len());
    let mut rest = text;
    while let Some((&byte, after)) = rest.split_first() {
        rest = if let Some(after) = rest.strip_prefix(b"%2F") {
            output.push(b'/');
            after
        } else {
            output.push(byte);
            after
        };
    }
    Cow::Owned(output)
}

/// This value with what precedes and follows it in its segments.
pub(super) fn segment(prefix: &[u8], value: &[u8], rest: &[u8]) -> Vec<u8> {
    let rest = slashes(rest);
    let next = rest.split(|&byte| byte == b'/').next().unwrap_or_default();
    [prefix, value, next].concat()
}

/// Browsers resolve "." and ".." segments, so the generator refuses a value
/// that adds one. REST is the path that already follows this value.
pub(super) fn adds_dots(prefix: &[u8], value: &[u8], rest: &[u8]) -> bool {
    segment(prefix, value, rest)
        .split(|&byte| byte == b'/')
        .any(|segment| matches!(segment, b"." | b".."))
}

/// Encode the "." and ".." segments of a path that is already encoded.
pub(super) fn segments(path: &[u8]) -> Vec<u8> {
    if !path.windows(2).any(|pair| pair == b"/.") {
        return path.to_vec();
    }
    path.split(|&byte| byte == b'/')
        .map(|segment| match segment {
            b"." => b"%2E".as_slice(),
            b".." => b"%2E%2E",
            _ => segment,
        })
        .collect::<Vec<_>>()
        .join(&b'/')
}

/// The same as path() for a path that can start without a slash.
pub(super) fn any_path(raw: Vec<u8>) -> Option<Vec<u8>> {
    if raw.starts_with(b"/") {
        return path(&raw, true, true).map(Cow::into_owned);
    }
    let segments = raw.windows(2).any(|pair| pair == b"/.");
    let mut encoded = path(&[b"/", raw.as_slice()].concat(), true, true)?.into_owned();
    encoded.remove(0);
    // Without this pair PHP does not look at the segments.
    Some(match raw.as_slice() {
        _ if segments => encoded,
        [b'.', b'.'] | [b'.', b'.', b'/', ..] => [b"..", &encoded[6..]].concat(),
        [b'.'] | [b'.', b'/', ..] => [b".", &encoded[3..]].concat(),
        _ => encoded,
    })
}

pub(super) fn path(raw: &[u8], escapes_bound: bool, dots_bound: bool) -> Option<Cow<'_, [u8]>> {
    if !raw.starts_with(b"/") {
        return None;
    }
    let mut output = Vec::new();
    let mut copied = 0;
    let mut index = 1;
    while index < raw.len() {
        let byte = raw[index];
        let class = PATH[usize::from(byte)];
        let width = if class != UNRESERVED {
            if !escapes_bound {
                return None;
            }
            if class == LITERAL || (byte == b'%' && raw[index..].starts_with(b"%2F")) {
                index += 1;
                continue;
            }
            1
        } else if byte == b'.' && raw[index - 1] == b'/' {
            if !dots_bound {
                return None;
            }
            let dots = if raw.get(index + 1) == Some(&b'.') {
                2
            } else {
                1
            };
            if !matches!(raw.get(index + dots), None | Some(b'/')) {
                index += 1;
                continue;
            }
            dots
        } else {
            index += 1;
            continue;
        };
        if copied == 0 {
            output.try_reserve_exact(raw.len().checked_mul(3)?).ok()?;
        }
        output.extend_from_slice(&raw[copied..index]);
        for _ in 0..width {
            append_escape(&mut output, byte);
        }
        index += width;
        copied = index;
    }
    if copied == 0 {
        return Some(Cow::Borrowed(raw));
    }
    output.extend_from_slice(&raw[copied..]);
    Some(Cow::Owned(output))
}

pub(super) fn fragment(raw: &[u8]) -> Option<Cow<'_, [u8]>> {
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
        append_escape(&mut output, byte);
        copied = index + 1;
    }
    if copied == 0 {
        return Some(Cow::Borrowed(raw));
    }
    output.extend_from_slice(&raw[copied..]);
    Some(Cow::Owned(output))
}

#[cfg(test)]
mod path_tests {
    use super::{Cow, adds_dots, any_path, path, slashes, traits};

    #[test]
    fn only_uppercase_slashes_are_decoded_once() {
        assert!(matches!(slashes(b"a/b"), Cow::Borrowed(_)));
        assert_eq!(slashes(b"%2F%2f%252F%%2F%2").as_ref(), b"/%2f%252F%/%2");
    }

    #[test]
    fn dots_can_come_from_three_parts() {
        for (prefix, value, rest, expected) in [
            ("/", "..", "", true),
            ("/", "..", "/a", true),
            ("/", "..", "%2Fa", true),
            ("/", "..", "a/..", false),
            ("/.", ".", "", true),
            ("/", ".", ".", true),
            ("/", "a/./b", "", true),
            ("/", "a.b", "/..", false),
            ("%2F", ".", "", false),
            ("", "", ".", true),
        ] {
            assert_eq!(
                adds_dots(prefix.as_bytes(), value.as_bytes(), rest.as_bytes()),
                expected,
                "{prefix} {value} {rest}"
            );
        }
    }

    #[test]
    fn a_path_can_start_without_a_slash() {
        for (raw, expected) in [
            ("/a b/.", "/a%20b/%2E"),
            ("a b", "a%20b"),
            (".", "."),
            ("..", ".."),
            ("../a", "../a"),
            ("./a/..", "%2E/a/%2E%2E"),
            (".a", ".a"),
            ("...", "..."),
        ] {
            assert_eq!(any_path(raw.into()).unwrap(), expected.as_bytes(), "{raw}");
        }
    }

    #[test]
    fn a_path_without_these_traits_is_written_as_is() {
        for byte in 0..=u8::MAX {
            let raw = [b'/', byte, b'a'];
            let unchanged = matches!(path(&raw, true, true), Some(Cow::Borrowed(_)));
            let found = traits(&raw);
            assert_eq!(found & traits::ENCODED == 0, unchanged, "{byte}");
            assert_ne!(found & traits::SLASH, 0);
            assert_eq!(found & traits::PERCENT != 0, byte == b'%');
            assert_eq!(found & traits::DOT != 0, byte == b'.');
        }
    }

    #[test]
    fn original_bytes_are_borrowed_for_ordinary_paths() {
        for raw in [
            b"/".as_slice(),
            b"/a~_.-9/b",
            b"/.hidden/a.../...",
            b"/a%2F+=@!:;,|*",
        ] {
            assert!(matches!(path(raw, true, true), Some(Cow::Borrowed(_))));
        }
    }

    #[test]
    fn path_encoding_respects_conditional_calls() {
        assert!(path(b"relative", true, true).is_none());
        assert!(path(b"/+a", false, true).is_none());
        assert!(path(b"/%2F", false, true).is_none());
        assert!(path(b"/.hidden", true, false).is_none());
        assert_eq!(path(b"/a/.", false, true).unwrap().as_ref(), b"/a/%2E");
        assert_eq!(path(b"/a?#", true, false).unwrap().as_ref(), b"/a%3F%23");
    }

    #[test]
    fn path_escapes_only_whole_dot_segments() {
        assert_eq!(
            path(b"/./../.../.a/a.//..//./..", true, true)
                .unwrap()
                .as_ref(),
            b"/%2E/%2E%2E/.../.a/a.//%2E%2E//%2E/%2E%2E"
        );
    }

    #[test]
    fn path_encoding_handles_non_utf8_and_preencoded_slashes() {
        assert_eq!(
            path(b"/%2F/%2f/%252F/\0\xff/?#=&+|", true, true)
                .unwrap()
                .as_ref(),
            b"/%2F/%252f/%25252F/%00%FF/%3F%23=%26+|"
        );
    }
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
