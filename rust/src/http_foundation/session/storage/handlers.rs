use super::{calls, perform, test};
use crate::http_foundation::headers::cb;
use crate::registry::{array, pending_exception};
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

fn bytes_are(calls: &ZendHashTable, name: &str, expected: &[u8]) -> PhpResult<bool> {
    let value = cb(calls, name, vec![])?;
    let matches = value
        .dereference()
        .zend_str()
        .is_some_and(|value| value.as_bytes() == expected);
    drop(value);
    pending_exception()?;
    Ok(matches)
}

fn same(calls: &ZendHashTable, left: &str, right: &str) -> PhpResult<bool> {
    let left = cb(calls, left, vec![])?;
    let right = cb(calls, right, vec![])?;
    let matches = left.is_identical(&right);
    drop(left);
    drop(right);
    pending_exception()?;
    Ok(matches)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_core_handler_open(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    perform(calls, "name")?;
    if !test(calls, "headers")? && !test(calls, "limiter")? && !bytes_are(calls, "limiter", b"0")? {
        perform(calls, "header")?;
    }
    Ok(true)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_core_handler_id(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let id = cb(calls, "create", vec![])?;
    if id.coerce_to_bool() {
        return Ok(id);
    }
    drop(id);
    pending_exception()?;
    cb(calls, "error", vec![])
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_core_handler_validate(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    perform(calls, "prefetch")?;
    perform(calls, "publish")?;
    Ok(!bytes_are(calls, "data", b"")?)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_core_handler_read(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    perform(calls, "mark")?;
    if test(calls, "prefetched")? {
        perform(calls, "take")?;
        if same(calls, "prefetch_id", "id")? || bytes_are(calls, "prefetch_data", b"")? {
            if test(calls, "prefetch_error")? {
                return cb(calls, "throw", vec![]);
            }
            perform(
                calls,
                if bytes_are(calls, "prefetch_data", b"")? {
                    "new"
                } else {
                    "existing"
                },
            )?;
            return cb(calls, "prefetch_data", vec![]);
        }
    }
    perform(calls, "read")?;
    perform(
        calls,
        if bytes_are(calls, "data", b"")? {
            "new"
        } else {
            "existing"
        },
    )?;
    cb(calls, "data", vec![])
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_core_handler_write(update: bool, slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let cached = cb(calls, "cached", vec![])?;
    let missing = cached.dereference().is_null();
    drop(cached);
    pending_exception()?;
    if missing {
        perform(
            calls,
            if test(calls, "igbinary")? {
                "encode"
            } else {
                "empty"
            },
        )?;
    }
    if bytes_are(calls, "data", b"")? || same(calls, "encoded", "data")? {
        return cb(calls, "destroy", vec![]);
    }
    if update {
        return Ok(true.into_zval(false)?);
    }
    perform(calls, "existing")?;
    cb(calls, "write", vec![])
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_core_handler_destroy(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if same(calls, "read_id", "id")? && !test(calls, "headers")? && test(calls, "cookies")? {
        if !test(calls, "named")? {
            perform(calls, "name_error")?;
        }
        perform(calls, "pop")?;
        let cookie = cb(calls, "cookie", vec![])?;
        let missing = cookie.dereference().is_null();
        drop(cookie);
        pending_exception()?;
        if missing || test(calls, "client")? {
            perform(calls, "invalidate")?;
        }
    }
    Ok(same(calls, "new_id", "id")? || test(calls, "destroy")?)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_core_handler_strict_construct(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if test(calls, "updater")? {
        perform(calls, "error")?;
    }
    Ok(())
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_core_handler_strict_destroy(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    perform(calls, "mark")?;
    perform(calls, "parent")?;
    cb(
        calls,
        if test(calls, "pending")? {
            "destroy"
        } else {
            "result"
        },
        vec![],
    )
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_core_handler_clear(migrate: bool, slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if !test(calls, "clearable")? {
        return perform(calls, "error");
    }
    perform(calls, "clear")?;
    if migrate && test(calls, "new_clearable")? {
        perform(calls, "new_clear")?;
    }
    Ok(())
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_core_handler_migrate_construct(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if !test(calls, "current_updater")? {
        perform(calls, "wrap_current")?;
    }
    if !test(calls, "new_updater")? {
        perform(calls, "wrap_new")?;
    }
    perform(calls, "publish")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_core_handler_migrate(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    perform(calls, "current")?;
    perform(calls, "new")?;
    cb(calls, "result", vec![])
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_core_handler_decode(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    perform(calls, "read")?;
    let data = cb(calls, "data", vec![])?;
    let failed = data.dereference().bool() == Some(false);
    drop(data);
    pending_exception()?;
    if failed {
        return Ok(false.into_zval(false)?);
    }
    cb(calls, "decode", vec![])
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_core_handler_encode(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if bytes_are(calls, "data", b"")?
        || (test(calls, "igbinary")? && same(calls, "empty_encoded", "data")?)
    {
        return cb(calls, "write_empty", vec![]);
    }
    perform(calls, "encode")?;
    if test(calls, "failed")? {
        return Ok(false.into_zval(false)?);
    }
    cb(calls, "write", vec![])
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_core_handler_identity(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let values = cb(calls, "values", vec![])?;
    for (_, value) in array(&values)?.iter() {
        if !value.dereference().is_string() {
            return cb(calls, "error", vec![]);
        }
    }
    Ok(values)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_core_handler_open))
        .function(wrap_function!(symfony_rust_core_handler_id))
        .function(wrap_function!(symfony_rust_core_handler_validate))
        .function(wrap_function!(symfony_rust_core_handler_read))
        .function(wrap_function!(symfony_rust_core_handler_write))
        .function(wrap_function!(symfony_rust_core_handler_destroy))
        .function(wrap_function!(symfony_rust_core_handler_strict_construct))
        .function(wrap_function!(symfony_rust_core_handler_strict_destroy))
        .function(wrap_function!(symfony_rust_core_handler_clear))
        .function(wrap_function!(symfony_rust_core_handler_migrate_construct))
        .function(wrap_function!(symfony_rust_core_handler_migrate))
        .function(wrap_function!(symfony_rust_core_handler_decode))
        .function(wrap_function!(symfony_rust_core_handler_encode))
        .function(wrap_function!(symfony_rust_core_handler_identity))
}
