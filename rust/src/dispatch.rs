use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use crate::registry::{array, copy, get, nonempty};
use crate::values::{CheckedCall, Property, lookup_string};

#[unsafe(no_mangle)]
extern "C" fn symfony_event_snapshot<'a>(
    registry: &'a ZendHashTable,
    name: &Zval,
    cache: &'a ZendHashTable,
    empty: &'a Zval,
) -> Option<&'a Zval> {
    let Some(groups) = lookup_string(registry, name) else {
        return Some(empty);
    };
    if groups.array()?.is_empty() {
        return Some(empty);
    }
    lookup_string(cache, name).filter(|value| value.is_array())
}

// Only answer from the registry when there is no deferred removal to resolve.
#[repr(i32)]
enum Presence {
    Scoped = -1,
    Missing = 0,
    Present = 1,
}

#[unsafe(no_mangle)]
extern "C" fn symfony_event_present(
    registry: &ZendHashTable,
    name: &Zval,
    removed: &ZendHashTable,
) -> Presence {
    let Some(groups) = lookup_string(registry, name) else {
        return Presence::Missing;
    };
    match groups.array() {
        None => Presence::Scoped,
        Some(groups) if groups.is_empty() => Presence::Missing,
        Some(_) if removed.is_empty() || lookup_string(removed, name).is_none_or(Zval::is_null) => {
            Presence::Present
        }
        Some(_) => Presence::Scoped,
    }
}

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
