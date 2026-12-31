use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::ffi::{IS_FALSE, IS_NULL, IS_STRING, IS_TRUE};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

use super::super::headers::{builtin, cb, text};
use super::super::internal::dispatch;
use crate::registry::{array, copy, pending_exception};

mod direct;

fn upper_string(value: &Zval) -> Option<Zval> {
    let bytes = value.zend_str()?.as_bytes();
    if !bytes.iter().any(u8::is_ascii_lowercase) {
        return Some(value.shallow_clone());
    }
    let mut result = Zval::null();
    let mut local = [0; 16];
    if let Some(short) = local.get_mut(..bytes.len()) {
        short.copy_from_slice(bytes);
        short.make_ascii_uppercase();
        result.set_zend_string(ZendStr::new(short, false));
    } else {
        result.set_binary(bytes.to_ascii_uppercase());
    }
    Some(result)
}

fn forbidden(bytes: &[u8]) -> bool {
    matches!(bytes, b"GET" | b"HEAD" | b"CONNECT" | b"TRACE")
}

fn listed(allowed: &ZendHashTable, method: &Zval) -> bool {
    allowed
        .iter()
        .any(|(_, value)| value.dereference().is_identical(method))
}

fn uppercase(value: &Zval) -> PhpResult<Zval> {
    if let Some(method) = upper_string(value.dereference()) {
        return Ok(method);
    }
    builtin("strtoupper", vec![value])
}

#[php_function]
pub fn symfony_rust_request_real_method(read: &Zval) -> PhpResult<Zval> {
    let result = uppercase(&read.try_call(vec![])?)?;
    pending_exception()?;
    Ok(result)
}

#[php_function]
pub fn symfony_rust_request_method(calls: &ZendHashTable) -> PhpResult<Zval> {
    if calls.get("uncached").is_none() && !copy(&cb(calls, "read", vec![])?).is_null() {
        return cb(calls, "read", vec![]);
    }
    let real = uppercase(&cb(calls, "real", vec![])?)?;
    pending_exception()?;
    cb(calls, "write", vec![&real])?;
    pending_exception()?;
    if !copy(&cb(calls, "read", vec![])?).is_identical(&text("POST")?) {
        return cb(calls, "read", vec![]);
    }
    let allowed = copy(&cb(calls, "allowed", vec![])?);
    if !allowed.is_null() && !allowed.coerce_to_bool() {
        return cb(calls, "read", vec![]);
    }
    drop(allowed);
    let mut method = copy(&cb(calls, "header", vec![])?);
    if !method.coerce_to_bool() && cb(calls, "enabled", vec![])?.coerce_to_bool() {
        method = copy(&cb(calls, "parameter", vec![])?);
    }
    if !method.is_string() {
        return cb(calls, "read", vec![]);
    }
    let method = uppercase(&method)?;
    if method.zend_str().is_some_and(|m| forbidden(m.as_bytes())) {
        return cb(calls, "read", vec![]);
    }
    let allowed = copy(&cb(calls, "allowed", vec![])?);
    if allowed.coerce_to_bool() && !listed(array(&allowed)?, &method) {
        return cb(calls, "read", vec![]);
    }
    if !method
        .zend_str()
        .is_some_and(|value| value.as_bytes().iter().all(u8::is_ascii_uppercase))
    {
        return cb(calls, "invalid", vec![]);
    }
    cb(calls, "write", vec![&method])
}

// array_intersect compares string representations. Null, integers and
// booleans cannot spell a forbidden method. An object or nested array
// anywhere in the list may still run PHP code, even after an earlier match.
fn disallowed(methods: &Zval) -> Zval {
    let mut result = Zval::null();
    if methods.is_null() {
        result.set_bool(false);
        return result;
    }
    let Some(items) = methods.array() else {
        return result;
    };
    let mut rejected = false;
    let complete = crate::values::visit(items, |entry| {
        let value = entry.value.dereference();
        if let Some(method) = value.zend_str() {
            rejected |= forbidden(method.as_bytes());
            true
        } else {
            value.is_null() || value.is_long() || value.bool().is_some()
        }
    });
    if complete {
        result.set_bool(rejected);
    }
    result
}

crate::frameless::frameless!(
    DISALLOWED,
    c"symfony_rust_http_disallowed",
    1 << IS_TRUE | 1 << IS_FALSE | 1 << IS_NULL,
    disallowed,
    methods: c"methods"
);

