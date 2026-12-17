use super::{builtin, cached_global, cb, group, truth};
use crate::registry::{array, copy, key_value, pending_exception};
use crate::values::Property;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

#[php_function]
#[php(sensitive(regexp))]
pub fn symfony_rust_matcher_pattern(regexp: &Zval, host: bool) -> PhpResult<Zval> {
    let source = regexp
        .dereference()
        .zend_str()
        .ok_or_else(|| PhpException::from("Expected a request matcher pattern."))?
        .as_bytes();
    // Router paths and attributes treat newlines as ordinary characters.
    let suffix: &[u8] = if host { b"}i" } else { b"}sD" };
    let mut bytes = Vec::with_capacity(source.len() + 1 + suffix.len());
    bytes.push(b'{');
    bytes.extend_from_slice(source);
    bytes.extend_from_slice(suffix);
    let mut result = Zval::null();
    result.set_binary(bytes);
    Ok(result)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_matcher_attributes(slots: &ZendHashTable) -> PhpResult<bool> {
    let owned = group(slots, 0)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let source = state
        .get(0)
        .ok_or_else(|| PhpException::from("Missing attribute patterns."))?;
    let mut regexp = Property::at(state, 1)?;
    let mut attribute = Property::at(state, 2)?;
    for (key, value) in array(source)?.iter() {
        regexp.set(copy(value))?;
        let key = key_value(key)?;
        attribute.set(copy(&cb(calls, "get", vec![&key])?))?;
        pending_exception()?;
        if !attribute.value().dereference().is_string() {
            return Ok(false);
        }

        // Resolve preg_match before any user conversion of the current rule.
        if !cached_global(slots, "preg_match")? {
            if !truth(calls, "compare")? {
                return Ok(false);
            }
            continue;
        }
        let pattern = if regexp.value().dereference().is_string() {
            symfony_rust_matcher_pattern(regexp.value(), false)?
        } else {
            symfony_rust_matcher_pattern(&cb(calls, "cast", vec![])?, false)?
        };
        let subject = copy(attribute.value());
        let matched = builtin("preg_match", vec![&pattern, &subject])?;
        pending_exception()?;
        if !matched.coerce_to_bool() {
            return Ok(false);
        }
    }
    Ok(true)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_matcher_context(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = group(slots, 0)?;
    let state = array(&owned)?;
    let request = state
        .get("request")
        .ok_or_else(|| PhpException::from("Missing expression request."))?;
    let object = request
        .dereference()
        .object()
        .ok_or_else(|| PhpException::from("Expected an expression request."))?;
    let read = |method| -> PhpResult<Zval> {
        let value = object.try_call_method(method, vec![])?;
        pending_exception()?;
        Ok(copy(&value))
    };
    let mut context = Zval::new_array();
    let values = crate::listener_array(&mut context)?;
    values.insert("request", copy(request))?;
    values.insert("method", read("getMethod")?)?;
    values.insert("path", copy(&cb(state, "path", vec![request])?))?;
    values.insert("host", read("getHost")?)?;
    values.insert("ip", read("getClientIp")?)?;
    values.insert("attributes", copy(&cb(state, "attributes", vec![request])?))?;
    pending_exception()?;
    Ok(context)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_matcher_pattern))
        .function(wrap_function!(symfony_rust_matcher_attributes))
        .function(wrap_function!(symfony_rust_matcher_context))
}
