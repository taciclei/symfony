use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb, owned_reference, text};
use crate::registry::{array, copy, key_value, pending_exception};

#[php_function]
pub fn symfony_rust_request_normalize_query(qs: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    if qs.dereference().is_null() || qs.dereference().str() == Some("") {
        return text("");
    }
    let parsed = owned_reference(copy(&cb(calls, "parse", vec![qs])?))?;
    builtin("ksort", vec![&parsed])?;
    cb(calls, "build", vec![&parsed])
}

fn server_key(key: Zval) -> PhpResult<Zval> {
    let key = builtin("strval", vec![&key])?;
    let bytes = key
        .zend_str()
        .ok_or_else(|| PhpException::from("Expected a server header name."))?;
    let mut name: Vec<_> = bytes
        .as_bytes()
        .iter()
        .map(|byte| {
            if *byte == b'-' {
                b'_'
            } else {
                byte.to_ascii_uppercase()
            }
        })
        .collect();
    if ![
        b"CONTENT_TYPE".as_slice(),
        b"CONTENT_LENGTH",
        b"CONTENT_MD5",
    ]
    .contains(&name.as_slice())
    {
        name.splice(0..0, b"HTTP_".iter().copied());
    }
    let mut result = Zval::null();
    result.set_binary(name);
    Ok(result)
}

#[php_function]
pub fn symfony_rust_request_publish(calls: &ZendHashTable) -> PhpResult {
    for name in ["query_string", "get", "post", "server", "cookie"] {
        cb(calls, name, vec![])?;
        pending_exception()?;
    }
    let headers = copy(&cb(calls, "headers", vec![])?);
    for (key, value) in array(&headers)?.iter() {
        cb(calls, "row", vec![value])?;
        pending_exception()?;
        let name = server_key(key_value(key)?)?;
        let joined = cb(calls, "join", vec![])?;
        cb(calls, "header", vec![&name, &joined])?;
        pending_exception()?;
    }
    drop(headers);
    cb(calls, "finish_headers", vec![])?;
    pending_exception()?;
    cb(calls, "snapshot", vec![])?;
    pending_exception()?;
    let mut order = builtin("ini_get", vec![&"request_order"])?;
    if !order.coerce_to_bool() {
        order = builtin("ini_get", vec![&"variables_order"])?;
    }
    let order = builtin("strval", vec![&order])?;
    let mut order: Vec<_> = order
        .zend_str()
        .ok_or_else(|| PhpException::from("Expected a request order string."))?
        .as_bytes()
        .iter()
        .map(u8::to_ascii_lowercase)
        .filter(|byte| b"cgp".contains(byte))
        .collect();
    if order.is_empty() {
        order.extend_from_slice(b"gp");
    }
    cb(calls, "start", vec![])?;
    pending_exception()?;
    for byte in order {
        let key = match byte {
            b'g' => "g",
            b'p' => "p",
            _ => "c",
        };
        cb(calls, "append", vec![&key])?;
        pending_exception()?;
    }
    cb(calls, "merge", vec![])?;
    pending_exception()
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_request_normalize_query))
        .function(wrap_function!(symfony_rust_request_publish))
}
