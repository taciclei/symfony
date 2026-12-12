use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb};
use crate::registry::{array, key_value};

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
