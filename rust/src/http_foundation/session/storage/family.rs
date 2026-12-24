use super::bags::{EntryPolicy, each, entry};
use super::{calls, perform, test};
use crate::http_foundation::headers::cb;
use crate::registry::{array, copy, pending_exception};
use crate::values::Property;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

fn state(slots: &ZendHashTable) -> PhpResult<Zval> {
    Ok(copy(Property::at(slots, 1)?.value()))
}

fn bytes(calls: &ZendHashTable, name: &str) -> PhpResult<Vec<u8>> {
    let value = cb(calls, name, vec![])?;
    let bytes = value
        .dereference()
        .zend_str()
        .ok_or_else(|| PhpException::from("Expected mock session path bytes."))?
        .as_bytes()
        .to_vec();
    drop(value);
    pending_exception()?;
    Ok(bytes)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mock_storage_start(file: bool, slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if test(calls, "started")? {
        return Ok(true);
    }
    if !test(calls, "id")? {
        perform(calls, "generate")?;
    }
    perform(calls, "load")?;
    if file {
        perform(calls, "started_write")?;
    }
    Ok(true)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mock_storage_regenerate(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if !test(calls, "started")? {
        perform(calls, "start")?;
    }
    perform(calls, "stamp")?;
    perform(calls, "generate")?;
    Ok(true)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mock_storage_id(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    perform(
        calls,
        if test(calls, "started")? {
            "error"
        } else {
            "assign"
        },
    )
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mock_storage_save(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if !test(calls, "started")? || test(calls, "closed")? {
        return perform(calls, "error");
    }
    perform(calls, "opened")?;
    perform(calls, "stopped")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mock_storage_bag(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if !test(calls, "present")? {
        return cb(calls, "error", vec![]);
    }
    if !test(calls, "started")? {
        perform(calls, "start")?;
    }
    cb(calls, "read", vec![])
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mock_storage_clear(reset: bool, slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = state(slots)?;
    let state = array(&state)?;
    let mut values = Property::at(state, 0)?;
    let mut bag = Property::at(state, 1)?;
    values.set(copy(&cb(calls, "bags", vec![])?))?;
    each(&values, calls, |value| {
        bag.set(value)?;
        perform(calls, "clear")
    })?;
    values.set(Zval::null())?;
    if reset {
        perform(calls, "reset")?;
    }
    perform(calls, "load")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mock_storage_load(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = state(slots)?;
    let state = array(&state)?;
    let mut values = Property::at(state, 0)?;
    let mut bag = Property::at(state, 1)?;
    let mut key = Property::at(state, 2)?;
    values.set(copy(&cb(calls, "bags", vec![])?))?;
    each(&values, calls, |value| {
        bag.set(value)?;
        key.set(copy(&cb(calls, "key", vec![])?))?;
        perform(calls, "initialize")
    })?;
    perform(calls, "started")?;
    perform(calls, "opened")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mock_file_construct(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if test(calls, "missing")? {
        perform(calls, "default")?;
    }
    if !test(calls, "directory")? && !test(calls, "mkdir")? && !test(calls, "directory")? {
        return perform(calls, "error");
    }
    perform(calls, "publish")?;
    perform(calls, "parent")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mock_file_regenerate(destroy: bool, slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if !test(calls, "started")? {
        perform(calls, "start")?;
    }
    if destroy {
        perform(calls, "destroy")?;
    }
    cb(calls, "parent", vec![])
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mock_file_id(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if !test(calls, "empty")? && !test(calls, "valid")? {
        perform(calls, "reset")?;
    }
    perform(calls, "parent")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mock_file_save(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if !test(calls, "started")? {
        return perform(calls, "error");
    }
    perform(calls, "snapshot")?;
    let state = state(slots)?;
    let state = array(&state)?;
    let mut values = Property::at(state, 0)?;
    let mut bag = Property::at(state, 1)?;
    let mut name = Property::at(state, 2)?;
    values.set(copy(&cb(calls, "bags", vec![])?))?;
    each(&values, calls, |value| {
        bag.set(value)?;
        name.set(copy(&cb(calls, "key", vec![])?))?;
        let empty = match entry(calls, name.value(), EntryPolicy::Nonempty)? {
            Some(nonempty) => !nonempty,
            None => test(calls, "empty")?,
        };
        if empty {
            perform(calls, "unset")?;
        }
        Ok(())
    })?;
    values.set(Zval::null())?;
    name.set(copy(&cb(calls, "metadata_key", vec![])?))?;
    let mut expected = Zval::new_array();
    crate::listener_array(&mut expected)?.push(copy(name.value()))?;
    let keys = cb(calls, "keys", vec![])?;
    let only_metadata = expected.is_identical(keys.dereference());
    drop(keys);
    pending_exception()?;
    if only_metadata {
        perform(calls, "unset")?;
    }
    perform(calls, "persist")?;
    perform(calls, "stopped")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mock_file_persist(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if !test(calls, "data")? {
        return perform(calls, "destroy");
    }
    perform(calls, "path")?;
    let state = state(slots)?;
    let state = array(&state)?;
    let path = Property::at(state, 4)?;
    let mut temporary = Property::at(state, 5)?;
    let mut output = path
        .value()
        .dereference()
        .zend_str()
        .ok_or_else(|| PhpException::from("Expected a mock session file path."))?
        .as_bytes()
        .to_vec();
    output.extend(bytes(calls, "suffix")?);
    let mut value = Zval::null();
    value.set_binary(output);
    temporary.set(value)?;
    perform(calls, "write")?;
    perform(calls, "rename")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mock_file_path(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let mut output = bytes(calls, "directory")?;
    output.push(b'/');
    output.extend(bytes(calls, "id")?);
    output.extend_from_slice(b".mocksess");
    let mut value = Zval::null();
    value.set_binary(output);
    Ok(value)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mock_file_read(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    perform(calls, "read")?;
    perform(
        calls,
        if test(calls, "data")? {
            "decode"
        } else {
            "empty"
        },
    )?;
    perform(calls, "load")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_bridge_storage_construct(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    perform(calls, "metadata")?;
    perform(calls, "handler")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_bridge_storage_start(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if !test(calls, "started")? {
        perform(calls, "load")?;
    }
    Ok(true)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_factory_storage_create(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    perform(calls, "construct")?;
    if test(calls, "secure")? {
        let request = cb(calls, "request", vec![])?;
        let present = !request.dereference().is_null();
        drop(request);
        pending_exception()?;
        if present && test(calls, "https")? {
            perform(calls, "options")?;
        }
    }
    cb(calls, "storage", vec![])
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_mock_storage_start))
        .function(wrap_function!(symfony_rust_mock_storage_regenerate))
        .function(wrap_function!(symfony_rust_mock_storage_id))
        .function(wrap_function!(symfony_rust_mock_storage_save))
        .function(wrap_function!(symfony_rust_mock_storage_bag))
        .function(wrap_function!(symfony_rust_mock_storage_clear))
        .function(wrap_function!(symfony_rust_mock_storage_load))
        .function(wrap_function!(symfony_rust_mock_file_construct))
        .function(wrap_function!(symfony_rust_mock_file_regenerate))
        .function(wrap_function!(symfony_rust_mock_file_id))
        .function(wrap_function!(symfony_rust_mock_file_save))
        .function(wrap_function!(symfony_rust_mock_file_persist))
        .function(wrap_function!(symfony_rust_mock_file_path))
        .function(wrap_function!(symfony_rust_mock_file_read))
        .function(wrap_function!(symfony_rust_bridge_storage_construct))
        .function(wrap_function!(symfony_rust_bridge_storage_start))
        .function(wrap_function!(symfony_rust_factory_storage_create))
}
