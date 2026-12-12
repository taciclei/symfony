use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb, text};
use crate::registry::{array, copy, pending_exception};
use crate::values::CheckedCall;

fn uppercase(value: &Zval) -> PhpResult<Zval> {
    if let Some(value) = value.dereference().zend_str() {
        let mut result = Zval::null();
        result.set_binary(value.as_bytes().to_ascii_uppercase());
        return Ok(result);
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
    if !copy(&cb(calls, "read", vec![])?).is_null() {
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
    if matches!(method.str(), Some("GET" | "HEAD" | "CONNECT" | "TRACE")) {
        return cb(calls, "read", vec![]);
    }
    let allowed = copy(&cb(calls, "allowed", vec![])?);
    if allowed.coerce_to_bool()
        && !array(&allowed)?
            .iter()
            .any(|(_, value)| value.dereference().is_identical(&method))
    {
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

#[php_function]
pub fn symfony_rust_request_method_matches(
    request: &Zval,
    kind: &str,
    expected: &Zval,
) -> PhpResult<bool> {
    let method = copy(&request.call_method("getMethod", vec![])?);
    if kind == "exact" {
        return Ok(method.is_identical(&uppercase(expected)?));
    }
    Ok(match kind {
        "safe" => matches!(
            method.str(),
            Some("GET" | "HEAD" | "OPTIONS" | "TRACE" | "QUERY")
        ),
        "idempotent" => matches!(
            method.str(),
            Some("HEAD" | "GET" | "PUT" | "DELETE" | "TRACE" | "OPTIONS" | "PURGE" | "QUERY")
        ),
        "cacheable" => matches!(method.str(), Some("GET" | "HEAD" | "QUERY")),
        _ => false,
    })
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_request_method))
        .function(wrap_function!(symfony_rust_request_real_method))
        .function(wrap_function!(symfony_rust_request_allowed_methods))
        .function(wrap_function!(symfony_rust_request_method_matches))
}
