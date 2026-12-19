use super::{calls, perform, test};
use crate::http_foundation::headers::cb;
use crate::registry::{array, copy, pending_exception};
use crate::values::Property;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

enum Mutation {
    Destroy,
    Timestamp,
    Clear,
    Collect,
}

enum Part {
    Text(&'static str),
    Field(&'static str),
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_mutation_sql(operation: i64, slots: &ZendHashTable) -> PhpResult<Zval> {
    use Part::{Field as F, Text as T};
    let operation = match operation {
        0 => Mutation::Destroy,
        1 => Mutation::Timestamp,
        2 => Mutation::Clear,
        3 => Mutation::Collect,
        _ => return Err(PhpException::from("Unknown PDO session mutation.")),
    };
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let parts: &[Part] = match operation {
        Mutation::Destroy => &[
            T("DELETE FROM "),
            F("table"),
            T(" WHERE "),
            F("idCol"),
            T(" = :id"),
        ],
        Mutation::Timestamp => &[
            T("UPDATE "),
            F("table"),
            T(" SET "),
            F("lifetimeCol"),
            T(" = :expiry, "),
            F("timeCol"),
            T(" = :time WHERE "),
            F("idCol"),
            T(" = :id"),
        ],
        Mutation::Clear => &[T("DELETE FROM "), F("table")],
        Mutation::Collect => &[
            T("DELETE FROM "),
            F("table"),
            T(" WHERE "),
            F("lifetimeCol"),
            T(" < :time"),
        ],
    };
    let mut sql = Vec::new();
    for part in parts {
        match part {
            T(value) => sql.extend_from_slice(value.as_bytes()),
            F(name) => {
                let value = cb(calls, "field", vec![&name.into_zval(false)?])?;
                let bytes = value
                    .dereference()
                    .zend_str()
                    .ok_or_else(|| PhpException::from("Expected a session column string."))?;
                sql.extend_from_slice(bytes.as_bytes());
                drop(value);
                pending_exception()?;
            }
        }
    }
    let mut result = Zval::null();
    result.set_binary(sql);
    Ok(result)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_mutation_execute(
    timestamp: bool,
    slots: &ZendHashTable,
) -> PhpResult<bool> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    perform(calls, "prepare")?;
    if timestamp {
        for operation in ["id", "expiry", "time"] {
            perform(calls, operation)?;
        }
    } else {
        perform(calls, "bind")?;
    }
    perform(calls, "execute")?;
    Ok(true)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_mutation_expiry(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let modes = copy(Property::at(slots, 2)?.value());
    if !super::factory::builtin(array(&modes)?, 0, "time")? {
        return cb(calls, "expression", vec![]);
    }
    let state = copy(Property::at(slots, 1)?.value());
    let state = array(&state)?;
    let clock = Property::at(state, 0)?;
    let duration = Property::at(state, 1)?;
    perform(calls, "clock")?;
    perform(calls, "duration")?;
    let duration = duration
        .value()
        .dereference()
        .long()
        .ok_or_else(|| PhpException::from("Expected an integer session lifetime."))?;
    let clock = clock
        .value()
        .dereference()
        .long()
        .ok_or_else(|| PhpException::from("Expected an integer session clock."))?;
    if let (Ok(clock), Ok(duration)) = (isize::try_from(clock), isize::try_from(duration))
        && let Some(expiry) = clock.checked_add(duration)
    {
        return Ok((expiry as i64).into_zval(false)?);
    }
    Ok((clock as f64 + duration as f64).into_zval(false)?)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_mutation_timestamp(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = copy(Property::at(slots, 1)?.value());
    let data = Property::at(array(&state)?, 0)?;
    let mut empty = data
        .value()
        .dereference()
        .zend_str()
        .is_some_and(|value| value.is_empty());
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
    perform(calls, "expiry")?;
    cb(calls, "update", vec![])
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_pdo_mutation_sql))
        .function(wrap_function!(symfony_rust_pdo_mutation_execute))
        .function(wrap_function!(symfony_rust_pdo_mutation_expiry))
        .function(wrap_function!(symfony_rust_pdo_mutation_timestamp))
}
