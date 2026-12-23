mod address;
mod cache;
pub(super) mod policy;
mod subnet;

use super::headers::cb;
use crate::registry::{array, copy, pending_exception};
use crate::values::Property;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

const MAPPED: &[u8] = b"\0\0\0\0\0\0\0\0\0\0\xff\xff";

fn bytes(value: &Zval) -> PhpResult<&[u8]> {
    value
        .dereference()
        .zend_str()
        .map(|value| value.as_bytes())
        .ok_or_else(|| PhpException::from("Expected an IP byte string."))
}
fn binary(value: Vec<u8>) -> Zval {
    let mut result = Zval::null();
    result.set_binary(value);
    result
}
fn perform(calls: &ZendHashTable, name: &str) -> PhpResult {
    cb(calls, name, vec![])?;
    pending_exception()
}
fn test(calls: &ZendHashTable, name: &str) -> PhpResult<bool> {
    let result = cb(calls, name, vec![])?.coerce_to_bool();
    pending_exception()?;
    Ok(result)
}

#[php_function]
pub fn symfony_rust_ip_check(
    request: &Zval,
    ranges: &Zval,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult<bool> {
    let ipv6 = bytes(request)?.iter().filter(|byte| **byte == b':').count() > 1;
    let mut embedded = Zval::null();
    if ipv6 && test(calls, "valid6")? {
        let packed = cb(calls, "pack", vec![])?;
        if packed.dereference().bool() != Some(false) {
            let packed = bytes(&packed)?;
            if packed.len() == 16 && packed.starts_with(MAPPED) {
                embedded = cb(calls, "render", vec![&binary(packed[12..].to_vec())])?;
            }
        }
    }
    let mut ranges = copy(ranges);
    if ranges.array().is_none() {
        let value = ranges;
        ranges = Zval::new_array();
        crate::listener_array(&mut ranges)?.push(value)?;
    }
    let mut current = Property::at(slots, 0)?;
    for (_, value) in array(&ranges)?.iter() {
        current.set(copy(value))?;
        if test(calls, if ipv6 { "check6" } else { "check4" })? {
            return Ok(true);
        }
        if !embedded.is_null() && !test(calls, "colon")? {
            let matched = cb(calls, "mapped", vec![&embedded])?.coerce_to_bool();
            pending_exception()?;
            if matched {
                return Ok(true);
            }
        }
    }
    Ok(false)
}

#[php_function]
pub fn symfony_rust_ip_private(request: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    if !test(calls, "valid")? {
        perform(calls, "invalid")?;
    }
    let embedded = cb(calls, "embedded", vec![])?;
    cb(
        calls,
        "check",
        vec![if embedded.dereference().is_null() {
            request
        } else {
            &embedded
        }],
    )
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    let module = module
        .function(wrap_function!(symfony_rust_ip_check))
        .function(wrap_function!(symfony_rust_ip_private));
    subnet::register(address::register(cache::register(policy::register(module))))
}
