use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb};
use crate::http_foundation::BuiltinSite;
use crate::registry::{copy, pending_exception};
use crate::values::{CheckedCall, pair};

mod compact;
mod direct;
mod integer;
mod scalar;
mod text;

unsafe extern "C" {
    fn symfony_zend_body_reader(payload: bool) -> bool;
}

// A helper called outside Request must not resolve a future method call.
// The decoder and the type diagnostic are distinct PHP call sites.
fn reader(payload: bool) -> bool {
    // SAFETY: Zend only inspects the active frame and its caller.
    unsafe { symfony_zend_body_reader(payload) }
}

fn resolve(site: BuiltinSite, payload: bool) -> bool {
    site.bound() || site.standard(reader(payload))
}

fn type_site(payload: bool) -> BuiltinSite {
    if payload {
        BuiltinSite::PayloadType
    } else {
        BuiltinSite::ArrayType
    }
}

fn json_site(payload: bool) -> BuiltinSite {
    if payload {
        BuiltinSite::Payload
    } else {
        BuiltinSite::Array
    }
}

fn test(
    calls: &ZendHashTable,
    predicate: impl FnOnce(&Zval) -> PhpResult<bool>,
) -> PhpResult<bool> {
    let value = copy(&cb(calls, "read", vec![])?);
    let result = predicate(&value)?;
    drop(value);
    pending_exception()?;
    Ok(result)
}

#[php_function]
pub fn symfony_rust_request_globals(calls: &ZendHashTable) -> PhpResult<Zval> {
    let method = copy(&cb(calls, "method", vec![])?);
    let parse = matches!(method.str(), Some("PUT" | "DELETE" | "PATCH" | "QUERY"));
    drop(method);
    pending_exception()?;
    if !parse {
        return cb(calls, "globals", vec![]);
    }
    let parsed = cb(calls, "parse", vec![])?;
    let (post, files) = pair(&parsed)?;
    cb(calls, "factory", vec![&post, &files])
}

#[php_function]
pub fn symfony_rust_request_content(as_resource: bool, calls: &ZendHashTable) -> PhpResult<Zval> {
    if as_resource {
        if test(calls, |value| {
            Ok(builtin("is_resource", vec![value])?.coerce_to_bool())
        })? {
            cb(calls, "rewind", vec![])?;
            pending_exception()?;
            return cb(calls, "read", vec![]);
        }
        if test(calls, |value| Ok(value.is_string()))? {
            let resource = builtin("fopen", vec![&"php://temp", &"r+"])?;
            cb(calls, "write", vec![&resource])?;
            pending_exception()?;
            builtin("rewind", vec![&resource])?;
            return Ok(resource);
        }
        cb(calls, "uncache", vec![])?;
        pending_exception()?;
        return builtin("fopen", vec![&"php://input", &"r"]);
    }
    if test(calls, |value| {
        Ok(builtin("is_resource", vec![value])?.coerce_to_bool())
    })? {
        cb(calls, "rewind", vec![])?;
        pending_exception()?;
        return cb(calls, "stream", vec![]);
    }
    if test(calls, |value| Ok(value.is_null()))? || test(calls, |value| Ok(value.is_false()))? {
        cb(calls, "cache", vec![])?;
        pending_exception()?;
    }
    cb(calls, "read", vec![])
}

#[php_function]
pub fn symfony_rust_request_payload(payload: bool, calls: &ZendHashTable) -> PhpResult<Zval> {
    if payload {
        let form = cb(calls, "form", vec![])?;
        let nonempty = form.call_method("count", vec![])?.coerce_to_bool();
        drop(form);
        pending_exception()?;
        if nonempty {
            return cb(calls, "clone", vec![]);
        }
    }
    if test(calls, |value| Ok(value.str() == Some("")))? {
        return cb(calls, "empty", vec![]);
    }
    // PHP retains the local and its assignment/catch scope through Stringable destruction.
    cb(calls, "decode", vec![&resolve(json_site(payload), payload)])?;
    pending_exception()?;
    let content = copy(&cb(calls, "value", vec![])?);
    if !content.is_array() {
        if !reader(payload) {
            return cb(calls, "invalid", vec![&content]);
        }
        let builtin = type_site(payload).standard(true);
        return cb(calls, "invalid", vec![&content, &builtin]);
    }
    if payload {
        cb(calls, "bag", vec![&content])
    } else {
        Ok(content)
    }
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_request_globals))
        .function(wrap_function!(symfony_rust_request_content))
        .function(wrap_function!(symfony_rust_request_payload))
}
