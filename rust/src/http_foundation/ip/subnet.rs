use super::super::headers::cb;
use super::native::{self, Host};
use super::{binary, bytes, perform, test};
use crate::registry::pending_exception;
use crate::values::Property;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

fn key(request: &Zval, ip: &Zval, protocol: &[u8]) -> PhpResult<Zval> {
    let mut key = bytes(request)?.to_vec();
    key.push(b'-');
    key.extend_from_slice(bytes(ip)?);
    key.extend_from_slice(protocol);
    Ok(binary(key))
}
fn store(calls: &ZendHashTable, key: &Zval, result: bool) -> PhpResult<Zval> {
    cb(calls, "store", vec![key, &result])
}
pub(super) fn prefix(value: &[u8], limit: u16) -> Option<u16> {
    if value.is_empty() || !value.iter().all(u8::is_ascii_digit) {
        return None;
    }
    let mut result = 0_u16;
    for digit in value {
        result = result
            .checked_mul(10)?
            .checked_add(u16::from(digit - b'0'))?;
        if result > limit {
            return None;
        }
    }
    Some(result)
}
pub(super) fn split(ip: &[u8]) -> (&[u8], Option<&[u8]>) {
    ip.iter()
        .position(|byte| *byte == b'/')
        .map_or((ip, None), |index| (&ip[..index], Some(&ip[index + 1..])))
}
fn bits(value: &Zval) -> PhpResult<String> {
    let value = value.dereference();
    let number = if value.bool() == Some(false) {
        0
    } else {
        value
            .long()
            .ok_or_else(|| PhpException::from("Expected a packed IPv4 integer."))?
    };
    Ok(format!("{:032b}", number as u64))
}

#[php_function]
pub fn symfony_rust_ip_check_4(
    request: &Zval,
    ip: &Zval,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    if let Some(host) = Host::v4(bytes(request)?)
        && host.codecs()
        && let Some(matched) = native::check(host, bytes(request)?, ip)
    {
        let mut result = Zval::null();
        result.set_bool(matched);
        return Ok(result);
    }
    let key = key(request, ip, b"-v4")?;
    let cached = cb(calls, "cached", vec![&key])?;
    if !cached.dereference().is_null() {
        return Ok(cached);
    }
    if !cb(calls, "valid", vec![request])?.coerce_to_bool() {
        return store(calls, &key, false);
    }
    let (address, mask) = split(bytes(ip)?);
    let address = binary(address.to_vec());
    let length = if let Some(mask) = mask {
        if mask == b"0" {
            let valid = cb(calls, "valid", vec![&address])?.dereference().bool() != Some(false);
            return store(calls, &key, valid);
        }
        let Some(length) = prefix(mask, 32) else {
            return store(calls, &key, false);
        };
        length
    } else {
        32
    };
    if cb(calls, "number", vec![&address])?.dereference().bool() == Some(false) {
        return store(calls, &key, false);
    }
    let request = bits(&cb(calls, "number", vec![request])?)?;
    let address = bits(&cb(calls, "number", vec![&address])?)?;
    store(
        calls,
        &key,
        request.as_bytes()[..usize::from(length)] == address.as_bytes()[..usize::from(length)],
    )
}

fn masked(
    value: &Property,
    index: i64,
    mask: i64,
    calls: &ZendHashTable,
    callback: &str,
) -> PhpResult<i64> {
    if let Some(word) = value
        .value()
        .dereference()
        .array()
        .and_then(|array| array.get_index(index))
        .and_then(|value| value.dereference().long())
    {
        return Ok(word & mask);
    }
    cb(calls, callback, vec![&index, &mask])?
        .long()
        .ok_or_else(|| PhpException::from("Expected an IPv6 mask result."))
}

#[php_function]
pub fn symfony_rust_ip_check_6(
    request: &Zval,
    ip: &Zval,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let key = key(request, ip, b"-v6")?;
    let cached = cb(calls, "cached", vec![&key])?;
    if !cached.dereference().is_null() {
        return Ok(cached);
    }
    if !test(calls, "sockets")? && !test(calls, "loopback")? {
        perform(calls, "unsupported")?;
    }
    if !cb(calls, "valid", vec![request])?.coerce_to_bool() {
        return store(calls, &key, false);
    }
    let address_words = Property::at(slots, 0)?;
    let request_words = Property::at(slots, 1)?;
    let (address, mask) = split(bytes(ip)?);
    let address = binary(address.to_vec());
    if !cb(calls, "valid", vec![&address])?.coerce_to_bool() {
        return store(calls, &key, false);
    }
    let length = if let Some(mask) = mask {
        if mask == b"0" {
            let matched = cb(calls, "zero", vec![&address])?.coerce_to_bool();
            pending_exception()?;
            return store(calls, &key, matched);
        }
        let Some(length) = prefix(mask, 128).filter(|value| *value > 0) else {
            return store(calls, &key, false);
        };
        length
    } else {
        128
    };
    cb(calls, "address", vec![&address])?;
    pending_exception()?;
    perform(calls, "request")?;
    if !address_words.value().coerce_to_bool() || !request_words.value().coerce_to_bool() {
        return store(calls, &key, false);
    }
    for offset in 0..length.div_ceil(16) {
        let left = (length - 16 * offset).min(16);
        let mask = i64::from(!(0xffff_u32 >> left) & 0xffff);
        let index = i64::from(offset) + 1;
        let address = masked(&address_words, index, mask, calls, "address_mask")?;
        let request = masked(&request_words, index, mask, calls, "request_mask")?;
        if address != request {
            return store(calls, &key, false);
        }
    }
    store(calls, &key, true)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_ip_check_4))
        .function(wrap_function!(symfony_rust_ip_check_6))
}
