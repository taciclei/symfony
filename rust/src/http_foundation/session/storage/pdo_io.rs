use super::{calls, perform, test};
use crate::http_foundation::headers::{builtin, cb};
use crate::registry::{array, copy, pending_exception};
use crate::values::Property;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_io_ttl(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let value = cb(
        calls,
        if test(calls, "closure")? {
            "invoke"
        } else {
            "current"
        },
        vec![],
    )?;
    if value.dereference().is_null() {
        cb(calls, "ini", vec![])
    } else {
        Ok(value)
    }
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_io_retry(read: bool, slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let modes = copy(Property::at(slots, 1)?.value());
    let duplicate = if super::factory::builtin(array(&modes)?, 0, "str_starts_with")? {
        let code = cb(calls, "code", vec![])?;
        let duplicate = if let Some(value) = code.dereference().zend_str() {
            value.as_bytes().starts_with(b"23")
        } else if let Some(value) = code.dereference().long() {
            value.to_string().starts_with("23")
        } else {
            cb(calls, "prefix_global", vec![&code])?.coerce_to_bool()
        };
        drop(code);
        pending_exception()?;
        duplicate
    } else {
        test(calls, "prefix")?
    };
    if !duplicate {
        perform(calls, "throw")?;
    } else if read {
        perform(calls, "rollback")?;
        perform(calls, "begin")?;
    } else {
        perform(calls, "update")?;
    }
    Ok(read)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_io_write(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = copy(Property::at(slots, 1)?.value());
    let merge = Property::at(array(&state)?, 0)?;
    perform(calls, "merge")?;
    if !merge.value().dereference().is_null() {
        perform(calls, "merge_execute")?;
        return Ok(true);
    }
    perform(calls, "update")?;
    perform(calls, "update_execute")?;
    if !test(calls, "count")? {
        perform(calls, "insert")?;
    }
    Ok(true)
}

fn mode(calls: &ZendHashTable, expected: i64) -> PhpResult<bool> {
    let value = cb(calls, "mode", vec![])?;
    let result = value.dereference().long() == Some(expected);
    drop(value);
    pending_exception()?;
    Ok(result)
}

fn sqlite(calls: &ZendHashTable) -> PhpResult<bool> {
    let value = cb(calls, "driver", vec![])?;
    let result = value
        .dereference()
        .zend_str()
        .is_some_and(|value| value.as_bytes() == b"sqlite");
    drop(value);
    pending_exception()?;
    Ok(result)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_io_read(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = copy(Property::at(slots, 1)?.value());
    let state = array(&state)?;
    let insert = Property::at(state, 0)?;
    let rows = Property::at(state, 1)?;
    let expiry = Property::at(state, 2)?;
    if mode(calls, 1)? {
        perform(calls, "advisory")?;
    }
    for operation in ["sql", "prepare", "bind", "reset"] {
        perform(calls, operation)?;
    }
    loop {
        perform(calls, "execute")?;
        perform(calls, "fetch")?;
        if rows.value().dereference().coerce_to_bool() {
            perform(calls, "expiry")?;
            let clock = cb(calls, "time", vec![])?;
            let expired = match (
                expiry.value().dereference().long(),
                clock.dereference().long(),
            ) {
                (Some(expiry), Some(clock)) => expiry < clock,
                _ => cb(calls, "expired", vec![&clock])?.coerce_to_bool(),
            };
            drop(clock);
            pending_exception()?;
            if expired {
                perform(calls, "mark_expired")?;
                return Ok("".into_zval(false)?);
            }
            let value = cb(calls, "data", vec![])?;
            let resource = builtin("is_resource", vec![&value])?.coerce_to_bool();
            drop(value);
            pending_exception()?;
            return cb(calls, if resource { "stream" } else { "data" }, vec![]);
        }
        if !insert.value().dereference().is_null() {
            perform(calls, "rollback")?;
            return cb(calls, "missing", vec![]);
        }
        if !test(calls, "strict")? && mode(calls, 2)? && !sqlite(calls)? && test(calls, "insert")? {
            continue;
        }
        return Ok("".into_zval(false)?);
    }
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_pdo_io_ttl))
        .function(wrap_function!(symfony_rust_pdo_io_retry))
        .function(wrap_function!(symfony_rust_pdo_io_write))
        .function(wrap_function!(symfony_rust_pdo_io_read))
}
