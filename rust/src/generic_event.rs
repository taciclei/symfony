use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use crate::registry::{array, key};
use crate::values::{CheckedCall, Property, assign_key};

#[php_function]
pub fn symfony_rust_generic_get(
    event: &Zval,
    name: &Zval,
    arguments: &Zval,
    missing: &Zval,
) -> PhpResult<Zval> {
    if event.call_method("hasArgument", vec![name])?.bool() != Some(true) {
        return Ok(missing.try_call(vec![name])?);
    }
    let arguments = arguments.try_call(vec![])?;
    crate::subscriber::read(&arguments, crate::registry::copy(name), false)
}

#[php_function]
pub fn symfony_rust_generic_has(arguments: &ZendHashTable, name: &Zval) -> PhpResult<bool> {
    Ok(arguments.get(key(name)?).is_some())
}

#[php_function]
pub fn symfony_rust_generic_set(
    properties: &ZendHashTable,
    name: &Zval,
    value: &Zval,
) -> PhpResult {
    let mut arguments = Property::at(properties, 0)?;
    array(arguments.value())?;
    assign_key(arguments.value_mut(), name, value)
}

#[php_function]
pub fn symfony_rust_generic_unset(event: &Zval, name: &Zval, unset: &Zval) -> PhpResult {
    if event.call_method("hasArgument", vec![name])?.bool() == Some(true) {
        // Keep the original mixed key: PHP's method coercion must not change the subsequent unset operand.
        unset.try_call(vec![name])?;
    }
    Ok(())
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_generic_get))
        .function(wrap_function!(symfony_rust_generic_has))
        .function(wrap_function!(symfony_rust_generic_set))
        .function(wrap_function!(symfony_rust_generic_unset))
}
