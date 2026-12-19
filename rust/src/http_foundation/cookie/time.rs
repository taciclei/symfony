use super::super::headers::{builtin, cb};
use crate::registry::{copy, pending_exception};
use crate::values::Property;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

#[php_function]
pub fn symfony_rust_cookie_expires(
    slots: &ZendHashTable,
    wide: bool,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let mut expire = Property::at(slots, 0)?;
    if builtin("is_a", vec![expire.value(), &"DateTimeInterface"])?.coerce_to_bool() {
        expire.set(copy(&cb(
            calls,
            if wide { "timestamp" } else { "format" },
            vec![],
        )?))?;
    } else if !cb(calls, "numeric", vec![])?.coerce_to_bool() {
        let mut parsed = Property::at(slots, 1)?;
        parsed.set(copy(&cb(calls, "parse", vec![])?))?;
        let relative = !cb(calls, "errors", vec![])?.coerce_to_bool()
            && !cb(calls, "zone", vec![])?.coerce_to_bool()
            && cb(calls, "year", vec![])?.dereference().is_false()
            && cb(calls, "month", vec![])?.dereference().is_false()
            && cb(calls, "day", vec![])?.dereference().is_false();
        expire.set(copy(&cb(
            calls,
            if relative { "relative" } else { "date" },
            vec![],
        )?))?;
        if !relative && expire.value().dereference().is_false() {
            cb(calls, "invalid", vec![])?;
            pending_exception()?;
        }
    }
    let positive = if let Some(value) = expire.value().dereference().long() {
        value > 0
    } else {
        cb(calls, "positive", vec![])?.coerce_to_bool()
    };
    if positive {
        builtin("intval", vec![expire.value()])
    } else {
        Ok(0_i64.into_zval(false)?)
    }
}

#[php_function]
pub fn symfony_rust_cookie_age(calls: &ZendHashTable) -> PhpResult<Zval> {
    let expire = cb(calls, "expire", vec![])?;
    let now = cb(calls, "time", vec![])?;
    let difference = if let (Some(expire), Some(now)) =
        (expire.dereference().long(), now.dereference().long())
    {
        expire
            .checked_sub(now)
            .map(|value| value.into_zval(false))
            .transpose()?
    } else {
        None
    };
    let difference = match difference {
        Some(value) => value,
        None => cb(calls, "sub", vec![&expire, &now])?,
    };
    if let Some(value) = difference.dereference().long() {
        Ok(value.max(0).into_zval(false)?)
    } else {
        cb(calls, "max", vec![&difference])
    }
}

#[php_function]
pub fn symfony_rust_cookie_cleared(calls: &ZendHashTable) -> PhpResult<bool> {
    if cb(calls, "expire", vec![])?.dereference().long() == Some(0) {
        return Ok(false);
    }
    let expire = cb(calls, "expire", vec![])?;
    let now = cb(calls, "time", vec![])?;
    if let (Some(expire), Some(now)) = (expire.dereference().long(), now.dereference().long()) {
        Ok(expire < now)
    } else {
        Ok(cb(calls, "lt", vec![&expire, &now])?.coerce_to_bool())
    }
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_cookie_expires))
        .function(wrap_function!(symfony_rust_cookie_age))
        .function(wrap_function!(symfony_rust_cookie_cleared))
}
