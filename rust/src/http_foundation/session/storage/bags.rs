use super::{calls, perform, test};
use crate::http_foundation::headers::cb;
use crate::registry::{array, copy, key, pending_exception};
use crate::values::Property;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

pub(super) enum EntryPolicy {
    Array,
    Nonempty,
}

pub(super) fn entry(
    calls: &ZendHashTable,
    name: &Zval,
    policy: EntryPolicy,
) -> PhpResult<Option<bool>> {
    let data = cb(calls, "data", vec![])?;
    let name = name.dereference();
    let result = if let Some(data) = data.dereference().array()
        && (name.is_string() || name.is_long())
    {
        Some(data.get(key(name)?).is_some_and(|value| match policy {
            EntryPolicy::Array => value.dereference().is_array(),
            EntryPolicy::Nonempty => value.dereference().coerce_to_bool(),
        }))
    } else {
        None
    };
    drop(data);
    pending_exception()?;
    Ok(result)
}

pub(super) fn each(
    values: &Property,
    calls: &ZendHashTable,
    mut visit: impl FnMut(Zval) -> PhpResult,
) -> PhpResult {
    let source = copy(values.value());
    if let Some(values) = source.array() {
        for (_, value) in values.iter() {
            visit(copy(value))?;
        }
    } else {
        let mut generator = cb(calls, "iterate", vec![])?;
        let cursor = crate::OwnedIterator(
            generator
                .traversable()
                .ok_or_else(|| PhpException::from("Missing session bag iterator."))?,
        );
        if !cursor.0.rewind() {
            return Err(PhpException::from(
                "Unable to rewind the session bag iterator.",
            ));
        }
        while cursor.0.valid() {
            visit(copy(
                cursor
                    .0
                    .get_current_data()
                    .ok_or_else(|| PhpException::from("Missing session bag."))?,
            ))?;
            if !cursor.0.move_forward() {
                return Err(PhpException::from(
                    "Unable to advance the session bag iterator.",
                ));
            }
        }
    }
    drop(source);
    pending_exception()
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_bag_storage_register(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if test(calls, "started")? {
        return perform(calls, "error");
    }
    perform(calls, "assign")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_bag_storage_bag(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if !test(calls, "present")? {
        return cb(calls, "error", vec![]);
    }
    if !test(calls, "started")? && test(calls, "active")? {
        perform(calls, "load")?;
    } else if !test(calls, "started")? {
        perform(calls, "start")?;
    }
    cb(calls, "read", vec![])
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_bag_storage_clear(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let mut values = Property::at(slots, 1)?;
    let mut bag = Property::at(slots, 2)?;
    values.set(copy(&cb(calls, "bags", vec![])?))?;
    each(&values, calls, |value| {
        bag.set(value)?;
        perform(calls, "clear")
    })?;
    values.set(Zval::null())?;
    perform(calls, "reset")?;
    perform(calls, "load")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_bag_storage_load(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let mut values = Property::at(slots, 1)?;
    let mut bag = Property::at(slots, 2)?;
    let mut name = Property::at(slots, 3)?;
    values.set(copy(&cb(calls, "bags", vec![])?))?;
    each(&values, calls, |value| {
        bag.set(value)?;
        name.set(copy(&cb(calls, "key", vec![])?))?;
        perform(
            calls,
            match entry(calls, name.value(), EntryPolicy::Array)? {
                Some(true) => "keep",
                Some(false) => "empty",
                None => "normalize",
            },
        )?;
        perform(calls, "initialize")
    })?;
    perform(calls, "started")?;
    perform(calls, "opened")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_bag_storage_save(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let mut values = Property::at(slots, 1)?;
    let mut bag = Property::at(slots, 2)?;
    let mut name = Property::at(slots, 3)?;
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
    if test(calls, "session")? {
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
    }
    perform(calls, "write")?;
    perform(calls, "closed")?;
    perform(calls, "stopped")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_bag_storage_restore(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if test(calls, "session")? {
        perform(calls, "restore")?;
    }
    Ok(())
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_bag_storage_register))
        .function(wrap_function!(symfony_rust_bag_storage_bag))
        .function(wrap_function!(symfony_rust_bag_storage_clear))
        .function(wrap_function!(symfony_rust_bag_storage_load))
        .function(wrap_function!(symfony_rust_bag_storage_save))
        .function(wrap_function!(symfony_rust_bag_storage_restore))
}
