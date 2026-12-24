use super::factory::builtin;
use super::{calls, perform, test};
use crate::http_foundation::headers::cb;
use crate::registry::{array, copy, key_value, pending_exception};
use crate::values::Property;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

fn group(slots: &ZendHashTable, index: i64) -> PhpResult<Zval> {
    Ok(copy(Property::at(slots, index)?.value()))
}
fn bytes(value: &Zval) -> Option<&[u8]> {
    value.dereference().zend_str().map(|value| value.as_bytes())
}
fn present(options: &Property, name: &str) -> PhpResult<bool> {
    Ok(array(options.value().dereference())?
        .get(name)
        .is_some_and(|value| !value.dereference().is_null()))
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_memcached_handler_construct(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let modes = group(slots, 2)?;
    let modes = array(&modes)?;
    let options = Property::at(state, 1)?;
    let mut diff = Property::at(state, 2)?;
    let outer = builtin(modes, 0, "array_diff")?;
    let inner = builtin(modes, 1, "array_keys")?;
    if outer && inner {
        let mut result = ZendHashTable::new();
        for (index, (key, _)) in array(options.value().dereference())?.iter().enumerate() {
            let key = key_value(key)?;
            if !matches!(bytes(&key), Some(b"prefix" | b"expiretime" | b"ttl")) {
                result.insert(
                    i64::try_from(index)
                        .map_err(|_| PhpException::from("Too many Memcached session options."))?,
                    key,
                )?;
            }
        }
        diff.set(result.into_zval(false)?)?;
    } else {
        perform(
            calls,
            match (outer, inner) {
                (true, false) => "difference_outer_global",
                (false, true) => "difference_inner_global",
                (false, false) => "difference",
                (true, true) => "difference_global",
            },
        )?;
    }
    if diff.value().dereference().coerce_to_bool() {
        return perform(calls, "invalid");
    }
    perform(
        calls,
        if present(&options, "expiretime")? {
            "ttl_expire"
        } else if present(&options, "ttl")? {
            "ttl_option"
        } else {
            "ttl_default"
        },
    )?;
    perform(
        calls,
        if present(&options, "prefix")? {
            "prefix_option"
        } else {
            "prefix_default"
        },
    )
}

fn missing(calls: &ZendHashTable, strict: bool) -> PhpResult<bool> {
    let expected = cb(calls, "missing", vec![])?;
    let actual = cb(calls, "code", vec![])?;
    let equal = if strict {
        expected.dereference().is_identical(actual.dereference())
    } else if let (Some(expected), Some(actual)) =
        (expected.dereference().long(), actual.dereference().long())
    {
        expected == actual
    } else {
        cb(calls, "equal", vec![&expected, &actual])?.coerce_to_bool()
    };
    drop(expected);
    drop(actual);
    pending_exception()?;
    Ok(equal)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_memcached_handler_read(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let data = Property::at(state, 1)?;
    perform(calls, "read")?;
    if data.value().dereference().bool() == Some(false) && !missing(calls, true)? {
        return Ok(false.into_zval(false)?);
    }
    if data.value().dereference().coerce_to_bool() {
        Ok(copy(data.value()))
    } else {
        Ok("".into_zval(false)?)
    }
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_memcached_handler_timestamp(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let data = Property::at(state, 1)?;
    let mut empty = bytes(data.value()) == Some(b"");
    if !empty && test(calls, "codec")? {
        let encoded = cb(calls, "encoded", vec![])?;
        empty = encoded
            .dereference()
            .is_identical(data.value().dereference());
        drop(encoded);
        pending_exception()?;
    }
    if empty {
        return cb(calls, "destroy", vec![]);
    }
    perform(calls, "touch")?;
    Ok(true.into_zval(false)?)
}

enum Number {
    Integer(i64),
    Float(f64),
}
impl Number {
    fn from(value: &Zval) -> Option<Self> {
        let value = value.dereference();
        value
            .long()
            .map(Self::Integer)
            .or_else(|| value.double().map(Self::Float))
    }
    fn float(&self) -> f64 {
        match self {
            Self::Integer(value) => *value as f64,
            Self::Float(value) => *value,
        }
    }
    fn add(&self, other: &Self) -> PhpResult<Zval> {
        if let (Self::Integer(left), Self::Integer(right)) = (self, other)
            && let Some(sum) = left.checked_add(*right)
        {
            return Ok(sum.into_zval(false)?);
        }
        Ok((self.float() + other.float()).into_zval(false)?)
    }
    fn limit(&self) -> PhpResult<Zval> {
        const MAXIMUM: i64 = 2147483647;
        match self {
            Self::Integer(value) => Ok((*value).min(MAXIMUM).into_zval(false)?),
            Self::Float(value) if *value < MAXIMUM as f64 => Ok(value.into_zval(false)?),
            Self::Float(_) => Ok(MAXIMUM.into_zval(false)?),
        }
    }
    fn absolute(&self) -> bool {
        match self {
            Self::Integer(value) => *value > 2592000,
            Self::Float(value) => *value > 2592000.0,
        }
    }
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_memcached_handler_ttl(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let modes = group(slots, 2)?;
    let modes = array(&modes)?;
    let mut ttl = Property::at(state, 0)?;
    let clock = Property::at(state, 1)?;
    perform(
        calls,
        if test(calls, "closure")? {
            "invoke_ttl"
        } else {
            "read_ttl"
        },
    )?;
    if ttl.value().dereference().is_null() {
        perform(calls, "default_ttl")?;
    }
    let absolute = if let Some(ttl) = Number::from(ttl.value()) {
        ttl.absolute()
    } else {
        test(calls, "threshold")?
    };
    if absolute {
        if builtin(modes, 0, "min")? {
            perform(calls, "clock")?;
            let sum = if let (Some(ttl), Some(clock)) =
                (Number::from(ttl.value()), Number::from(clock.value()))
            {
                ttl.add(&clock)?
            } else {
                cb(calls, "sum", vec![])?
            };
            perform(calls, "release_clock")?;
            let result = if let Some(number) = Number::from(&sum) {
                number.limit()?
            } else {
                cb(calls, "minimum", vec![&sum])?
            };
            drop(sum);
            pending_exception()?;
            ttl.set(result)?;
        } else {
            perform(calls, "limit")?;
        }
    }
    Ok(copy(ttl.value()))
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_memcached_handler_destroy(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let result = Property::at(state, 1)?;
    perform(calls, "delete")?;
    Ok(result.value().dereference().coerce_to_bool() || missing(calls, false)?)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_memcached_handler_construct))
        .function(wrap_function!(symfony_rust_memcached_handler_read))
        .function(wrap_function!(symfony_rust_memcached_handler_timestamp))
        .function(wrap_function!(symfony_rust_memcached_handler_ttl))
        .function(wrap_function!(symfony_rust_memcached_handler_destroy))
}
