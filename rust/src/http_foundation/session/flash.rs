use super::super::headers::cb;
use crate::registry::{copy, key, pending_exception};
use crate::values::Property;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

fn perform(calls: &ZendHashTable, name: &str) -> PhpResult {
    cb(calls, name, vec![])?;
    pending_exception()
}

fn test(calls: &ZendHashTable, name: &str) -> PhpResult<bool> {
    let result = cb(calls, name, vec![])?.coerce_to_bool();
    pending_exception()?;
    Ok(result)
}

fn contains(name: &Zval, calls: &ZendHashTable) -> PhpResult<bool> {
    let values = cb(calls, "values", vec![])?;
    let present = match values.dereference().array() {
        Some(values) => values.get(key(name)?).is_some(),
        None => cb(calls, "invalid", vec![&values])?.coerce_to_bool(),
    };
    drop(values);
    pending_exception()?;
    Ok(present)
}

#[php_function]
pub fn symfony_rust_flash_initialize(calls: &ZendHashTable) -> PhpResult {
    let present = contains(&"new".into_zval(false)?, calls)?;
    perform(calls, if present { "promote" } else { "empty" })?;
    perform(calls, "reset")
}

#[php_function]
pub fn symfony_rust_flash_has(name: &Zval, calls: &ZendHashTable) -> PhpResult<bool> {
    Ok(contains(name, calls)? && test(calls, "read")?)
}

#[php_function]
pub fn symfony_rust_flash_peek(default: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    if test(calls, "has")? {
        return cb(calls, "read", vec![]);
    }
    Ok(copy(default))
}

#[php_function]
pub fn symfony_rust_flash_peek_all(calls: &ZendHashTable) -> PhpResult<Zval> {
    if contains(&"display".into_zval(false)?, calls)? {
        return cb(calls, "read", vec![]);
    }
    Ok(Zval::new_array())
}

#[php_function]
pub fn symfony_rust_flash_get(
    guarded: bool,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let result = Property::at(slots, 0)?;
    if test(calls, "has")? && (!guarded || test(calls, "isset")?) {
        perform(calls, "read")?;
        perform(calls, "remove")?;
    }
    Ok(copy(result.value()))
}

#[php_function]
pub fn symfony_rust_flash_all(slots: &ZendHashTable, calls: &ZendHashTable) -> PhpResult<Zval> {
    let result = Property::at(slots, 0)?;
    perform(calls, "read")?;
    perform(calls, "clear")?;
    Ok(copy(result.value()))
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_flash_initialize))
        .function(wrap_function!(symfony_rust_flash_has))
        .function(wrap_function!(symfony_rust_flash_peek))
        .function(wrap_function!(symfony_rust_flash_peek_all))
        .function(wrap_function!(symfony_rust_flash_get))
        .function(wrap_function!(symfony_rust_flash_all))
}
