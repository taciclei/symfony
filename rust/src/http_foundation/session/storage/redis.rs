use super::bags::each;
use super::factory::builtin;
use super::{calls, perform, test};
use crate::http_foundation::headers::cb;
use crate::registry::{array, copy, key_value, pending_exception};
use crate::values::Property;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

fn group(slots: &ZendHashTable, index: i64) -> PhpResult<Zval> {
    Ok(copy(Property::at(slots, index)?.value()))
}
fn bytes(value: &Zval) -> Option<&[u8]> {
    value.dereference().zend_str().map(|value| value.as_bytes())
}
fn ttl(calls: &ZendHashTable, value: &Property) -> PhpResult {
    perform(
        calls,
        if test(calls, "closure")? {
            "invoke_ttl"
        } else {
            "read_ttl"
        },
    )?;
    if value.value().dereference().is_null() {
        perform(calls, "default_ttl")?;
    }
    Ok(())
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_redis_handler_construct(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let modes = group(slots, 2)?;
    let modes = array(&modes)?;
    let options = Property::at(state, 1)?;
    let mut diff = Property::at(state, 2)?;
    let outer = builtin(modes, 0, "array_diff")?;
    let inner = builtin(modes, 1, "array_keys")?;
    if outer && inner {
        let mut result = ZendHashTable::new();
        for (index, (key, _)) in array(options.value().dereference())?.iter().enumerate() {
            let key = key_value(key)?;
            if !matches!(bytes(&key), Some(b"prefix" | b"ttl")) {
                result.insert(
                    i64::try_from(index)
                        .map_err(|_| PhpException::from("Too many Redis session options."))?,
                    key,
                )?;
            }
        }
        diff.set(result.into_zval(false)?)?;
    } else {
        perform(
            calls,
            match (outer, inner) {
                (true, false) => "difference_outer_global",
                (false, true) => "difference_inner_global",
                (false, false) => "difference",
                (true, true) => "difference_global",
            },
        )?;
    }
    if diff.value().dereference().coerce_to_bool() {
        return perform(calls, "invalid");
    }
    perform(calls, "prefix")?;
    perform(calls, "ttl")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_redis_handler_read(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let data = Property::at(state, 1)?;
    perform(calls, "read")?;
    if test(calls, "error")? {
        return Ok(false.into_zval(false)?);
    }
    if data.value().dereference().coerce_to_bool() {
        Ok(copy(data.value()))
    } else {
        Ok("".into_zval(false)?)
    }
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_redis_handler_write(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let value = Property::at(state, 2)?;
    let result = Property::at(state, 3)?;
    ttl(calls, &value)?;
    perform(calls, "write")?;
    Ok(result.value().dereference().coerce_to_bool() && !test(calls, "error")?)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_redis_handler_unlink(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let result = cb(calls, "unlink", vec![])?;
    let enabled = result.dereference().bool() != Some(false);
    drop(result);
    pending_exception()?;
    Ok(enabled)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_redis_handler_destroy(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if test(calls, "enabled")? {
        perform(calls, "attempt")?;
    }
    if !test(calls, "enabled")? {
        perform(calls, "delete")?;
    }
    Ok(true)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_redis_handler_timestamp(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let data = Property::at(state, 1)?;
    let value = Property::at(state, 2)?;
    let mut empty = bytes(data.value()) == Some(b"");
    if !empty && test(calls, "codec")? {
        let encoded = cb(calls, "encoded", vec![])?;
        empty = encoded
            .dereference()
            .is_identical(data.value().dereference());
        drop(encoded);
        pending_exception()?;
    }
    if empty {
        return cb(calls, "destroy", vec![]);
    }
    ttl(calls, &value)?;
    cb(calls, "expire", vec![])
}

fn scan(
    calls: &ZendHashTable,
    cursor: &Property,
    keys: &Property,
    operation: &str,
    delete: &str,
) -> PhpResult {
    loop {
        perform(calls, operation)?;
        if keys.value().dereference().coerce_to_bool() {
            perform(calls, delete)?;
        }
        if !cursor.value().dereference().coerce_to_bool() {
            return Ok(());
        }
    }
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_redis_handler_clear(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let mut cursor = Property::at(state, 0)?;
    let keys = Property::at(state, 1)?;
    let mut master = Property::at(state, 2)?;
    let mut host = Property::at(state, 3)?;
    let values = Property::at(state, 5)?;
    let mut kind = Property::at(state, 6)?;
    if test(calls, "predis")? {
        cursor.set(0_i64.into_zval(false)?)?;
        return scan(calls, &cursor, &keys, "predis_scan", "predis_delete");
    }
    if test(calls, "cluster")? {
        kind.set(1_i64.into_zval(false)?)?;
        perform(calls, "masters")?;
        return each(&values, calls, |value| {
            master.set(value)?;
            cursor.set(Zval::null())?;
            scan(calls, &cursor, &keys, "cluster_scan", "delete")
        });
    }
    if test(calls, "array")? {
        kind.set(2_i64.into_zval(false)?)?;
        perform(calls, "hosts")?;
        return each(&values, calls, |value| {
            host.set(value)?;
            perform(calls, "instance")?;
            cursor.set(Zval::null())?;
            scan(calls, &cursor, &keys, "array_scan", "array_delete")
        });
    }
    cursor.set(Zval::null())?;
    scan(calls, &cursor, &keys, "scan", "delete")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_redis_handler_shutdown(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if test(calls, "resettable")? {
        perform(calls, "reset")?;
    }
    Ok(())
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_redis_handler_construct))
        .function(wrap_function!(symfony_rust_redis_handler_read))
        .function(wrap_function!(symfony_rust_redis_handler_write))
        .function(wrap_function!(symfony_rust_redis_handler_unlink))
        .function(wrap_function!(symfony_rust_redis_handler_destroy))
        .function(wrap_function!(symfony_rust_redis_handler_timestamp))
        .function(wrap_function!(symfony_rust_redis_handler_clear))
        .function(wrap_function!(symfony_rust_redis_handler_shutdown))
}