pub(in crate::http_foundation) fn register_direct(kind: u32) -> i32 {
    match DISALLOWED.register_for(kind) {
        0 => MATCHES.register_for(kind),
        failure => failure,
    }
}

#[php_function]
pub fn symfony_rust_request_allowed_methods(methods: &Zval, invalid: &Zval) -> PhpResult {
    let methods = if methods.dereference().is_null() {
        Zval::new_array()
    } else {
        copy(methods)
    };
    let forbidden = vec!["GET", "HEAD", "CONNECT", "TRACE"].into_zval(false)?;
    let rejected = builtin("array_intersect", vec![&methods, &forbidden])?.coerce_to_bool();
    pending_exception()?;
    if rejected {
        invalid.try_call(vec![])?;
    }
    Ok(())
}

fn matches(request: &Zval, kind: &Zval, expected: &Zval) -> PhpResult<Zval> {
    let mut result = Zval::null();
    let kind = kind.zend_str().map_or(&b""[..], ZendStr::as_bytes);
    let method = dispatch(request, "getmethod", [])?;
    result.set_bool(match classify(method.dereference(), kind, expected) {
        Some(result) => result,
        None => kind == b"exact" && method.is_identical(&uppercase(expected)?),
    });
    Ok(result)
}

crate::frameless::framed!(
    MATCHES,
    c"symfony_rust_request_method_matches",
    1 << IS_TRUE | 1 << IS_FALSE,
    matches,
    request: c"request",
    kind: c"kind",
    expected: c"expected";
    2: 1 << IS_STRING
);

pub(in crate::http_foundation) fn cacheable_method(method: &[u8]) -> bool {
    matches!(method, b"GET" | b"HEAD" | b"QUERY")
}

#[repr(u8)]
enum MethodCheck {
    Exact,
    Safe,
    Idempotent,
    Cacheable,
}

fn classify(method: &Zval, kind: &[u8], expected: &Zval) -> Option<bool> {
    let check = match kind {
        b"exact" => MethodCheck::Exact,
        b"safe" => MethodCheck::Safe,
        b"idempotent" => MethodCheck::Idempotent,
        b"cacheable" => MethodCheck::Cacheable,
        _ => return None,
    };
    check.matches(method, Some(expected))
}

impl MethodCheck {
    fn matches(self, method: &Zval, expected: Option<&Zval>) -> Option<bool> {
        let bytes = method.zend_str()?.as_bytes();
        Some(match self {
            Self::Exact => {
                let expected = expected?.zend_str()?.as_bytes();
                // The virtual getter may have returned a lowercase string.
                // Symfony folds only the argument, including around NUL bytes.
                bytes.len() == expected.len()
                    && bytes
                        .iter()
                        .zip(expected)
                        .all(|(&a, b)| a == b.to_ascii_uppercase())
            }
            Self::Safe => matches!(bytes, b"GET" | b"HEAD" | b"OPTIONS" | b"TRACE" | b"QUERY"),
            Self::Idempotent => matches!(
                bytes,
                b"HEAD" | b"GET" | b"PUT" | b"DELETE" | b"TRACE" | b"OPTIONS" | b"PURGE" | b"QUERY"
            ),
            Self::Cacheable => cacheable_method(bytes),
        })
    }
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_request_method))
        .function(wrap_function!(symfony_rust_request_real_method))
        .function(wrap_function!(symfony_rust_request_allowed_methods))
}

#[cfg(test)]
mod tests {
    use super::{cacheable_method, forbidden};

    #[test]
    fn override_and_cache_rules_are_independent() {
        for (method, blocked, cacheable) in [
            ("GET", true, true),
            ("HEAD", true, true),
            ("CONNECT", true, false),
            ("TRACE", true, false),
            ("QUERY", false, true),
            ("OPTIONS", false, false),
            ("PUT", false, false),
            ("POST", false, false),
        ] {
            assert_eq!(forbidden(method.as_bytes()), blocked, "{method}");
            assert_eq!(cacheable_method(method.as_bytes()), cacheable, "{method}");
        }
    }

    #[test]
    fn method_checks_use_the_entire_normalized_token() {
        for token in ["", "get", "GET\0", "\0HEAD", "QUERY ", "TRACE\n"] {
            assert!(!cacheable_method(token.as_bytes()), "{token:?}");
            assert!(!forbidden(token.as_bytes()), "{token:?}");
        }
    }
}
