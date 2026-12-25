//! Replacement of ESI and SSI tags in a response body.

use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendStr, Zval};
use memchr::{memchr, memmem};

const ESI: &[u8] = b"<esi:";
const SSI: &[u8] = b"<!--#include";

/// White space for PCRE in the "C" locale.
fn space(byte: u8) -> bool {
    matches!(byte, b' ' | b'\t'..=b'\r')
}

/// Returns what follows an `<esi:remove>` block or an `<esi:comment>` tag.
fn removed<'a>(name: &'a [u8], kept: &[u8]) -> Option<&'a [u8]> {
    const CLOSE: &[u8] = b"</esi:remove>";

    let after = if let Some(inner) = name.strip_prefix(b"remove>") {
        &inner[memmem::find(inner, CLOSE)? + CLOSE.len()..]
    } else {
        let inner = name.strip_prefix(b"comment")?;
        // The expression needs at least one byte before the end of the tag.
        let end = memchr(b'>', inner).filter(|end| *end > 0)?;
        if memmem::find(&inner[..end], ESI).is_some() {
            return None;
        }
        &inner[end + 1..]
    };
    // PHP removes these tags first, which can join the parts of another tag.
    let joined = (1..ESI.len()).any(|length| kept.ends_with(&ESI[..length]));
    (!joined).then_some(after)
}

/// Splits the text after a tag name into its attributes and what follows the tag.
fn tag<'a>(text: &'a [u8], ends: &[&[u8]]) -> Option<(&'a [u8], &'a [u8])> {
    let start = text.iter().position(|b| !space(*b)).filter(|n| *n > 0)?;
    let text = &text[start..];
    for (at, byte) in text.iter().enumerate() {
        if let Some(end) = ends.iter().find(|end| text[at..].starts_with(end)) {
            let inner = &text[..at];
            let length = inner.iter().rposition(|b| !space(*b)).map_or(0, |n| n + 1);
            return Some((&inner[..length], &text[at + end.len()..]));
        }
        // "." stops at a new line. Other locales can have more white space.
        if *byte == b'\n' || !byte.is_ascii() {
            return None;
        }
    }
    None
}

/// Reads the last value of each name, wherever `name="value"` appears.
fn values<'a, const N: usize>(mut text: &'a [u8], names: [&[u8]; N]) -> [Option<&'a [u8]>; N] {
    let mut found = [None; N];
    while !text.is_empty() {
        let hit = names.iter().enumerate().find_map(|(index, name)| {
            let value = text.strip_prefix(*name)?.strip_prefix(b"=\"")?;
            Some((index, value, memchr(b'"', value)?))
        });
        text = match hit {
            Some((index, value, end)) => {
                found[index] = Some(&value[..end]);
                &value[end + 1..]
            }
            None => &text[1..],
        };
    }
    found
}

/// Returns null when PHP must read the content: tags that are not complete,
/// or that need an exception.
fn replace(content: &[u8], boundary: &[u8], esi: bool) -> Option<Vec<u8>> {
    let mut body = Vec::with_capacity(content.len() + 4 * boundary.len());
    body.extend_from_slice(boundary);
    let mut rest = content;
    let open = if esi { ESI } else { SSI };
    while let Some(start) = memmem::find(rest, open) {
        let (before, name) = (&rest[..start], &rest[start + open.len()..]);
        body.extend_from_slice(before);
        if !esi {
            let (attributes, after) = tag(name, &[b"-->"])?;
            let [path] = values(attributes, [b"virtual"]);
            body.extend_from_slice(boundary);
            body.extend_from_slice(path?);
            body.extend_from_slice(b"\n\n\n");
            rest = after;
        } else if let Some(name) = name.strip_prefix(b"include") {
            let (attributes, after) = tag(name, &[b"/>", b"</esi:include>"])?;
            if memmem::find(attributes, ESI).is_some() {
                return None;
            }
            let [src, alt, onerror] = values(attributes, [b"src", b"alt", b"onerror"]);
            body.extend_from_slice(boundary);
            body.extend_from_slice(src?);
            body.push(b'\n');
            body.extend_from_slice(alt.unwrap_or_default());
            body.push(b'\n');
            if onerror == Some(b"continue") {
                body.push(b'1');
            }
            body.push(b'\n');
            rest = after;
        } else {
            rest = removed(name, before)?;
        }
    }
    body.extend_from_slice(rest);
    body.extend_from_slice(boundary);
    Some(body)
}

#[php_function]
pub fn symfony_rust_surrogate_body(content: &Zval, boundary: &Zval, esi: bool) -> Option<Zval> {
    let body = replace(
        content.zend_str()?.as_bytes(),
        boundary.zend_str()?.as_bytes(),
        esi,
    )?;
    let mut value = Zval::new();
    value.set_zend_string(ZendStr::new(body, false));
    Some(value)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_surrogate_body))
}

#[cfg(test)]
mod tests {
    use super::replace;

    fn esi(content: &str) -> Option<String> {
        replace(content.as_bytes(), b"|", true).map(|body| String::from_utf8(body).unwrap())
    }

    #[test]
    fn replaces_esi_tags() {
        assert_eq!(esi("text").unwrap(), "|text|");
        assert_eq!(
            esi(r#"a<esi:include src="/x" alt="/y" onerror="continue" />b"#).unwrap(),
            "|a|/x\n/y\n1\nb|"
        );
        assert_eq!(
            esi(r#"<esi:include src="/x"></esi:include>"#),
            Some("||/x\n\n\n|".into())
        );
        assert_eq!(
            esi("a<esi:remove>b\nc</esi:remove>d<esi:comment x />e").unwrap(),
            "|ade|"
        );
    }

    #[test]
    fn leaves_unusual_tags_to_php() {
        for content in [
            r#"<esi:include alt="/x" />"#,
            r#"<esi:include src="/x""#,
            "<esi:include src=\"/x\"\n />",
            r#"<esi:includes src="/x" />"#,
            "<esi:remove>a",
            "<esi:comment>",
            "<e<esi:remove></esi:remove>si:include src=\"/x\" />",
            "<esi:include src=\"/x\" <esi:comment x> />",
            "<esi:include src=\"/\u{e9}\" />",
        ] {
            assert_eq!(esi(content), None, "{content}");
        }
    }

    #[test]
    fn replaces_ssi_tags() {
        let body = replace(br#"a<!--#include virtual="/x" -->b"#, b"|", false).unwrap();
        assert_eq!(body, b"|a|/x\n\n\nb|");
        assert_eq!(replace(br#"<!--#include file="/x" -->"#, b"|", false), None);
    }
}
