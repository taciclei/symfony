use super::super::headers::cb;
use crate::registry::pending_exception;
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

pub(super) fn touch(calls: &ZendHashTable) -> PhpResult {
    perform(calls, "increment")?;
    if test(calls, "reporter")? {
        let index = cb(calls, "index", vec![])?;
        let enabled =
            index.dereference().long().ok_or_else(|| {
                PhpException::from("Expected an incremented session usage index.")
            })? >= 0;
        drop(index);
        pending_exception()?;
        if enabled {
            perform(calls, "report")?;
        }
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_session_reporter(reporter: &Zval, create: &Zval) -> PhpResult<Zval> {
    if reporter.dereference().is_null() {
        return Ok(Zval::null());
    }
    Ok(create.try_call(vec![])?)
}

#[php_function]
pub fn symfony_rust_proxy_get(calls: &ZendHashTable) -> PhpResult<Zval> {
    touch(calls)?;
    cb(calls, "bag", vec![])
}

#[php_function]
pub fn symfony_rust_proxy_empty(calls: &ZendHashTable) -> PhpResult<bool> {
    if !test(calls, "isset")? {
        return Ok(true);
    }
    touch(calls)?;
    test(calls, "empty")
}

#[php_function]
pub fn symfony_rust_proxy_initialize(calls: &ZendHashTable) -> PhpResult {
    touch(calls)?;
    perform(calls, "bind")?;
    perform(calls, "initialize")
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_session_reporter))
        .function(wrap_function!(symfony_rust_proxy_get))
        .function(wrap_function!(symfony_rust_proxy_empty))
        .function(wrap_function!(symfony_rust_proxy_initialize))
}
