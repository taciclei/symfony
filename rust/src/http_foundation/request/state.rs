use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb};
use crate::registry::{copy, pending_exception};
use crate::values::CheckedCall;

// Request::$session is typed SessionInterface|Closure|null. Reading this slot
// never calls a factory. Only PHP's real Closure denotes a deferred session.
#[unsafe(no_mangle)]
pub(crate) extern "C" fn symfony_session_ready(field: &Zval) -> Option<&Zval> {
    let value = field.dereference();
    (value.is_object() && !crate::registry::is_closure(value)).then_some(value)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_session_present(field: &Zval, initialized_only: bool) -> bool {
    if initialized_only {
        return symfony_session_ready(field).is_some();
    }
    !field.dereference().is_null()
}

#[php_function]
pub fn symfony_rust_request_session(request: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    let mut session = copy(&cb(calls, "read", vec![])?);
    if !cb(calls, "instance", vec![&session])?.coerce_to_bool() && !session.is_null() {
        let result = copy(&session.try_call(vec![])?);
        session = result;
        pending_exception()?;
        request.call_method("setSession", vec![&session])?;
    }
    if session.is_null() {
        return cb(calls, "missing", vec![]);
    }
    Ok(session)
}

#[php_function]
pub fn symfony_rust_request_has_session(skip: bool, calls: &ZendHashTable) -> PhpResult<bool> {
    if cb(calls, "read", vec![])?.is_null() {
        return Ok(false);
    }
    Ok(!skip || cb(calls, "instance", vec![&cb(calls, "read", vec![])?])?.coerce_to_bool())
}

#[php_function]
pub fn symfony_rust_request_previous_session(request: &Zval, cookies: &Zval) -> PhpResult<bool> {
    if !request.call_method("hasSession", vec![])?.coerce_to_bool()
        || !cookies
            .try_call(vec![])?
            .call_method("count", vec![])?
            .coerce_to_bool()
    {
        return Ok(false);
    }
    let cookies = cookies.try_call(vec![])?;
    let session = request.call_method("getSession", vec![])?;
    let name = session.call_method("getName", vec![])?;
    drop(session);
    pending_exception()?;
    Ok(cookies.call_method("has", vec![&name])?.coerce_to_bool())
}

#[unsafe(no_mangle)]
extern "C" fn symfony_apply_default_locale(current: &Zval) -> bool {
    current.is_null()
}

#[php_function]
pub fn symfony_rust_request_default_locale(calls: &ZendHashTable) -> PhpResult {
    cb(calls, "write", vec![])?;
    pending_exception()?;
    if symfony_apply_default_locale(&cb(calls, "read", vec![])?) {
        cb(calls, "apply", vec![])?;
    }
    pending_exception()
}

#[php_function]
pub fn symfony_rust_request_php_locale(apply: &Zval) -> PhpResult {
    if builtin("class_exists", vec![&"Locale", &false])?.coerce_to_bool() {
        apply.try_call(vec![])?;
    }
    pending_exception()
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_request_session))
        .function(wrap_function!(symfony_rust_request_has_session))
        .function(wrap_function!(symfony_rust_request_previous_session))
        .function(wrap_function!(symfony_rust_request_default_locale))
        .function(wrap_function!(symfony_rust_request_php_locale))
}
