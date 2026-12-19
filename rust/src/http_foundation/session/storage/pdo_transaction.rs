use super::{calls, perform, test};
use crate::http_foundation::headers::cb;
use crate::registry::{array, copy, pending_exception};
use crate::values::Property;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::ZendHashTable;

fn driver(calls: &ZendHashTable, expected: &[u8]) -> PhpResult<bool> {
    let value = cb(calls, "driver", vec![])?;
    let matches = value
        .dereference()
        .zend_str()
        .is_some_and(|value| value.as_bytes() == expected);
    drop(value);
    pending_exception()?;
    Ok(matches)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_transaction_begin(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if !test(calls, "active")? {
        if driver(calls, b"sqlite")? {
            perform(calls, "sqlite")?;
        } else {
            if driver(calls, b"mysql")? {
                perform(calls, "isolation")?;
            }
            perform(calls, "begin")?;
        }
        perform(calls, "publish")?;
    }
    Ok(())
}

fn finish(calls: &ZendHashTable) -> PhpResult {
    perform(
        calls,
        if driver(calls, b"sqlite")? {
            "sqlite"
        } else {
            "pdo"
        },
    )?;
    perform(calls, "reset")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_transaction_finish(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    finish(array(&owned)?)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_transaction_commit(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if test(calls, "active")? {
        perform(calls, "finish")?;
    }
    Ok(())
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_transaction_rollback(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if test(calls, "active")? {
        finish(calls)?;
    }
    Ok(())
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_transaction_close(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = copy(Property::at(slots, 1)?.value());
    let statement = Property::at(array(&state)?, 0)?;
    perform(calls, "commit")?;
    loop {
        perform(calls, "shift")?;
        if !statement.value().dereference().coerce_to_bool() {
            break;
        }
        perform(calls, "unlock")?;
    }
    if test(calls, "gc")? {
        perform(calls, "gc_reset")?;
        perform(calls, "sql")?;
        perform(calls, "prepare")?;
        perform(calls, "bind")?;
        perform(calls, "execute")?;
    }
    let dsn = cb(calls, "dsn", vec![])?;
    let lazy = dsn.dereference().bool() != Some(false);
    drop(dsn);
    pending_exception()?;
    if lazy {
        perform(calls, "disconnect")?;
    }
    Ok(true)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_pdo_transaction_begin))
        .function(wrap_function!(symfony_rust_pdo_transaction_finish))
        .function(wrap_function!(symfony_rust_pdo_transaction_commit))
        .function(wrap_function!(symfony_rust_pdo_transaction_rollback))
        .function(wrap_function!(symfony_rust_pdo_transaction_close))
}
