use super::headers::cb;
use crate::registry::{array, copy, pending_exception};
use crate::values::Property;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

fn count(calls: &ZendHashTable) -> PhpResult<i64> {
    let requests = cb(calls, "requests", vec![])?;
    let count = i64::try_from(array(&requests)?.len())
        .map_err(|_| PhpException::from("Invalid request stack size."))?;
    drop(requests);
    pending_exception()?;
    Ok(count)
}

#[php_function]
pub fn symfony_rust_stack_initialize(
    requests: &ZendHashTable,
    slots: &ZendHashTable,
    push: &Zval,
) -> PhpResult {
    let mut current = Property::at(slots, 0)?;
    for (_, request) in requests.iter() {
        current.set(copy(request))?;
        push.try_call(vec![])?;
        pending_exception()?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_stack_offset(offset: i64, calls: &ZendHashTable) -> PhpResult<Zval> {
    let position = count(calls)?
        .checked_sub(offset)
        .ok_or_else(|| PhpException::from("Invalid request stack offset."))?;
    cb(calls, "read", vec![&position])
}

#[php_function]
#[php(sensitive(requests))]
pub fn symfony_rust_stack_main(requests: &ZendHashTable) -> PhpResult<Zval> {
    if requests.is_empty() {
        return Ok(Zval::null());
    }
    if let Some(main) = requests.get_index(0) {
        return Ok(copy(main));
    }
    Ok(false.into_zval(false)?)
}

#[php_function]
pub fn symfony_rust_stack_nonempty(calls: &ZendHashTable) -> PhpResult<Zval> {
    if count(calls)? == 0 {
        return Ok(Zval::null());
    }
    cb(calls, "read", vec![])
}

#[php_function]
pub fn symfony_rust_stack_session(slots: &ZendHashTable, calls: &ZendHashTable) -> PhpResult<Zval> {
    let position = count(calls)? - 1;
    cb(calls, "read", vec![&position])?;
    pending_exception()?;
    let current = Property::at(slots, 0)?;
    if !current.value().dereference().is_null() {
        let present = cb(calls, "has", vec![])?.coerce_to_bool();
        pending_exception()?;
        if present {
            return cb(calls, "session", vec![]);
        }
    }
    cb(calls, "missing", vec![])
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_stack_initialize))
        .function(wrap_function!(symfony_rust_stack_offset))
        .function(wrap_function!(symfony_rust_stack_main))
        .function(wrap_function!(symfony_rust_stack_nonempty))
        .function(wrap_function!(symfony_rust_stack_session))
}
