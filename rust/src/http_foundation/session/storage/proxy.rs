use super::{active, calls, perform, test};
use crate::http_foundation::headers::cb;
use crate::registry::{array, pending_exception};
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_handler_proxy_active(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = calls(slots)?;
    active(array(&owned)?)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_handler_proxy_set(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if test(calls, "active")? {
        return perform(calls, "error");
    }
    perform(calls, "set")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_handler_proxy_construct(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    perform(calls, "wrapper")?;
    let engine = test(calls, "internal")? || (test(calls, "strict")? && test(calls, "is_wrapper")?);
    perform(calls, if engine { "engine_name" } else { "user_name" })
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_handler_proxy_id(slots: &ZendHashTable) -> PhpResult<Zval> {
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
pub fn symfony_rust_handler_proxy_validate(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    Ok(!test(calls, "updater")? || test(calls, "validate")?)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_handler_proxy_update(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    cb(
        calls,
        if test(calls, "updater")? {
            "update"
        } else {
            "write"
        },
        vec![],
    )
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_handler_proxy_active))
        .function(wrap_function!(symfony_rust_handler_proxy_set))
        .function(wrap_function!(symfony_rust_handler_proxy_construct))
        .function(wrap_function!(symfony_rust_handler_proxy_id))
        .function(wrap_function!(symfony_rust_handler_proxy_validate))
        .function(wrap_function!(symfony_rust_handler_proxy_update))
}
