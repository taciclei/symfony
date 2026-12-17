use super::{bytes, normalize};
use crate::registry::copy;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::Zval;

#[php_function]
#[php(sensitive(name))]
pub fn symfony_rust_response_field(name: &Zval, write: bool) -> PhpResult<Zval> {
    let normalized = normalize(name)?;
    let field = bytes(&normalized)?;
    if field == b"set-cookie"
        || write
            && matches!(
                field,
                b"cache-control" | b"etag" | b"last-modified" | b"expires"
            )
    {
        return Ok(Zval::null());
    }
    Ok(normalized)
}

#[php_function]
#[php(sensitive(directives, name, value))]
pub fn symfony_rust_targeted_update(
    directives: &Zval,
    name: &Zval,
    value: &Zval,
) -> PhpResult<Zval> {
    let mut updated = copy(directives);
    let mut index = Zval::null();
    let mut name = copy(name);
    // SAFETY: Owned zvals hold the key and result throughout conversion.
    unsafe { super::symfony_zend_array_key(&mut name, &mut index) };
    crate::registry::pending_exception()?;
    if value.is_false() {
        crate::registry::remove(&mut updated, &index)?;
    } else {
        crate::values::assign_key(&mut updated, &index, value)?;
    }
    Ok(updated)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_response_field))
        .function(wrap_function!(symfony_rust_targeted_update))
}
