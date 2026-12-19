use super::super::headers::cb;
use crate::registry::{array, copy, key, key_value, pending_exception};
use crate::values::Property;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

enum ReadMode {
    Shared,
    Isolated,
    Debug,
}

fn perform(calls: &ZendHashTable, name: &str) -> PhpResult {
    cb(calls, name, vec![])?;
    pending_exception()
}

fn test(calls: &ZendHashTable, name: &str) -> PhpResult<bool> {
    let result = cb(calls, name, vec![])?.coerce_to_bool();
    pending_exception()?;
    Ok(result)
}

fn mode(calls: &ZendHashTable) -> PhpResult<ReadMode> {
    Ok(if test(calls, "isolate")? {
        ReadMode::Isolated
    } else if test(calls, "debug")? {
        ReadMode::Debug
    } else {
        ReadMode::Shared
    })
}

fn compound(value: &Zval) -> bool {
    let value = value.dereference();
    value.is_array() || value.is_object()
}

fn contains(calls: &ZendHashTable, source: &str, name: &Zval) -> PhpResult<bool> {
    let values = cb(calls, source, vec![])?;
    let present = array(&values)?.get(key(name)?).is_some();
    drop(values);
    pending_exception()?;
    Ok(present)
}

fn each(
    values: &Zval,
    slots: &ZendHashTable,
    mut visit: impl FnMut(&Property, &Property) -> PhpResult,
) -> PhpResult {
    let mut name = Property::at(slots, 0)?;
    let mut value = Property::at(slots, 1)?;
    for (index, item) in array(values)?.iter() {
        value.set(copy(item))?;
        name.set(key_value(index)?)?;
        visit(&name, &value)?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_attribute_debug(isolate: bool, debug: bool) -> bool {
    debug && !isolate
}

#[php_function]
pub fn symfony_rust_attribute_get(
    name: &Zval,
    default: &Zval,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    if !contains(calls, "attributes", name)? {
        return Ok(copy(default));
    }
    match mode(calls)? {
        ReadMode::Isolated => return cb(calls, "isolated", vec![]),
        ReadMode::Debug if !contains(calls, "payloads", name)? => perform(calls, "remember")?,
        _ => {}
    }
    cb(calls, "read", vec![])
}

#[php_function]
pub fn symfony_rust_attribute_set(value: &Zval, calls: &ZendHashTable) -> PhpResult {
    if test(calls, "isolate")? && compound(value) {
        perform(calls, "clone")?;
        perform(calls, "remember")?;
        return Ok(());
    }
    perform(calls, "assign")?;
    perform(calls, "forget")?;
    if test(calls, "debug")? {
        perform(calls, "payload")?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_attribute_all(slots: &ZendHashTable, calls: &ZendHashTable) -> PhpResult<Zval> {
    match mode(calls)? {
        ReadMode::Isolated => {
            let mut output = Property::at(slots, 2)?;
            output.set(Zval::new_array())?;
            let values = cb(calls, "attributes", vec![])?;
            each(&values, slots, |_, _| perform(calls, "append"))?;
            drop(values);
            pending_exception()?;
            return Ok(copy(output.value()));
        }
        ReadMode::Debug => {
            let values = cb(calls, "attributes", vec![])?;
            each(&values, slots, |name, _| {
                if !contains(calls, "payloads", name.value())? {
                    perform(calls, "remember")?;
                }
                Ok(())
            })?;
            drop(values);
            pending_exception()?;
        }
        ReadMode::Shared => {}
    }
    cb(calls, "attributes", vec![])
}

#[php_function]
pub fn symfony_rust_attribute_replace(
    values: &Zval,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult {
    perform(calls, "clear")?;
    perform(calls, "reset")?;
    each(values, slots, |_, _| perform(calls, "set"))
}

#[php_function]
pub fn symfony_rust_attribute_remove(
    name: &Zval,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let result = Property::at(slots, 0)?;
    if contains(calls, "attributes", name)? {
        perform(
            calls,
            if contains(calls, "isolated", name)? {
                "cached"
            } else {
                "read"
            },
        )?;
        perform(calls, "remove")?;
    }
    Ok(copy(result.value()))
}

#[php_function]
pub fn symfony_rust_attribute_clear(
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let result = Property::at(slots, 0)?;
    perform(
        calls,
        if test(calls, "isolated")? {
            "merge"
        } else {
            "read"
        },
    )?;
    perform(calls, "clear")?;
    perform(calls, "reset")?;
    Ok(copy(result.value()))
}

#[php_function]
pub fn symfony_rust_attribute_report(slots: &ZendHashTable, calls: &ZendHashTable) -> PhpResult {
    let current = Property::at(slots, 2)?;
    let values = cb(calls, "payloads", vec![])?;
    each(&values, slots, |name, payload| {
        if payload.value().dereference().is_null() || !contains(calls, "attributes", name.value())?
        {
            return Ok(());
        }
        perform(calls, "current")?;
        if current
            .value()
            .dereference()
            .is_identical(payload.value().dereference())
        {
            return Ok(());
        }
        let left = cb(calls, "serialize_current", vec![])?;
        let right = cb(calls, "serialize_payload", vec![])?;
        let different = !left.dereference().is_identical(right.dereference());
        drop(left);
        pending_exception()?;
        drop(right);
        pending_exception()?;
        if different {
            perform(calls, "publish")?;
            perform(calls, "deprecate")?;
        }
        Ok(())
    })?;
    drop(values);
    pending_exception()
}

#[php_function]
pub fn symfony_rust_attribute_isolated(
    name: &Zval,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    if contains(calls, "isolated", name)? {
        return cb(calls, "cached", vec![]);
    }
    let value = Property::at(slots, 0)?;
    perform(calls, "read")?;
    if compound(value.value()) {
        perform(calls, "clone")?;
    }
    Ok(copy(value.value()))
}

#[php_function]
pub fn symfony_rust_attribute_clone(calls: &ZendHashTable) -> PhpResult<Zval> {
    perform(calls, "encode")?;
    cb(
        calls,
        if test(calls, "present")? {
            "value"
        } else {
            "decode"
        },
        vec![],
    )
}

#[php_function]
pub fn symfony_rust_attribute_payload(value: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    if !compound(value) || !test(calls, "encode")? || test(calls, "present")? {
        return Ok(Zval::null());
    }
    cb(calls, "payload", vec![])
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_attribute_debug))
        .function(wrap_function!(symfony_rust_attribute_get))
        .function(wrap_function!(symfony_rust_attribute_set))
        .function(wrap_function!(symfony_rust_attribute_all))
        .function(wrap_function!(symfony_rust_attribute_replace))
        .function(wrap_function!(symfony_rust_attribute_remove))
        .function(wrap_function!(symfony_rust_attribute_clear))
        .function(wrap_function!(symfony_rust_attribute_report))
        .function(wrap_function!(symfony_rust_attribute_isolated))
        .function(wrap_function!(symfony_rust_attribute_clone))
        .function(wrap_function!(symfony_rust_attribute_payload))
}
