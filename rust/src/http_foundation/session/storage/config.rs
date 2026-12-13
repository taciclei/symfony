use super::{active, calls, perform, test};
use crate::http_foundation::headers::cb;
use crate::registry::{array, copy, key, key_value, pending_exception};
use crate::values::{Property, assign_key};
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

const OPTIONS: [&str; 16] = [
    "cache_expire",
    "cache_limiter",
    "cookie_domain",
    "cookie_httponly",
    "cookie_lifetime",
    "cookie_path",
    "cookie_secure",
    "cookie_samesite",
    "gc_divisor",
    "gc_maxlifetime",
    "gc_probability",
    "lazy_write",
    "name",
    "serialize_handler",
    "use_strict_mode",
    "use_cookies",
];

fn text(value: &Zval, expected: &[u8]) -> bool {
    value
        .dereference()
        .zend_str()
        .is_some_and(|value| value.as_bytes() == expected)
}

fn present(valid: &Property, name: &Property, calls: &ZendHashTable) -> PhpResult<bool> {
    if let Some(valid) = valid.value().dereference().array() {
        return Ok(valid
            .get(key(name.value().dereference())?)
            .is_some_and(|value| !value.dereference().is_null()));
    }
    test(calls, "present")
}

fn directive(name: &Zval) -> PhpResult<Zval> {
    let name = name.dereference();
    let mut output = b"session.".to_vec();
    if let Some(index) = name.long() {
        output.extend_from_slice(index.to_string().as_bytes());
    } else {
        output.extend_from_slice(
            name.zend_str()
                .ok_or_else(|| PhpException::from("Expected a session option key."))?
                .as_bytes(),
        );
    }
    let mut result = Zval::null();
    result.set_binary(output);
    Ok(result)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_config_storage_construct(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let mut options = Property::at(slots, 1)?;
    for (name, value) in [
        ("cache_limiter", "".into_zval(false)?),
        ("cache_expire", 0_i64.into_zval(false)?),
        ("use_cookies", 1_i64.into_zval(false)?),
        ("lazy_write", 1_i64.into_zval(false)?),
        ("use_strict_mode", 1_i64.into_zval(false)?),
    ] {
        if array(options.value().dereference())?.get(name).is_none() {
            assign_key(options.value_mut(), &name.into_zval(false)?, &value)?;
        }
    }
    if !test(calls, "registered")? {
        perform(calls, "shutdown")?;
        perform(calls, "mark")?;
    }
    perform(calls, "metadata")?;
    perform(calls, "options")?;
    perform(calls, "handler")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_config_storage_options(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if test(calls, "headers")? || active(calls)? {
        return Ok(());
    }
    let state = copy(Property::at(slots, 1)?.value());
    let state = array(&state)?;
    let mut valid = Property::at(state, 0)?;
    let mut name = Property::at(state, 1)?;
    let mut value = Property::at(state, 2)?;
    let mut output = Property::at(state, 3)?;
    let mut names = Zval::new_array();
    for name in OPTIONS {
        crate::listener_array(&mut names)?.push(name)?;
    }
    valid.set(copy(&cb(calls, "valid", vec![&names])?))?;
    let options = cb(calls, "options", vec![])?;
    for (index, item) in array(&options)?.iter() {
        value.set(copy(item))?;
        name.set(key_value(index)?)?;
        if present(&valid, &name, calls)?
            && !(text(name.value(), b"cookie_secure") && text(value.value(), b"auto"))
        {
            output.set(directive(name.value())?)?;
            perform(calls, "write")?;
        }
    }
    drop(options);
    pending_exception()
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_config_storage_handler(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if !test(calls, "proxy")? && test(calls, "interface")? {
        perform(calls, "wrap")?;
    } else if !test(calls, "proxy")? {
        perform(calls, "default")?;
    }
    perform(calls, "publish")?;
    if test(calls, "headers")? || active(calls)? {
        return Ok(());
    }
    if test(calls, "current_proxy")? {
        perform(calls, "register")?;
    }
    Ok(())
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_config_storage_construct))
        .function(wrap_function!(symfony_rust_config_storage_options))
        .function(wrap_function!(symfony_rust_config_storage_handler))
}
