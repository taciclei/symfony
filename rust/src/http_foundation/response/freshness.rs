use ext_php_rs::convert::{IntoZval, IntoZvalDyn};
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb};
use crate::registry::{array, assign, copy, pending_exception};
use crate::values::CheckedCall;

fn non_negative(value: Zval) -> PhpResult<Zval> {
    let negative = if let Some(integer) = value.dereference().long() {
        integer < 0
    } else {
        value
            .dereference()
            .double()
            .ok_or_else(|| PhpException::from("Expected a response time difference."))?
            < 0.0
    };
    Ok(if negative {
        0_i64.into_zval(false)?
    } else {
        value
    })
}

#[php_function]
pub fn symfony_rust_http_response_age(calls: &ZendHashTable) -> PhpResult<Zval> {
    let age = cb(calls, "age", vec![])?;
    if !age.dereference().is_null() {
        return builtin("intval", vec![&age]);
    }
    non_negative(cb(calls, "elapsed", vec![])?)
}

#[php_function]
pub fn symfony_rust_http_response_max_age(calls: &ZendHashTable) -> PhpResult<Zval> {
    for name in ["s-maxage", "max-age"] {
        if cb(calls, "headers", vec![])?
            .call_method("hasCacheControlDirective", vec![&name])?
            .coerce_to_bool()
        {
            return builtin(
                "intval",
                vec![
                    &cb(calls, "headers", vec![])?
                        .call_method("getCacheControlDirective", vec![&name])?,
                ],
            );
        }
    }
    if cb(calls, "expires", vec![])?.coerce_to_bool() {
        non_negative(cb(calls, "difference", vec![])?)
    } else {
        Ok(Zval::null())
    }
}

#[php_function]
pub fn symfony_rust_http_response_date(
    remove: bool,
    name: &Zval,
    calls: &ZendHashTable,
) -> PhpResult {
    if remove {
        cb(calls, "headers", vec![])?.call_method("remove", vec![name])?;
    } else {
        cb(calls, "write", vec![])?;
    }
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_response_vary(calls: &ZendHashTable) -> PhpResult<Zval> {
    let values = copy(&cb(calls, "values", vec![])?);
    if array(&values)?.is_empty() {
        return Ok(Zval::new_array());
    }
    let mut item = cb(calls, "item", vec![])?;
    if !item.is_reference() {
        return Err(PhpException::from("Expected a Vary item reference."));
    }
    let mut parts = vec![Zval::new_array()];
    for (_, value) in array(&values)?.iter() {
        assign(&mut item, copy(value))?;
        parts.push(builtin("preg_split", vec![&r"/[\s,]+/", &item])?);
    }
    let result = builtin(
        "array_merge",
        parts.iter().map(|part| part as &dyn IntoZvalDyn).collect(),
    )?;
    drop(parts);
    drop(values);
    pending_exception()?;
    Ok(result)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_http_response_age))
        .function(wrap_function!(symfony_rust_http_response_max_age))
        .function(wrap_function!(symfony_rust_http_response_date))
        .function(wrap_function!(symfony_rust_http_response_vary))
}
