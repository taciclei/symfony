//! Request::getETags and Response::isNotModified share the same separators.

use ext_php_rs::boxed::ZBox;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use crate::values::{builtin_function, declared_field};

/// PHP splits even a quoted comma. Only whitespace adjacent to a comma
/// belongs to the separator. Outer whitespace stays part of the tag.
pub(in crate::http_foundation) fn entity_tags(raw: &[u8]) -> Option<impl Iterator<Item = &[u8]>> {
    if raw.len() > 512 || !raw.is_ascii() || raw.contains(&11) {
        return None;
    }
    let mut rest = raw;
    Some(std::iter::from_fn(move || {
        while !rest.is_empty() {
            let part = match memchr::memchr(b',', rest) {
                Some(i) => {
                    let item = rest[..i].trim_ascii_end();
                    rest = rest[i + 1..].trim_ascii_start();
                    item
                }
                None => std::mem::take(&mut rest),
            };
            if !part.is_empty() {
                return Some(part);
            }
        }
        None
    }))
}

#[php_function]
pub fn symfony_rust_etag_split_builtin() -> bool {
    builtin_function(r"symfony\component\httpfoundation\preg_split", "preg_split")
}

#[php_function]
pub fn symfony_rust_request_etags(request: &Zval) -> Option<ZBox<ZendHashTable>> {
    if !super::prepare::ordinary_pcre() {
        return None;
    }
    let bag = declared_field(
        request,
        r"Symfony\Component\HttpFoundation\Request",
        "headers",
    )?;
    let headers = declared_field(
        bag,
        r"Symfony\Component\HttpFoundation\HeaderBag",
        "headers",
    )?
    .array()?;
    let Some(value) = super::first_header(headers, "if-none-match")? else {
        return Some(ZendHashTable::new());
    };
    // A null first element still triggers the original PCRE diagnostic.
    let tags = entity_tags(value.zend_str()?.as_bytes())?;
    let mut result = ZendHashTable::new();
    for tag in tags {
        super::append_header_item(&mut result, tag);
    }
    Some(result)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_etag_split_builtin))
        .function(wrap_function!(symfony_rust_request_etags))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn separators_absorb_only_adjacent_whitespace() {
        for (raw, expected) in [
            ("", vec![]),
            (",, \t,\n", vec![]),
            (" ", vec![" "]),
            ("  a ,\tb , c  ", vec!["  a", "b", "c  "]),
            ("W/\"a,b\", *,,\0", vec!["W/\"a", "b\"", "*", "\0"]),
        ] {
            assert_eq!(
                entity_tags(raw.as_bytes()).unwrap().collect::<Vec<_>>(),
                expected.iter().map(|s| s.as_bytes()).collect::<Vec<_>>()
            );
        }
    }

    #[test]
    fn defer_unusual_pcre_inputs() {
        assert!(entity_tags(&[b'x'; 512]).is_some());
        assert!(entity_tags(&[b'x'; 513]).is_none());
        assert!(entity_tags(b"a,\x0bb").is_none());
        assert!(entity_tags(b"\xff").is_none());
    }
}
