mod attributes;
mod path;
mod pattern;

use super::headers::{builtin, cb};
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

fn internal(name: &str) -> bool {
    Function::try_from_function(name)
        .is_some_and(|value| matches!(value.function_type(), Ok(FunctionType::Internal)))
}

fn global(name: &str) -> bool {
    let local = format!("symfony\\component\\httpfoundation\\requestmatcher\\{name}");
    Function::try_from_function(&local).is_none() && internal(name)
}

fn cached_global(slots: &ZendHashTable, name: &str) -> PhpResult<bool> {
    let mut mode = Property::at(slots, 2)?;
    if mode.value().dereference().is_null() {
        mode.set(global(name).into_zval(false)?)?;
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
    if !cached_global(slots, "array_diff")? {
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

#[derive(Clone, Copy)]
enum RuleCase {
    Upper,
    Lower,
}

impl RuleCase {
    fn callback(self) -> &'static str {
        match self {
            Self::Upper => "strtoupper",
            Self::Lower => "strtolower",
        }
    }

    fn convert(self, value: &Zval) -> PhpResult<Zval> {
        let bytes = value
            .dereference()
            .zend_str()
            .ok_or_else(|| PhpException::from("Expected a request matcher string."))?
            .as_bytes();
        let mut item = Zval::null();
        item.set_binary(match self {
            Self::Upper => bytes.to_ascii_uppercase(),
            Self::Lower => bytes.to_ascii_lowercase(),
        });
        Ok(item)
    }

    fn map(self, input: &Zval) -> PhpResult<Zval> {
        let values = array(input)?;
        if !strings(values) {
            return builtin("array_map", vec![&self.callback(), input]);
        }
        let mut mapped = Zval::new_array();
        let target = crate::listener_array(&mut mapped)?;
        for (_, value) in values.iter() {
            target.push(self.convert(value)?)?;
        }
        Ok(mapped)
    }
}

fn strings(values: &ZendHashTable) -> bool {
    values
        .iter()
        .all(|(_, value)| value.dereference().is_string())
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_matcher_list(slots: &ZendHashTable) -> PhpResult<Zval> {
    let kind = match slots.get(2).and_then(Zval::long) {
        Some(0) => None,
        Some(1) => Some(RuleCase::Upper),
        Some(2) => Some(RuleCase::Lower),
        _ => return Err(PhpException::from("Unknown request matcher list.")),
    };
    let mut mode = Property::at(slots, 1)?;
    if mode.value().dereference().is_null() {
        let native = global("array_reduce")
            && kind.is_none_or(|case| global("array_map") && internal(case.callback()));
        mode.set(native.into_zval(false)?)?;
    }
    if !mode.value().dereference().coerce_to_bool() {
        return Ok(Zval::null());
    }
    let state = group(slots, 0)?;
    let state = array(&state)?;
    let input = state
        .get(0)
        .ok_or_else(|| PhpException::from("Missing request matcher list."))?;
    let reduce = state
        .get(1)
        .ok_or_else(|| PhpException::from("Missing request matcher reducer."))?;
    let empty = Zval::new_array();
    if input.is_string() {
        let value = match kind {
            Some(case) => case.convert(input)?,
            None => copy(input),
        };
        let parts = reduce.try_call(vec![&empty, &value])?;
        pending_exception()?;
        return Ok(parts);
    }
    let mapped = match kind {
        Some(case) => case.map(input)?,
        None => copy(input),
    };
    pending_exception()?;
    let values = array(&mapped)?;
    if !strings(values) || !global("array_merge") || !global("preg_split") {
        return builtin("array_reduce", vec![&mapped, reduce, &empty]);
    }

    // Keep PHP's PCRE state and the reducer's namespace call sites. Append each
    // chunk once instead of merging every prefix into a new array.
    let mut result = Zval::new_array();
    let target = crate::listener_array(&mut result)?;
    for (_, value) in values.iter() {
        let parts = reduce.try_call(vec![&empty, value.dereference()])?;
        pending_exception()?;
        for (_, part) in array(&parts)?.iter() {
            target.push(copy(part))?;
        }
    }
    Ok(result)
}

fn contains_method(read: &Zval, method: &str) -> PhpResult<bool> {
    let methods = read.try_call(vec![])?;
    pending_exception()?;
    let found = if let Some(values) = methods.dereference().array() {
        values
            .iter()
            .any(|(_, value)| value.dereference().str() == Some(method))
    } else {
        builtin("in_array", vec![&method, &methods, &true])?.coerce_to_bool()
    };
    drop(methods);
    pending_exception()?;
    Ok(found)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_matcher_head(slots: &ZendHashTable) -> PhpResult<bool> {
    let read = group(slots, 0)?;
    if let Some(methods) = read.array() {
        let mut get = false;
        for (_, value) in methods.iter() {
            match value.dereference().zend_str().map(|s| s.as_bytes()) {
                Some(b"HEAD") => return Ok(false),
                Some(b"GET") => get = true,
                _ => {}
            }
        }
        return Ok(get);
    }
    // A subclass can unset the property and supply a different list on each read.
    Ok(contains_method(&read, "GET")? && !contains_method(&read, "HEAD")?)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    pattern::register(attributes::register(module))
        .function(wrap_function!(symfony_rust_matcher_list))
        .function(wrap_function!(symfony_rust_matcher_head))
        .function(wrap_function!(symfony_rust_matcher_chain))
        .function(wrap_function!(symfony_rust_matcher_member))
        .function(wrap_function!(symfony_rust_matcher_port))
        .function(wrap_function!(symfony_rust_matcher_headers))
        .function(wrap_function!(symfony_rust_matcher_query))
        .function(wrap_function!(symfony_rust_matcher_ips))
}
