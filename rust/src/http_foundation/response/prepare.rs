use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb};
use super::{bytes, status};
use crate::registry::{array, assign, copy, pending_exception};
use crate::values::CheckedCall;

fn nullable_bytes(value: &Zval) -> PhpResult<&[u8]> {
    if value.dereference().is_null() {
        Ok(b"")
    } else {
        bytes(value)
    }
}

fn contains(value: &[u8], needle: &[u8]) -> bool {
    value
        .windows(needle.len())
        .any(|part| part.eq_ignore_ascii_case(needle))
}

fn content_type(headers: &Zval, request: &Zval, calls: &ZendHashTable) -> PhpResult {
    if !headers
        .call_method("has", vec![&"Content-Type"])?
        .coerce_to_bool()
    {
        let format = request.call_method("getRequestFormat", vec![&Zval::null()])?;
        if !format.dereference().is_null() {
            let mime = request.call_method("getMimeType", vec![&format])?;
            if mime.coerce_to_bool() {
                headers.call_method("set", vec![&"Content-Type", &mime])?;
                pending_exception()?;
            }
        }
    }
    let charset = cb(calls, "charset", vec![])?;
    let charset = if charset.coerce_to_bool() {
        bytes(&charset)?
    } else {
        b"utf-8"
    };
    let value = if !headers
        .call_method("has", vec![&"Content-Type"])?
        .coerce_to_bool()
    {
        Some(b"text/html".to_vec())
    } else if nullable_bytes(&headers.call_method("get", vec![&"Content-Type"])?)?
        .get(..5)
        .is_some_and(|part| part.eq_ignore_ascii_case(b"text/"))
        && !contains(
            nullable_bytes(&headers.call_method("get", vec![&"Content-Type"])?)?,
            b"charset",
        )
    {
        Some(nullable_bytes(&headers.call_method("get", vec![&"Content-Type"])?)?.to_vec())
    } else {
        None
    };
    if let Some(mut value) = value {
        value.extend_from_slice(b"; charset=");
        value.extend_from_slice(charset);
        let mut mime = Zval::null();
        mime.set_binary(value);
        headers.call_method("set", vec![&"Content-Type", &mime])?;
    }
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_response_prepare(
    response: &Zval,
    request: &Zval,
    calls: &ZendHashTable,
) -> PhpResult {
    let headers = copy(&cb(calls, "headers", vec![])?);
    if response
        .call_method("isInformational", vec![])?
        .coerce_to_bool()
        || response.call_method("isEmpty", vec![])?.coerce_to_bool()
    {
        response.call_method("setContent", vec![&Zval::null()])?;
        pending_exception()?;
        headers.call_method("remove", vec![&"Content-Type"])?;
        pending_exception()?;
        headers.call_method("remove", vec![&"Content-Length"])?;
        pending_exception()?;
        builtin("ini_set", vec![&"default_mimetype", &""])?;
    } else {
        content_type(&headers, request, calls)?;
        if headers
            .call_method("has", vec![&"Transfer-Encoding"])?
            .coerce_to_bool()
        {
            headers.call_method("remove", vec![&"Content-Length"])?;
            pending_exception()?;
        }
        if request
            .call_method("isMethod", vec![&"HEAD"])?
            .coerce_to_bool()
        {
            let length = copy(&headers.call_method("get", vec![&"Content-Length"])?);
            response.call_method("setContent", vec![&Zval::null()])?;
            pending_exception()?;
            if length.coerce_to_bool() {
                headers.call_method("set", vec![&"Content-Length", &length])?;
                pending_exception()?;
            }
        }
    }
    if cb(calls, "protocol", vec![])?.coerce_to_bool() {
        response.call_method("setProtocolVersion", vec![&"1.1"])?;
        pending_exception()?;
    }
    if cb(calls, "old_protocol", vec![])?.coerce_to_bool() {
        let cache = headers.call_method("get", vec![&"Cache-Control", &""])?;
        let no_cache = if cache.dereference().is_null() {
            builtin("str_contains", vec![&cache, &"no-cache"])?.coerce_to_bool()
        } else {
            bytes(&cache)?.windows(8).any(|part| part == b"no-cache")
        };
        if no_cache {
            headers.call_method("set", vec![&"pragma", &"no-cache"])?;
            pending_exception()?;
            headers.call_method("set", vec![&"expires", &-1_i64])?;
            pending_exception()?;
        }
    }
    cb(calls, "ie", vec![])?;
    pending_exception()?;
    if request.call_method("isSecure", vec![])?.coerce_to_bool() {
        let cookies = copy(&headers.call_method("getCookies", vec![])?);
        let mut cookie = cb(calls, "cookie", vec![])?;
        if !cookie.is_reference() {
            return Err(PhpException::from("Expected a response cookie reference."));
        }
        for (_, value) in array(&cookies)?.iter() {
            assign(&mut cookie, copy(value))?;
            cb(calls, "secure", vec![])?;
            pending_exception()?;
        }
        drop(cookies);
        pending_exception()?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_http_response_ie(request: &Zval, calls: &ZendHashTable) -> PhpResult {
    let disposition =
        cb(calls, "headers", vec![])?.call_method("get", vec![&"Content-Disposition"])?;
    if !contains(nullable_bytes(&disposition)?, b"attachment") {
        return Ok(());
    }
    let matches = cb(calls, "match", vec![])?;
    if !matches.is_null()
        && request.call_method("isSecure", vec![])?.coerce_to_bool()
        && status(&cb(calls, "version", vec![&matches])?)? < 9
    {
        cb(calls, "headers", vec![])?.call_method("remove", vec![&"Cache-Control"])?;
    }
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_response_safe(response: &Zval, safe: bool, headers: &Zval) -> PhpResult {
    if safe {
        headers
            .try_call(vec![])?
            .call_method("set", vec![&"Preference-Applied", &"safe"])?;
        pending_exception()?;
    } else if nullable_bytes(
        &headers
            .try_call(vec![])?
            .call_method("get", vec![&"Preference-Applied"])?,
    )? == b"safe"
    {
        headers
            .try_call(vec![])?
            .call_method("remove", vec![&"Preference-Applied"])?;
        pending_exception()?;
    }
    response.call_method("setVary", vec![&"Prefer", &false])?;
    pending_exception()
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_http_response_prepare))
        .function(wrap_function!(symfony_rust_http_response_ie))
        .function(wrap_function!(symfony_rust_http_response_safe))
}
