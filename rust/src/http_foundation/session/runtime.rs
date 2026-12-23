use super::super::headers::cb;
use super::proxy::touch;
use crate::registry::{References, array, copy, pending_exception};
use crate::values::{declared_field, lookup_string};
use ext_php_rs::exception::{PhpException, PhpResult};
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

#[php_function]
pub fn symfony_rust_session_construct(slots: &ZendHashTable) -> PhpResult {
    // Own the callback table across reentrant PHP calls, independently of its reference.
    let owned = copy(
        slots
            .get_index(0)
            .ok_or_else(|| PhpException::from("Expected session callback reference."))?,
    );
    let calls = array(&owned)?;
    perform(
        calls,
        if test(calls, "empty_storage")? {
            "default_storage"
        } else {
            "provided_storage"
        },
    )?;
    perform(calls, "reporter")?;
    if test(calls, "empty_attributes")? {
        perform(calls, "default_attributes")?;
    }
    perform(calls, "attribute")?;
    perform(calls, "attribute_name")?;
    perform(calls, "register_attributes")?;
    if test(calls, "empty_flashes")? {
        perform(calls, "default_flashes")?;
    }
    perform(calls, "flash_name")?;
    perform(calls, "register_flashes")
}

#[php_function]
pub fn symfony_rust_session_empty(calls: &ZendHashTable) -> PhpResult<bool> {
    if test(calls, "started")? {
        touch(calls)?;
    }
    let data = cb(calls, "data", vec![])?;
    let mut entries = References::new(data)?;
    let mut current = Zval::null();
    let mut empty = true;
    while let Some((_, value)) = entries.next()? {
        current = value;
        pending_exception()?;
        if current.dereference().coerce_to_bool() {
            empty = false;
            break;
        }
    }
    drop(entries);
    drop(current);
    pending_exception()?;
    Ok(empty)
}

#[php_function]
pub fn symfony_rust_session_invalidate(calls: &ZendHashTable) -> PhpResult<Zval> {
    perform(calls, "clear")?;
    cb(calls, "migrate", vec![])
}

#[php_function]
pub fn symfony_rust_session_save(calls: &ZendHashTable) -> PhpResult {
    if test(calls, "attribute")? {
        perform(calls, "report")?;
    }
    perform(calls, "save")
}

#[php_function]
pub fn symfony_rust_session_set_id(id: &Zval, calls: &ZendHashTable) -> PhpResult {
    let current = cb(calls, "current", vec![])?;
    let same = current.dereference().is_identical(id.dereference());
    drop(current);
    pending_exception()?;
    if !same {
        perform(calls, "set")?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_session_metadata(calls: &ZendHashTable) -> PhpResult<Zval> {
    touch(calls)?;
    cb(calls, "metadata", vec![])
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_session_bag(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = copy(
        slots
            .get_index(0)
            .ok_or_else(|| PhpException::from("Expected session callback reference."))?,
    );
    let calls = array(&owned)?;
    perform(calls, "lookup")?;
    if test(calls, "wrapped")? {
        // Calling in PHP scope preserves private method errors. Passing the bag
        // as a separate argument would retain it in an exception trace.
        return cb(calls, "unwrap", vec![]);
    }
    // A namespace hook can replace the bag by reference before this read.
    if let Some(bag) = calls.get("current") {
        return Ok(copy(bag));
    }
    // Older adapters fetch the plain bag through a callback.
    cb(calls, "bag", vec![])
}

// Once storage has started, these two implementations use the same
// registry. No PHP calls or mutable borrows are needed for the lookup.
#[php_function]
#[php(sensitive(storage, session))]
pub fn symfony_rust_active_session_bag(
    name: &Zval,
    storage: &Zval,
    session: &Zval,
) -> Option<Zval> {
    const SESSION: &str = r"Symfony\Component\HttpFoundation\Session\Session";
    const NATIVE: &str = r"Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage";
    const MEMORY: &str =
        r"Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage";
    const PROXY: &str = r"Symfony\Component\HttpFoundation\Session\SessionBagProxy";

    let (class, started) = match declared_field(storage, NATIVE, "started") {
        Some(value) => (NATIVE, value),
        None => (MEMORY, declared_field(storage, MEMORY, "started")?),
    };
    if started.bool() != Some(true) || !name.is_string() {
        return None;
    }
    let bags = declared_field(storage, class, "bags")?.array()?;
    let proxy = lookup_string(bags, name)?;
    if !declared_field(proxy, PROXY, "usageReporter")?.is_null() {
        return None;
    }
    // A replacement proxy may have an independent counter. PHP may only
    // increment the session's own slot when both reference the same value.
    let counter = declared_field(proxy, PROXY, "usageIndex")?;
    let index = declared_field(session, SESSION, "usageIndex")?;
    if !std::ptr::eq(counter.dereference(), index.dereference())
        || index.dereference().long()? == i64::MAX
    {
        return None;
    }
    Some(copy(declared_field(proxy, PROXY, "bag")?))
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_session_construct))
        .function(wrap_function!(symfony_rust_session_empty))
        .function(wrap_function!(symfony_rust_session_invalidate))
        .function(wrap_function!(symfony_rust_session_save))
        .function(wrap_function!(symfony_rust_session_set_id))
        .function(wrap_function!(symfony_rust_session_metadata))
        .function(wrap_function!(symfony_rust_active_session_bag))
        .function(wrap_function!(symfony_rust_session_bag))
}
