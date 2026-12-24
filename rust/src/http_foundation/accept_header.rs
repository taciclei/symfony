mod policy;

use super::headers::{cb, text};
use crate::registry::{array, copy, insert, key_value, pending_exception, remove};
use crate::values::Property;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

fn bytes(value: &Zval) -> PhpResult<&[u8]> {
    value
        .dereference()
        .zend_str()
        .map(|value| value.as_bytes())
        .ok_or_else(|| PhpException::from("Expected an accept header string."))
}
fn binary(value: Vec<u8>) -> Zval {
    let mut result = Zval::null();
    result.set_binary(value);
    result
}

#[php_function]
pub fn symfony_rust_accept_header_init(
    items: &Zval,
    slots: &ZendHashTable,
    add: &Zval,
) -> PhpResult {
    let mut item = Property::at(slots, 0)?;
    for (_, value) in array(items)?.iter() {
        item.set(copy(value))?;
        add.try_call(vec![])?;
        pending_exception()?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_accept_header_parse(
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let mut items = Property::at(slots, 0)?;
    let mut parts = Property::at(slots, 1)?;
    let mut index = Property::at(slots, 2)?;
    let groups = cb(calls, "split", vec![])?;
    for (key, group) in array(&groups)?.iter() {
        parts.set(copy(group))?;
        index.set(key_value(key)?)?;
        for operation in ["shift", "create"] {
            cb(calls, operation, vec![])?;
            pending_exception()?;
        }
        let item = cb(calls, "index", vec![])?;
        crate::listener_array(items.value_mut())?.push(item)?;
    }
    cb(calls, "finish", vec![])
}

#[php_function]
pub fn symfony_rust_accept_header_add(calls: &ZendHashTable) -> PhpResult {
    cb(calls, "store", vec![])?;
    pending_exception()?;
    cb(calls, "dirty", vec![])?;
    pending_exception()
}

#[php_function]
pub fn symfony_rust_accept_header_filter(items: &Zval, predicate: &Zval) -> PhpResult<Zval> {
    let snapshot = copy(items);
    let mut result = Zval::new_array();
    for (name, item) in array(&snapshot)?.iter() {
        let selected = predicate.try_call(vec![&copy(item)])?.coerce_to_bool();
        pending_exception()?;
        if selected {
            insert(&mut result, &key_value(name)?, item.shallow_clone())?;
        }
    }
    Ok(result)
}

#[php_function]
pub fn symfony_rust_accept_header_get(calls: &ZendHashTable) -> PhpResult<Zval> {
    for operation in ["query", "canonical"] {
        cb(calls, operation, vec![])?;
        pending_exception()?;
    }
    let exact = cb(calls, "exact", vec![])?;
    if !exact.dereference().is_null() {
        return Ok(exact);
    }
    cb(calls, "filter", vec![])?;
    pending_exception()?;
    if !cb(calls, "has_candidates", vec![])?.coerce_to_bool() {
        return Ok(Zval::null());
    }
    cb(calls, "sort", vec![])?;
    pending_exception()?;
    cb(calls, "first", vec![])
}

#[php_function]
pub fn symfony_rust_accept_header_compare(calls: &ZendHashTable) -> PhpResult<i64> {
    for (_, call) in calls.iter() {
        let result = call.try_call(vec![])?;
        let result = result
            .dereference()
            .long()
            .ok_or_else(|| PhpException::from("Expected an accept header comparison."))?;
        if result != 0 {
            return Ok(result);
        }
    }
    Ok(0)
}

#[php_function]
pub fn symfony_rust_accept_header_sort(calls: &ZendHashTable) -> PhpResult {
    if !cb(calls, "sorted", vec![])?.coerce_to_bool() {
        cb(calls, "sort", vec![])?;
        pending_exception()?;
        cb(calls, "done", vec![])?;
        pending_exception()?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_accept_header_params(
    slots: &ZendHashTable,
    normalize: &Zval,
) -> PhpResult<Zval> {
    normalize.try_call(vec![])?;
    pending_exception()?;
    let mut attributes = Property::at(slots, 0)?;
    drop(remove(attributes.value_mut(), &text("q")?)?);
    pending_exception()?;
    Ok(copy(attributes.value()))
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    policy::register(module)
        .function(wrap_function!(symfony_rust_accept_header_init))
        .function(wrap_function!(symfony_rust_accept_header_parse))
        .function(wrap_function!(symfony_rust_accept_header_add))
        .function(wrap_function!(symfony_rust_accept_header_filter))
        .function(wrap_function!(symfony_rust_accept_header_get))
        .function(wrap_function!(symfony_rust_accept_header_compare))
        .function(wrap_function!(symfony_rust_accept_header_sort))
        .function(wrap_function!(symfony_rust_accept_header_params))
}
