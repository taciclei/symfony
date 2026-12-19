use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb};
use crate::registry::{array, key_value};

// Both directives use the first header field. A missing or null value
// behaves like an empty string. Malformed fields require PHP's diagnostics.
fn first<'a>(headers: &'a ZendHashTable, key: &'static str) -> Option<&'a str> {
    match super::first_header(headers, key)? {
        Some(value) if !value.is_null() => value.str(),
        _ => Some(""),
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_no_cache(headers: &ZendHashTable, control: &ZendHashTable) -> i32 {
    if control.get("no-cache").is_some() {
        return 1;
    }
    first(headers, "pragma").map_or(-1, |value| i32::from(value == "no-cache"))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_prefer_safe(headers: &ZendHashTable) -> i32 {
    // AcceptHeader::has checks the exact key, including entries at q=0.
    let mut ranges = super::format::accept::Ranges::default();
    first(headers, "prefer")
        .and_then(|raw| ranges.parse(raw))
        .map_or(-1, |items| {
            i32::from(items.iter().any(|&(name, _)| name == "safe"))
        })
}

#[php_function]
pub fn symfony_rust_request_accept_values(parse: &Zval) -> PhpResult<Zval> {
    let values = parse.try_call(vec![])?;
    let mut result = Zval::new_array();
    for (key, _) in array(&values)?.iter() {
        let key = key_value(key)?;
        let key = if key.is_string() {
            key
        } else {
            builtin("strval", vec![&key])?
        };
        crate::listener_array(&mut result)?.push(key)?;
    }
    Ok(result)
}

#[php_function]
pub fn symfony_rust_request_safe_content(calls: &ZendHashTable) -> PhpResult<Zval> {
    if cb(calls, "isset", vec![])?.coerce_to_bool() {
        return cb(calls, "read", vec![]);
    }
    if !cb(calls, "secure", vec![])?.coerce_to_bool() {
        return cb(calls, "write", vec![&false]);
    }
    cb(calls, "write", vec![&cb(calls, "safe", vec![])?])
}

#[php_function]
pub fn symfony_rust_request_no_cache(calls: &ZendHashTable) -> PhpResult<bool> {
    Ok(cb(calls, "directive", vec![])?.coerce_to_bool()
        || cb(calls, "pragma", vec![])?.coerce_to_bool())
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_request_accept_values))
        .function(wrap_function!(symfony_rust_request_safe_content))
        .function(wrap_function!(symfony_rust_request_no_cache))
}
