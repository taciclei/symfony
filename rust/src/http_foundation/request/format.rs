use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb};
use crate::registry::{array, copy, get, pending_exception};
use crate::values::{CheckedCall, each};

pub(super) mod accept;
mod direct;

fn bytes(value: &Zval) -> PhpResult<&[u8]> {
    value
        .dereference()
        .zend_str()
        .map(|value| value.as_bytes())
        .ok_or_else(|| PhpException::from("Expected a media type string."))
}

fn binary(value: Vec<u8>) -> Zval {
    let mut result = Zval::null();
    result.set_binary(value);
    result
}

fn without_parameters(value: &[u8]) -> Option<&[u8]> {
    let end = value.iter().position(|byte| *byte == b';')?;
    let mut name = &value[..end];
    while name
        .first()
        .is_some_and(|byte| b" \t\n\r\0\x0b".contains(byte))
    {
        name = &name[1..];
    }
    while name
        .last()
        .is_some_and(|byte| b" \t\n\r\0\x0b".contains(byte))
    {
        name = &name[..name.len() - 1];
    }
    Some(name)
}

fn canonical(value: &Zval) -> PhpResult<Option<Zval>> {
    if !value.coerce_to_bool() {
        return Ok(None);
    }
    Ok(without_parameters(bytes(value)?).map(|name| binary(name.to_vec())))
}

fn subtype(value: &[u8]) -> Option<&[u8]> {
    let position = value.iter().position(|byte| *byte == b'/')?;
    let name = &value[position + 1..];
    let name = name.strip_prefix(b"x-").unwrap_or(name);
    (!name.contains(&b'+')).then_some(name)
}

fn suffix(value: &[u8]) -> Option<&[u8]> {
    value.strip_prefix(b"application/")?;
    let position = value.iter().rposition(|byte| *byte == b'+')?;
    Some(&value[position + 1..])
}

fn initialize(calls: &ZendHashTable) -> PhpResult {
    if cb(calls, "uninitialized", vec![])?.coerce_to_bool() {
        cb(calls, "initialize", vec![])?;
        pending_exception()?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_request_mime(all: bool, calls: &ZendHashTable) -> PhpResult<Zval> {
    initialize(calls)?;
    if all {
        return cb(calls, "all", vec![]);
    }
    if cb(calls, "isset", vec![])?.coerce_to_bool() {
        cb(calls, "first", vec![])
    } else {
        Ok(Zval::null())
    }
}

#[php_function]
pub fn symfony_rust_request_set_format(calls: &ZendHashTable) -> PhpResult {
    initialize(calls)?;
    cb(calls, "write", vec![])?;
    pending_exception()
}

fn contains(mime: &Zval, values: &Zval) -> PhpResult<bool> {
    if let Some(values) = values.array() {
        return Ok(values
            .iter()
            .any(|(_, value)| mime.dereference().is_identical(value.dereference())));
    }
    Ok(builtin("in_array", vec![mime, values, &true])?.coerce_to_bool())
}

#[php_function]
pub fn symfony_rust_request_format(
    mime: &Zval,
    fallback: bool,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let canonical = canonical(mime)?;
    initialize(calls)?;
    let mut exact = Zval::null();
    let mut matched = Zval::null();
    let formats = copy(&cb(calls, "formats", vec![])?);
    let iterate = calls
        .get("iterate")
        .ok_or_else(|| PhpException::from("Missing format iterator."))?;
    let mut row = Zval::null();
    each(&formats, iterate, |key, value| {
        row = value;
        pending_exception()?;
        if contains(mime, &row)? {
            exact = copy(&key);
        }
        if let Some(canonical) = &canonical
            && contains(canonical, &row)?
        {
            matched = key;
        }
        Ok(())
    })?;
    let selected = if exact.is_null() { matched } else { exact };
    if selected.coerce_to_bool() {
        return Ok(selected);
    }
    let canonical = canonical.unwrap_or_else(|| copy(mime));
    if !canonical.coerce_to_bool() {
        return Ok(Zval::null());
    }
    let suffix = cb(calls, "suffix", vec![&canonical])?;
    if !suffix.is_null() {
        return Ok(suffix);
    }
    if fallback && let Some(name) = subtype(bytes(&canonical)?) {
        return Ok(binary(name.to_vec()));
    }
    Ok(Zval::null())
}

#[php_function]
pub fn symfony_rust_request_suffix(mime: &Zval, suffixes: &Zval) -> PhpResult<Zval> {
    if !mime.coerce_to_bool() {
        return Ok(Zval::null());
    }
    let canonical = canonical(mime)?.unwrap_or_else(|| copy(mime));
    let canonical = bytes(&canonical)?;
    if let Some(name) = suffix(canonical) {
        return Ok(get(suffixes, &binary(name.to_vec()))?.unwrap_or_else(Zval::null));
    }
    Ok(Zval::null())
}

#[php_function]
pub fn symfony_rust_request_preferred_format(
    request: &Zval,
    default: &Zval,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    if !cb(calls, "isset", vec![])?.coerce_to_bool() {
        let format = copy(&request.call_method("getRequestFormat", vec![&Zval::null()])?);
        if !format.is_null() {
            cb(calls, "write", vec![&format])?;
        }
    }
    if cb(calls, "read", vec![])?.coerce_to_bool() {
        return cb(calls, "read", vec![]);
    }
    let types = copy(&request.call_method("getAcceptableContentTypes", vec![])?);
    let mut row = Zval::null();
    for (_, value) in array(&types)?.iter() {
        row = copy(value);
        pending_exception()?;
        let format = request.call_method("getFormat", vec![&row])?;
        if cb(calls, "write", vec![&format])?.coerce_to_bool() {
            return cb(calls, "read", vec![]);
        }
    }
    drop(row);
    pending_exception()?;
    Ok(copy(default))
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    accept::register(module)
        .function(wrap_function!(symfony_rust_request_mime))
        .function(wrap_function!(symfony_rust_request_set_format))
        .function(wrap_function!(symfony_rust_request_format))
        .function(wrap_function!(symfony_rust_request_suffix))
        .function(wrap_function!(symfony_rust_request_preferred_format))
}

#[cfg(test)]
mod tests {
    use super::{subtype, suffix, without_parameters};

    #[test]
    fn trim_php_whitespace_only_when_removing_parameters() {
        assert_eq!(without_parameters(b" text/json "), None);
        assert_eq!(
            without_parameters(b"\0\ttext/json \x0b\r\n; q=1; v=2"),
            Some(b"text/json".as_slice())
        );
        assert_eq!(without_parameters(b" ;"), Some(b"".as_slice()));
        assert_eq!(without_parameters(b"\x0cabc;"), Some(b"\x0cabc".as_slice()));
    }

    #[test]
    fn structured_types_use_the_last_application_suffix() {
        assert_eq!(suffix(b"application/ld+json"), Some(b"json".as_slice()));
        assert_eq!(suffix(b"application/a+b+xml"), Some(b"xml".as_slice()));
        assert_eq!(suffix(b"application/json"), None);
        assert_eq!(suffix(b"text/example+xml"), None);
        assert_eq!(subtype(b"application/ld+json"), None);
    }

    #[test]
    fn subtype_fallback_strips_a_single_lowercase_prefix() {
        assert_eq!(subtype(b"audio/x-x-raw"), Some(b"x-raw".as_slice()));
        assert_eq!(subtype(b"text/X-custom"), Some(b"X-custom".as_slice()));
        assert_eq!(subtype(b"plain"), None);
    }
}
