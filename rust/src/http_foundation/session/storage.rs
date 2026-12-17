mod bags;
mod config;
mod factory;
mod family;
mod handlers;
mod memcached;
mod mongodb;
mod pdo_connection;
mod pdo_io;
mod pdo_lock;
mod pdo_mutation;
mod pdo_schema;
mod pdo_statement;
mod pdo_transaction;
mod proxy;
mod redis;

use super::super::headers::cb;
use crate::registry::{array, copy, pending_exception};
use crate::values::Property;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

fn calls(slots: &ZendHashTable) -> PhpResult<Zval> {
    Ok(copy(slots.get_index(0).ok_or_else(|| {
        PhpException::from("Expected session storage callbacks.")
    })?))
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

fn active(calls: &ZendHashTable) -> PhpResult<bool> {
    let status = cb(calls, "status", vec![])?;
    let active = status.dereference().long() == Some(2); // PHP_SESSION_ACTIVE
    drop(status);
    pending_exception()?;
    Ok(active)
}

fn files(calls: &ZendHashTable) -> PhpResult<bool> {
    let handler = cb(calls, "handler_name", vec![])?;
    let files = handler
        .dereference()
        .zend_str()
        .is_some_and(|value| value.as_bytes() == b"files");
    drop(handler);
    pending_exception()?;
    Ok(files)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_storage_start(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if test(calls, "started")? {
        return Ok(true);
    }
    if active(calls)? {
        return cb(calls, "active_error", vec![]).map(|_| false);
    }
    if test(calls, "cookies")? && test(calls, "headers")? {
        return cb(calls, "headers_error", vec![]).map(|_| false);
    }
    let mut id = Property::at(slots, 1)?;
    id.set(copy(&cb(calls, "cookie", vec![])?))?;
    if id.value().dereference().coerce_to_bool()
        && test(calls, "proxy")?
        && files(calls)?
        && !test(calls, "valid")?
    {
        perform(calls, "new_id")?;
    }
    if !test(calls, "start")? {
        return cb(calls, "start_error", vec![]).map(|_| false);
    }
    perform(calls, "load")?;
    Ok(true)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_storage_regenerate(
    destroy: bool,
    lifetime: &Zval,
    slots: &ZendHashTable,
) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if !active(calls)? || test(calls, "headers")? {
        return Ok(false.into_zval(false)?);
    }
    if !lifetime.dereference().is_null() && test(calls, "lifetime_changed")? {
        perform(calls, "save")?;
        perform(calls, "lifetime")?;
        perform(calls, "start")?;
    }
    if destroy {
        perform(calls, "stamp")?;
    }
    cb(calls, "regenerate", vec![])
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    mongodb::register(pdo_mutation::register(pdo_io::register(
        pdo_statement::register(pdo_lock::register(pdo_schema::register(
            pdo_transaction::register(pdo_connection::register(memcached::register(
                redis::register(factory::register(handlers::register(family::register(
                    proxy::register(config::register(bags::register(module))),
                )))),
            ))),
        ))),
    )))
    .function(wrap_function!(symfony_rust_storage_start))
    .function(wrap_function!(symfony_rust_storage_regenerate))
}
