use std::collections::HashSet;

use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::cb;
use crate::registry::{array, copy, get, pending_exception};
use crate::subscriber::read;
use crate::values::CheckedCall;

fn bytes(value: &Zval) -> PhpResult<&[u8]> {
    value
        .dereference()
        .zend_str()
        .map(|value| value.as_bytes())
        .ok_or_else(|| PhpException::from("Expected a locale string."))
}

fn binary(value: Vec<u8>) -> Zval {
    let mut result = Zval::null();
    result.set_binary(value);
    result
}

fn at(value: &Zval, index: i64, silent: bool) -> PhpResult<Zval> {
    read(value, index.into_zval(false)?, silent)
}

#[php_function]
pub fn symfony_rust_request_language_components(locale: &Zval, parse: &Zval) -> PhpResult<Zval> {
    let locale = binary(
        bytes(locale)?
            .iter()
            .map(|byte| {
                if *byte == b'_' {
                    b'-'
                } else {
                    byte.to_ascii_lowercase()
                }
            })
            .collect(),
    );
    let matches = parse.try_call(vec![&locale])?;
    let mut result = Zval::new_array();
    if !matches.coerce_to_bool() {
        for value in [locale, Zval::null(), Zval::null()] {
            crate::listener_array(&mut result)?.push(value)?;
        }
        return Ok(result);
    }
    let language = at(&matches, 1, false)?;
    let language = bytes(&language)?;
    crate::listener_array(&mut result)?.push(binary(
        language.strip_prefix(b"i-").unwrap_or(language).to_vec(),
    ))?;
    for index in [2_i64, 3] {
        let value = match get(&matches, &index.into_zval(false)?)? {
            Some(value) if !value.is_null() => {
                let mut value = bytes(&value)?.to_ascii_lowercase();
                if index == 3 {
                    value.make_ascii_uppercase();
                } else if let Some(first) = value.first_mut() {
                    first.make_ascii_uppercase();
                }
                binary(value)
            }
            _ => Zval::null(),
        };
        crate::listener_array(&mut result)?.push(value)?;
    }
    Ok(result)
}

fn join(components: &[&Zval]) -> PhpResult<Vec<u8>> {
    let mut result = Vec::new();
    for component in components {
        if component.coerce_to_bool() {
            if !result.is_empty() {
                result.push(b'_');
            }
            result.extend_from_slice(bytes(component)?);
        }
    }
    Ok(result)
}

#[php_function]
pub fn symfony_rust_request_locale(
    locale: &Zval,
    components: &Zval,
    combinations: bool,
) -> PhpResult<Zval> {
    let components = components.try_call(vec![locale])?;
    let language = at(&components, 0, false)?;
    let script = at(&components, 1, false)?;
    let region = at(&components, 2, false)?;
    let full = join(&[&language, &script, &region])?;
    if !combinations {
        return Ok(binary(full));
    }
    let mut seen = HashSet::new();
    let mut result = Zval::new_array();
    for (index, value) in [
        full,
        join(&[&language, &script])?,
        join(&[&language, &region])?,
        bytes(&language)?.to_vec(),
    ]
    .into_iter()
    .enumerate()
    {
        if seen.insert(value.clone()) {
            crate::listener_array(&mut result)?.insert(index as i64, binary(value))?;
        }
    }
    Ok(result)
}

#[php_function]
pub fn symfony_rust_request_languages(calls: &ZendHashTable) -> PhpResult<Zval> {
    if !cb(calls, "read", vec![])?.is_null() {
        return cb(calls, "read", vec![]);
    }
    let languages = copy(&cb(calls, "parse", vec![])?);
    cb(calls, "clear", vec![])?;
    pending_exception()?;
    let mut item = Zval::null();
    for (_, value) in array(&languages)?.iter() {
        drop(std::mem::replace(&mut item, copy(value)));
        pending_exception()?;
        let language = copy(&item.call_method("getValue", vec![])?);
        let language = cb(calls, "format", vec![&language])?;
        cb(calls, "append", vec![&language])?;
        pending_exception()?;
    }
    cb(calls, "unique", vec![])?;
    pending_exception()?;
    cb(calls, "read", vec![])
}

#[php_function]
pub fn symfony_rust_request_preferred_language(
    request: &Zval,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let languages = copy(&request.call_method("getLanguages", vec![])?);
    if !cb(calls, "available", vec![])?.coerce_to_bool() {
        return at(&languages, 0, true);
    }
    cb(calls, "map", vec![])?;
    pending_exception()?;
    if !languages.coerce_to_bool() {
        return cb(calls, "first", vec![]);
    }
    let combinations = cb(calls, "combinations", vec![&languages])?;
    let locales = cb(calls, "locales", vec![])?;
    for (_, combination) in array(&combinations)?.iter() {
        let combination = bytes(combination)?;
        for (_, locale) in array(&locales)?.iter() {
            let value = bytes(locale)?;
            if value == combination
                || value
                    .strip_prefix(combination)
                    .is_some_and(|suffix| suffix.starts_with(b"_"))
            {
                return Ok(copy(locale));
            }
        }
    }
    cb(calls, "first", vec![])
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_request_language_components))
        .function(wrap_function!(symfony_rust_request_locale))
        .function(wrap_function!(symfony_rust_request_languages))
        .function(wrap_function!(symfony_rust_request_preferred_language))
}
