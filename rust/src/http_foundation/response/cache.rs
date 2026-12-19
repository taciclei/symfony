use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::cb;
use super::{bytes, status};
use crate::registry::{array, copy, key_value, pending_exception};
use crate::values::CheckedCall;

fn option(options: &ZendHashTable, key: &str) -> Option<Zval> {
    options.get(key).map(copy).filter(|value| !value.is_null())
}

#[php_function]
pub fn symfony_rust_http_response_cache_test(
    response: &Zval,
    kind: &str,
    calls: &ZendHashTable,
) -> PhpResult<bool> {
    match kind {
        "fresh" => {
            let ttl = response.call_method("getTtl", vec![])?;
            Ok(!ttl.dereference().is_null() && status(&ttl)? > 0)
        }
        "validateable" => Ok(cb(calls, "headers", vec![])?
            .call_method("has", vec![&"Last-Modified"])?
            .coerce_to_bool()
            || cb(calls, "headers", vec![])?
                .call_method("has", vec![&"ETag"])?
                .coerce_to_bool()),
        "revalidate" => {
            for &name in super::policy::CacheFlag::MustRevalidate.names() {
                // A virtual check can replace the receiver of the next one.
                if cb(calls, "headers", vec![])?
                    .call_method("hasCacheControlDirective", vec![&name])?
                    .coerce_to_bool()
                {
                    return Ok(true);
                }
            }
            Ok(false)
        }
        "cacheable" => {
            if !super::policy::cacheable_status(status(&cb(calls, "status", vec![])?)?)
                || cb(calls, "headers", vec![])?
                    .call_method("hasCacheControlDirective", vec![&"no-store"])?
                    .coerce_to_bool()
                || cb(calls, "headers", vec![])?
                    .call_method("getCacheControlDirective", vec![&"private"])?
                    .coerce_to_bool()
            {
                return Ok(false);
            }
            Ok(response
                .call_method("isValidateable", vec![])?
                .coerce_to_bool()
                || response.call_method("isFresh", vec![])?.coerce_to_bool())
        }
        _ => Err(PhpException::from("Unknown response cache predicate.")),
    }
}

