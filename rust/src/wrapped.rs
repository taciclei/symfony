use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use crate::dispatcher_slots::DispatcherSlots;
use crate::registry::copy;
use crate::values::{CheckedCall, call_arguments};

fn priority(
    properties: &DispatcherSlots<'_>,
    dispatcher: &Zval,
    name: &Zval,
    listener: &Zval,
) -> PhpResult<Zval> {
    let mut priority = copy(properties.open(0)?.value());
    if priority.is_null() && !dispatcher.dereference().is_null() {
        priority = dispatcher.call_method("getListenerPriority", vec![name, listener])?;
        properties.open(0)?.set(copy(&priority))?;
    }
    Ok(priority)
}

#[php_function]
pub fn symfony_rust_wrapped_prepare(
    properties: DispatcherSlots<'_>,
    get_priority: &Zval,
) -> PhpResult {
    properties.open(0)?.set(true.into_zval(false)?)?;
    if properties.open(1)?.value().dereference().is_null() {
        let priority = get_priority.try_call(vec![])?;
        properties.open(1)?.set(priority)?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_wrapped_info(
    properties: DispatcherSlots<'_>,
    dispatcher: &Zval,
    listener: &Zval,
    metadata: &ZendHashTable,
) -> PhpResult<Zval> {
    let name = metadata
        .get("event")
        .ok_or_else(|| ext_php_rs::exception::PhpException::from("Missing event name."))?;
    let priority = priority(&properties, dispatcher, name, listener)?;
    let mut result = Zval::new_array();
    for field in ["event", "priority", "pretty", "stub", "callable"] {
        let value = if field == "priority" {
            copy(&priority)
        } else {
            metadata.get(field).map(copy).unwrap_or_else(Zval::null)
        };
        crate::listener_array(&mut result)?.insert(field, value)?;
    }
    Ok(result)
}

#[php_function]
pub fn symfony_rust_debug_call(
    listener: &Zval,
    arguments: &ZendHashTable,
    invalid: &Zval,
) -> PhpResult {
    let callable = listener.is_callable();
    crate::registry::pending_exception()?;
    if callable {
        call_arguments(listener, arguments)?;
    } else {
        // PHP supplies the exact engine error and callable visibility for an invalid listener.
        invalid.try_call(vec![])?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_wrapped_finish(
    properties: DispatcherSlots<'_>,
    event: &Zval,
    stoppable: bool,
) -> PhpResult {
    if stoppable && event.call_method("isPropagationStopped", vec![])?.bool() == Some(true) {
        properties.open(0)?.set(true.into_zval(false)?)?;
    }
    Ok(())
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_wrapped_prepare))
        .function(wrap_function!(symfony_rust_wrapped_info))
        .function(wrap_function!(symfony_rust_debug_call))
        .function(wrap_function!(symfony_rust_wrapped_finish))
}
