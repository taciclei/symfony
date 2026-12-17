use super::headers::cb;
use crate::registry::{array, copy, pending_exception};
use crate::values::Property;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::flags::FunctionType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};
use ext_php_rs::zend::Function;
use std::collections::HashSet;

fn group(slots: &ZendHashTable, index: i64) -> PhpResult<Zval> {
    Ok(copy(Property::at(slots, index)?.value()))
}

fn truth(calls: &ZendHashTable, name: &str) -> PhpResult<bool> {
    let value = cb(calls, name, vec![])?;
    let result = value.dereference().coerce_to_bool();
    drop(value);
    pending_exception()?;
    Ok(result)
}

fn perform(calls: &ZendHashTable, name: &str) -> PhpResult {
    drop(cb(calls, name, vec![])?);
    pending_exception()
}

fn walk(
    values: &Property,
    calls: &ZendHashTable,
    mut visit: impl FnMut(Zval) -> PhpResult<bool>,
) -> PhpResult<bool> {
    let source = copy(values.value());
    let mut matched = true;
    if let Some(values) = source.array() {
        for (_, value) in values.iter() {
            if !visit(copy(value))? {
                matched = false;
                break;
            }
        }
    } else {
        let mut generator = cb(calls, "iterate", vec![])?;
        let cursor = crate::OwnedIterator(
            generator
                .traversable()
                .ok_or_else(|| PhpException::from("Missing request matcher iterator."))?,
        );
        if !cursor.0.rewind() {
            return Err(PhpException::from(
                "Unable to rewind the request matcher iterator.",
            ));
        }
        loop {
            let valid = cursor.0.valid();
            pending_exception()?;
            if !valid {
                break;
            }
            let value = copy(
                cursor
                    .0
                    .get_current_data()
                    .ok_or_else(|| PhpException::from("Missing request matcher value."))?,
            );
            if !visit(value)? {
                matched = false;
                break;
            }
            if !cursor.0.move_forward() {
                return Err(PhpException::from(
                    "Unable to advance the request matcher iterator.",
                ));
            }
        }
        drop(cursor);
        drop(generator);
    }
    drop(source);
    pending_exception()?;
    Ok(matched)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_matcher_chain(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = group(slots, 0)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let source = Property::at(state, 0)?;
    let mut current = Property::at(state, 1)?;
    perform(calls, "source")?;
    walk(&source, calls, |value| {
        current.set(value)?;
        truth(calls, "matches")
    })
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_matcher_member(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = group(slots, 0)?;
    let calls = array(&owned)?;
    if !truth(calls, "nonempty")? {
        return Ok(true);
    }
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let request = Property::at(state, 0)?;
    let values = Property::at(state, 1)?;
    let method = match slots.get(2).and_then(Zval::long) {
        Some(0) => "getMethod",
        Some(1) => "getScheme",
        _ => return Err(PhpException::from("Unknown request matcher membership.")),
    };
    let needle = request
        .value()
        .dereference()
        .object()
        .ok_or_else(|| PhpException::from("Missing request for membership matching."))?
        .try_call_method(method, vec![])?;
    pending_exception()?;
    perform(calls, "values")?;
    let matched = if let Some(values) = values.value().dereference().array() {
        values
            .iter()
            .any(|(_, value)| needle.dereference().is_identical(value.dereference()))
    } else {
        Property::at(state, 2)?.set(copy(&needle))?;
        truth(calls, "compare")?
    };
    drop(needle);
    pending_exception()?;
    Ok(matched)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_matcher_port(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = group(slots, 0)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let request = Property::at(array(&state)?, 0)?;
    let actual = request
        .value()
        .dereference()
        .object()
        .ok_or_else(|| PhpException::from("Missing request for port matching."))?
        .try_call_method("getPort", vec![])?;
    pending_exception()?;
    let expected = cb(calls, "expected", vec![])?;
    let matched = actual.dereference().is_identical(expected.dereference());
    drop(actual);
    drop(expected);
    pending_exception()?;
    Ok(matched)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_matcher_headers(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = group(slots, 0)?;
    let calls = array(&owned)?;
    if !truth(calls, "nonempty")? {
        return Ok(true);
    }
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let values = Property::at(state, 0)?;
    let mut current = Property::at(state, 1)?;
    perform(calls, "source")?;
    walk(&values, calls, |value| {
        current.set(value)?;
        truth(calls, "has")
    })
}

fn query_global(slots: &ZendHashTable) -> PhpResult<bool> {
    let mut mode = Property::at(slots, 2)?;
    if mode.value().dereference().is_null() {
        let global = Function::try_from_function(
            "symfony\\component\\httpfoundation\\requestmatcher\\array_diff",
        )
        .is_none()
            && Function::try_from_function("array_diff")
                .is_some_and(|value| matches!(value.function_type(), Ok(FunctionType::Internal)));
        mode.set(global.into_zval(false)?)?;
    }
    Ok(mode.value().dereference().coerce_to_bool())
}

fn query_key(value: &Zval) -> Option<Vec<u8>> {
    let value = value.dereference();
    if let Some(value) = value.zend_str() {
        Some(value.as_bytes().to_vec())
    } else {
        value.long().map(|value| value.to_string().into_bytes())
    }
}

fn query_match(parameters: &Zval, keys: &Zval) -> Option<bool> {
    let parameters = parameters.dereference().array()?;
    let keys = keys.dereference().array()?;
    let keys: HashSet<Vec<u8>> = keys
        .iter()
        .map(|(_, value)| query_key(value))
        .collect::<Option<_>>()?;
    let parameters: Vec<Vec<u8>> = parameters
        .iter()
        .map(|(_, value)| query_key(value))
        .collect::<Option<_>>()?;
    Some(parameters.iter().all(|value| keys.contains(value)))
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_matcher_query(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = group(slots, 0)?;
    let calls = array(&owned)?;
    if !truth(calls, "nonempty")? {
        return Ok(true);
    }
    if !query_global(slots)? {
        return truth(calls, "compare");
    }
    let state = group(slots, 1)?;
    let state = array(&state)?;
    perform(calls, "parameters")?;
    perform(calls, "keys")?;
    match query_match(
        Property::at(state, 0)?.value(),
        Property::at(state, 1)?.value(),
    ) {
        Some(value) => Ok(value),
        None => truth(calls, "compare_global"),
    }
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_matcher_ips(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = group(slots, 0)?;
    let calls = array(&owned)?;
    if !truth(calls, "nonempty")? {
        return Ok(true);
    }
    let state = group(slots, 1)?;
    let mut ip = Property::at(array(&state)?, 0)?;
    perform(calls, "ip")?;
    if ip.value().dereference().is_null() {
        ip.set("".into_zval(false)?)?;
    }
    truth(calls, "matches")
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_matcher_chain))
        .function(wrap_function!(symfony_rust_matcher_member))
        .function(wrap_function!(symfony_rust_matcher_port))
        .function(wrap_function!(symfony_rust_matcher_headers))
        .function(wrap_function!(symfony_rust_matcher_query))
        .function(wrap_function!(symfony_rust_matcher_ips))
}
