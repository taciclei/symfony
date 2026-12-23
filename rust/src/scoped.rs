use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};
use ext_php_rs::zend::ClassEntry;

use crate::dispatcher_slots::DispatcherSlots;
use crate::registry::{array, contains, copy, insert, key_value};
use crate::values::{CheckedCall, call_arguments, empty, method_arguments};

#[php_function]
pub fn symfony_rust_immutable_call(
    dispatcher: &Zval,
    method: &str,
    arguments: &ZendHashTable,
) -> PhpResult<Zval> {
    match method {
        "dispatch" | "getListeners" | "getListenerPriority" | "hasListeners" => {
            method_arguments(dispatcher, method, arguments)
        }
        _ => Err(PhpException::new(
            "Unmodifiable event dispatchers must not be modified.".into(),
            0,
            ClassEntry::try_find("BadMethodCallException")
                .ok_or_else(|| PhpException::from("BadMethodCallException is unavailable."))?,
        )),
    }
}

#[php_function]
pub fn symfony_rust_scoped_call(
    properties: DispatcherSlots<'_>,
    dispatcher: &Zval,
    name: &Zval,
    method: &str,
    parent: &Zval,
    arguments: &ZendHashTable,
) -> PhpResult<Zval> {
    if name.dereference().is_null() && method == "getListeners" {
        let mut result = parent.try_call(vec![])?;
        let inherited = dispatcher.call_method("getListeners", vec![])?;
        for (key, value) in array(&inherited)?.iter() {
            let key = key_value(key)?;
            if !contains(properties.open(0)?.value(), &key)?
                && crate::registry::get(&result, &key)?.is_none()
            {
                insert(&mut result, &key, copy(value))?;
            }
        }
        return Ok(result);
    }
    if name.dereference().is_null() && method == "hasListeners" {
        if parent.try_call(vec![])?.bool() == Some(true) {
            return Ok(true.into_zval(false)?);
        }
        if empty(properties.open(0)?.value())? {
            return dispatcher.call_method("hasListeners", vec![]);
        }
        let inherited = dispatcher.call_method("getListeners", vec![])?;
        for (key, _) in array(&inherited)?.iter() {
            if !contains(properties.open(0)?.value(), &key_value(key)?)? {
                return Ok(true.into_zval(false)?);
            }
        }
        return Ok(false.into_zval(false)?);
    }
    if contains(properties.open(0)?.value(), name)? {
        call_arguments(parent, arguments)
    } else {
        method_arguments(dispatcher, method, arguments)
    }
}

#[php_function]
pub fn symfony_rust_scoped_merge(
    properties: DispatcherSlots<'_>,
    dispatcher: &Zval,
    name: &Zval,
    add: &Zval,
) -> PhpResult {
    {
        let mut merged = properties.open(0)?;
        if contains(merged.value(), name)? {
            return Ok(());
        }
        insert(merged.value_mut(), name, true.into_zval(false)?)?;
    }
    let listeners = dispatcher.call_method("getListeners", vec![name])?;
    let mut priority = i64::MAX;
    for (_, listener) in array(&listeners)?.iter() {
        let listener = copy(listener);
        priority = priority.min(
            dispatcher
                .call_method("getListenerPriority", vec![name, &listener])?
                .long()
                .unwrap_or(0),
        );
        add.try_call(vec![name, &listener, &priority])?;
    }
    Ok(())
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_immutable_call))
        .function(wrap_function!(symfony_rust_scoped_call))
        .function(wrap_function!(symfony_rust_scoped_merge))
}
