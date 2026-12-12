use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use crate::registry::{array, copy, get, nonempty};
use crate::values::{CheckedCall, Property};

#[php_function]
pub fn symfony_rust_dispatch(
    properties: &ZendHashTable,
    optimized: &ZendHashTable,
    dispatcher: &Zval,
    event: &Zval,
    name: &Zval,
    optimize: &Zval,
    call: &Zval,
) -> PhpResult<Zval> {
    let listeners = if optimized.is_empty() {
        dispatcher.call_method("getListeners", vec![name])?
    } else {
        let cache = Property::at(optimized, 0)?;
        match get(cache.value(), name)? {
            Some(listeners) => listeners,
            None => {
                let registry = Property::at(properties, 0)?;
                if nonempty(registry.value(), name)? {
                    optimize.try_call(vec![name])?
                } else {
                    Zval::new_array()
                }
            }
        }
    };
    if !array(&listeners)?.is_empty() {
        call.try_call(vec![&listeners, name, event])?;
    }
    Ok(copy(event))
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_dispatch))
}
