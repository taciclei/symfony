use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb};
use super::bytes;
use crate::registry::{array, assign, copy, pending_exception};
use crate::values::CheckedCall;

fn weak(value: &Zval) -> PhpResult<Zval> {
    if value.dereference().is_string() {
        let value = bytes(value)?;
        let mut result = Zval::null();
        result.set_binary(value.strip_prefix(b"W/").unwrap_or(value).to_vec());
        return Ok(result);
    }
    if builtin("strncmp", vec![value, &"W/", &2_i64])?.long() == Some(0) {
        return builtin("substr", vec![value, &2_i64]);
    }
    Ok(copy(value))
}

#[php_function]
pub fn symfony_rust_http_response_not_modified(
    response: &Zval,
    request: &Zval,
    calls: &ZendHashTable,
) -> PhpResult<bool> {
    if !request
        .call_method("isMethodCacheable", vec![])?
        .coerce_to_bool()
    {
        return Ok(false);
    }
    let last_modified = copy(&cb(calls, "last", vec![])?);
    let modified_since = copy(&cb(calls, "since", vec![])?);
    let tags = copy(&request.call_method("getETags", vec![])?);
    let etag = if tags.coerce_to_bool() {
        copy(&response.call_method("getEtag", vec![])?)
    } else {
        Zval::null()
    };
    let mut matched = false;
    if !etag.is_null() {
        let etag = weak(&etag)?;
        let mut item = cb(calls, "item", vec![])?;
        if !item.is_reference() {
            return Err(PhpException::from("Expected an entity tag reference."));
        }
        for (_, value) in array(&tags)?.iter() {
            assign(&mut item, copy(value))?;
            let normalized = weak(&item)?;
            assign(&mut item, normalized)?;
            if item.dereference().is_string() {
                let value = bytes(&item)?;
                if value == bytes(&etag)? || value == b"*" {
                    matched = true;
                    break;
                }
            }
        }
    } else if modified_since.coerce_to_bool() && last_modified.coerce_to_bool() {
        matched = cb(calls, "date", vec![])?.coerce_to_bool();
    }
    if matched {
        response.call_method("setNotModified", vec![])?;
        pending_exception()?;
    }
    Ok(matched)
}

#[php_function]
pub fn symfony_rust_http_response_make_not_modified(response: &Zval, headers: &Zval) -> PhpResult {
    response.call_method("setStatusCode", vec![&304_i64])?;
    pending_exception()?;
    response.call_method("setContent", vec![&Zval::null()])?;
    pending_exception()?;
    for name in [
        "Allow",
        "Content-Encoding",
        "Content-Language",
        "Content-Length",
        "Content-MD5",
        "Content-Type",
        "Last-Modified",
    ] {
        headers
            .try_call(vec![])?
            .call_method("remove", vec![&name])?;
        pending_exception()?;
    }
    Ok(())
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_http_response_not_modified))
        .function(wrap_function!(symfony_rust_http_response_make_not_modified))
}
