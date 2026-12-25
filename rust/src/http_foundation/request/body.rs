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

fn parses_body(method: &[u8]) -> bool {
    matches!(method, b"PUT" | b"DELETE" | b"PATCH" | b"QUERY")
}

fn needs_parser(method: &Zval) -> bool {
    method.zend_str().is_some_and(|s| parses_body(s.as_bytes()))
}

// Only a plain server map can be inspected without running an offset
// callback. A custom factory still runs through the scoped readers.
#[unsafe(no_mangle)]
extern "C" fn symfony_parse_globals(server: &ZendHashTable) -> i32 {
    match server.get("REQUEST_METHOD") {
        None => 0,
        Some(value) if value.is_indirect() => -1,
        Some(value) => i32::from(needs_parser(value.dereference())),
    }
}

fn read_globals(calls: &ZendHashTable, name: &str) -> PhpResult<Zval> {
    match calls.get(name) {
        Some(reader) => super::invoke_reader(reader),
        None => cb(calls, name, vec![]),
    }
}

#[php_function]
pub fn symfony_rust_request_globals(calls: &ZendHashTable) -> PhpResult<Zval> {
    if calls.len() == 1 && calls.get("globals").is_some() {
        return read_globals(calls, "globals");
    }
    let method = copy(&read_globals(calls, "method")?);
    let parse = needs_parser(&method);
    drop(method);
    pending_exception()?;
    if !parse {
        return read_globals(calls, "globals");
    }
    let parsed = read_globals(calls, "parse")?;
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

// PHP decodes the bodies that the direct reader leaves to it. It must keep the
// functions that an earlier native call of the same method resolved.
#[php_function]
pub fn symfony_rust_body_bound(payload: bool, diagnostic: bool) -> bool {
    let site = if diagnostic {
        type_site(payload)
    } else {
        json_site(payload)
    };
    resolve(site, payload)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_body_bound))
        .function(wrap_function!(symfony_rust_request_globals))
        .function(wrap_function!(symfony_rust_request_content))
        .function(wrap_function!(symfony_rust_request_payload))
}

#[cfg(test)]
mod tests {
    #[test]
    fn only_exact_body_methods_consume_the_input_stream() {
        for method in ["PUT", "DELETE", "PATCH", "QUERY"] {
            assert!(super::parses_body(method.as_bytes()));
            assert!(!super::parses_body(method.to_lowercase().as_bytes()));
            assert!(!super::parses_body(format!("{method}\0").as_bytes()));
        }
        for method in [b"".as_slice(), b"POST", b"GET", b"PATCH\xff", b" QUERY"] {
            assert!(!super::parses_body(method));
        }
    }
}
