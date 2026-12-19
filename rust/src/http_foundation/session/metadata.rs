use super::super::headers::cb;
use crate::registry::{array, copy, pending_exception};
use crate::values::Property;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

enum Elapsed {
    Integer(i64),
    Float(f64),
}

impl Elapsed {
    fn between(now: &Zval, previous: &Zval, calls: &ZendHashTable) -> PhpResult<Self> {
        if let (Some(now), Some(previous)) =
            (now.dereference().long(), previous.dereference().long())
        {
            return Ok(match now.checked_sub(previous) {
                Some(elapsed) => Self::Integer(elapsed),
                None => Self::Float(now as f64 - previous as f64),
            });
        }
        let elapsed = cb(calls, "subtract", vec![])?;
        let result = if let Some(value) = elapsed.dereference().long() {
            Self::Integer(value)
        } else {
            Self::Float(elapsed.dereference().double().ok_or_else(|| {
                PhpException::from("Expected a session metadata time difference.")
            })?)
        };
        drop(elapsed);
        pending_exception()?;
        Ok(result)
    }

    fn at_least(&self, threshold: i64) -> bool {
        match self {
            Self::Integer(value) => *value >= threshold,
            Self::Float(value) => *value >= threshold as f64,
        }
    }
}

fn calls(slots: &ZendHashTable, index: i64) -> PhpResult<Zval> {
    Ok(copy(slots.get_index(index).ok_or_else(|| {
        PhpException::from("Expected session metadata callbacks.")
    })?))
}

fn perform(calls: &ZendHashTable, name: &str) -> PhpResult {
    cb(calls, name, vec![])?;
    pending_exception()
}

fn timestamp(value: &mut Property, calls: &ZendHashTable) -> PhpResult {
    let mut time = cb(calls, "clock_time", vec![])?;
    if time.dereference().is_null() {
        time = cb(calls, "time", vec![])?;
    }
    value.set(copy(&time))?;
    drop(time);
    pending_exception()
}

#[php_function]
pub fn symfony_rust_metadata_initialize(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots, 2)?;
    let calls = array(&owned)?;
    let data = cb(calls, "data", vec![])?;
    let created = array(&data)?
        .get("c")
        .is_some_and(|value| !value.dereference().is_null());
    drop(data);
    pending_exception()?;
    if !created {
        return perform(calls, "create");
    }
    perform(calls, "last_used")?;
    let mut time = Property::at(slots, 0)?;
    timestamp(&mut time, calls)?;
    let mut previous = Property::at(slots, 1)?;
    previous.set(copy(&cb(calls, "updated", vec![])?))?;
    let elapsed = Elapsed::between(time.value(), previous.value(), calls)?;
    previous.set(Zval::null())?;
    let threshold = cb(calls, "threshold", vec![])?;
    let update =
        elapsed.at_least(threshold.dereference().long().ok_or_else(|| {
            PhpException::from("Expected an integer session metadata threshold.")
        })?);
    drop(threshold);
    pending_exception()?;
    if update {
        perform(calls, "update")?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_metadata_stamp(lifetime: &Zval, slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots, 1)?;
    let calls = array(&owned)?;
    let mut time = Property::at(slots, 0)?;
    timestamp(&mut time, calls)?;
    perform(calls, "publish")?;
    let mut lifetime = copy(lifetime);
    if lifetime.is_null() {
        lifetime = cb(calls, "cookie_lifetime", vec![])?;
        if lifetime.dereference().is_null() {
            lifetime = cb(calls, "ini_lifetime", vec![])?;
        }
    }
    cb(calls, "lifetime", vec![&lifetime])?;
    drop(lifetime);
    pending_exception()
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_metadata_initialize))
        .function(wrap_function!(symfony_rust_metadata_stamp))
}