#[php_function]
pub fn symfony_rust_http_response_cache_change(
    response: &Zval,
    kind: &str,
    value: &Zval,
    headers: &Zval,
) -> PhpResult {
    match kind {
        "private" | "public" => {
            let (first, first_key, second, second_key) = if kind == "private" {
                (
                    "removeCacheControlDirective",
                    "public",
                    "addCacheControlDirective",
                    "private",
                )
            } else {
                (
                    "addCacheControlDirective",
                    "public",
                    "removeCacheControlDirective",
                    "private",
                )
            };
            headers
                .try_call(vec![])?
                .call_method(first, vec![&first_key])?;
            pending_exception()?;
            headers
                .try_call(vec![])?
                .call_method(second, vec![&second_key])?;
        }
        "immutable" => {
            headers.try_call(vec![])?.call_method(
                if value.coerce_to_bool() {
                    "addCacheControlDirective"
                } else {
                    "removeCacheControlDirective"
                },
                vec![&"immutable"],
            )?;
        }
        "shared" => {
            response.call_method("setPublic", vec![])?;
            pending_exception()?;
            headers
                .try_call(vec![])?
                .call_method("addCacheControlDirective", vec![&"s-maxage", value])?;
        }
        "expire" => {
            if response.call_method("isFresh", vec![])?.coerce_to_bool() {
                let target = headers.try_call(vec![])?;
                let maximum = response.call_method("getMaxAge", vec![])?;
                target.call_method("set", vec![&"Age", &maximum])?;
                drop(target);
                pending_exception()?;
                headers
                    .try_call(vec![])?
                    .call_method("remove", vec![&"Expires"])?;
            }
        }
        _ => return Err(PhpException::from("Unknown response cache mutation.")),
    }
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_response_cache_options(
    response: &Zval,
    options: &ZendHashTable,
    directives: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult {
    let mut invalid = Zval::new_array();
    for (key, _) in options.iter() {
        if directives.get(key.clone()).is_none() {
            crate::listener_array(&mut invalid)?.push(key_value(key)?)?;
        }
    }
    if !array(&invalid)?.is_empty() {
        cb(calls, "invalid", vec![&invalid])?;
        return pending_exception();
    }
    for (key, method) in [
        ("etag", "setEtag"),
        ("last_modified", "setLastModified"),
        ("max_age", "setMaxAge"),
        ("s_maxage", "setSharedMaxAge"),
        ("stale_while_revalidate", "setStaleWhileRevalidate"),
        ("stale_if_error", "setStaleIfError"),
    ] {
        if let Some(value) = option(options, key) {
            response.call_method(method, vec![&value])?;
            drop(value);
            pending_exception()?;
        }
    }
    for (key, has_value) in directives.iter() {
        if has_value.coerce_to_bool() {
            continue;
        }
        let key = key_value(key)?;
        let key = bytes(&key)?;
        let name = std::str::from_utf8(key)
            .map_err(|_| PhpException::from("Invalid response cache directive."))?;
        if let Some(enabled) = option(options, name).map(|value| value.coerce_to_bool()) {
            let mut name = Zval::null();
            name.set_binary(
                key.iter()
                    .map(|byte| if *byte == b'_' { b'-' } else { *byte })
                    .collect::<Vec<_>>(),
            );
            cb(calls, "headers", vec![])?.call_method(
                if enabled {
                    "addCacheControlDirective"
                } else {
                    "removeCacheControlDirective"
                },
                vec![&name],
            )?;
            pending_exception()?;
        }
    }
    for (key, yes, no) in [
        ("public", "setPublic", "setPrivate"),
        ("private", "setPrivate", "setPublic"),
    ] {
        if let Some(enabled) = option(options, key).map(|value| value.coerce_to_bool()) {
            response.call_method(if enabled { yes } else { no }, vec![])?;
            pending_exception()?;
        }
    }
    Ok(())
}

pub(super) fn etag_value(value: &[u8], weak: bool) -> Zval {
    let quote = !value.starts_with(b"\"");
    let mut result = Vec::new();
    if weak {
        result.extend_from_slice(b"W/");
    }
    if quote {
        result.push(b'"');
    }
    result.extend_from_slice(value);
    if quote {
        result.push(b'"');
    }
    let mut value = Zval::null();
    value.set_binary(result);
    value
}

#[php_function]
pub fn symfony_rust_http_response_etag(etag: &Zval, weak: bool, headers: &Zval) -> PhpResult {
    if etag.is_null() {
        headers
            .try_call(vec![])?
            .call_method("remove", vec![&"Etag"])?;
    } else {
        let value = etag_value(bytes(etag)?, weak);
        headers
            .try_call(vec![])?
            .call_method("set", vec![&"ETag", &value])?;
    }
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_response_ttl(response: &Zval) -> PhpResult<Zval> {
    let maximum = copy(&response.call_method("getMaxAge", vec![])?);
    if maximum.is_null() {
        return Ok(maximum);
    }
    let maximum = status(&maximum)?;
    let age = status(&response.call_method("getAge", vec![])?)?;
    Ok(match maximum.checked_sub(age) {
        Some(value) => value.max(0).into_zval(false)?,
        None => ((maximum as f64 - age as f64).max(0.0)).into_zval(false)?,
    })
}

#[php_function]
pub fn symfony_rust_http_response_set_ttl(
    response: &Zval,
    seconds: i64,
    client: bool,
) -> PhpResult {
    let age = status(&response.call_method("getAge", vec![])?)?;
    let value = match age.checked_add(seconds) {
        Some(value) => value.into_zval(false)?,
        None => (age as f64 + seconds as f64).into_zval(false)?,
    };
    response.call_method(
        if client {
            "setMaxAge"
        } else {
            "setSharedMaxAge"
        },
        vec![&value],
    )?;
    pending_exception()
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_http_response_cache_test))
        .function(wrap_function!(symfony_rust_http_response_cache_change))
        .function(wrap_function!(symfony_rust_http_response_cache_options))
        .function(wrap_function!(symfony_rust_http_response_etag))
        .function(wrap_function!(symfony_rust_http_response_ttl))
        .function(wrap_function!(symfony_rust_http_response_set_ttl))
}
