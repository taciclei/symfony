use super::{array, binary, builtin, bytes, cb, copy, key_value, pending_exception, put};
use crate::values::Property;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

fn before_nul(value: &[u8]) -> &[u8] {
    &value[..value
        .iter()
        .position(|byte| *byte == 0)
        .unwrap_or(value.len())]
}
fn hex(output: &mut Vec<u8>, value: &[u8]) {
    const DIGITS: &[u8] = b"0123456789abcdef";
    for byte in value {
        output.push(DIGITS[usize::from(byte >> 4)]);
        output.push(DIGITS[usize::from(byte & 15)]);
    }
}

#[php_function]
pub fn symfony_rust_header_utils_query(
    query: &Zval,
    ignore: bool,
    separator: &Zval,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let separator = bytes(separator)?;
    if separator.is_empty() {
        cb(calls, "empty_separator", vec![])?;
        pending_exception()?;
        return Ok(Zval::new_array());
    }
    let parsed = Property::at(slots, 0)?;
    let mut key = Property::at(slots, 1)?;
    let mut value = Property::at(slots, 2)?;
    let mut result = Property::at(slots, 3)?;
    let mut encoded = Vec::new();
    let mut remaining = bytes(query)?;
    let mut first = true;
    loop {
        let offset = remaining
            .windows(separator.len())
            .position(|window| window == separator);
        let segment = before_nul(&remaining[..offset.unwrap_or(remaining.len())]);
        let (name, tail) = match segment.iter().position(|byte| *byte == b'=') {
            Some(index) => (&segment[..index], &segment[index..]),
            None => (segment, b"".as_slice()),
        };
        let name = cb(calls, "decode", vec![&binary(name.to_vec())])?;
        let name = before_nul(bytes(&name)?);
        let name = &name[name
            .iter()
            .position(|byte| *byte != b' ')
            .unwrap_or(name.len())..];
        if ignore {
            let decoded = cb(
                calls,
                "decode",
                vec![&binary(tail.get(1..).unwrap_or_default().to_vec())],
            )?;
            cb(calls, "append", vec![&binary(name.to_vec()), &decoded])?;
            pending_exception()?;
        } else {
            if first {
                first = false;
            } else {
                encoded.push(b'&');
            }
            if let Some(index) = name.iter().position(|byte| *byte == b'[') {
                hex(&mut encoded, &name[..index]);
                encoded.extend_from_slice(bytes(&cb(
                    calls,
                    "encode",
                    vec![&binary(name[index..].to_vec())],
                )?)?);
            } else {
                hex(&mut encoded, name);
            }
            for byte in tail {
                if *byte == b'&' {
                    encoded.extend_from_slice(b"%26");
                } else {
                    encoded.push(*byte);
                }
            }
        }
        match offset {
            Some(index) => remaining = &remaining[index + separator.len()..],
            None => break,
        }
    }
    if ignore {
        return Ok(copy(parsed.value()));
    }
    cb(calls, "parse", vec![&binary(encoded)])?;
    pending_exception()?;
    let snapshot = copy(parsed.value());
    for (name, item) in array(&snapshot)?.iter() {
        value.set(copy(item))?;
        key.set(key_value(name)?)?;
        let name = builtin("strval", vec![key.value()])?;
        let name = bytes(&name)?;
        let decoded = if let Some(index) = name.iter().position(|byte| *byte == b'_') {
            let prefix = cb(calls, "unhex", vec![&binary(name[..index].to_vec())])?;
            let mut decoded = bytes(&builtin("strval", vec![&prefix])?)?.to_vec();
            decoded.push(b'[');
            decoded.extend_from_slice(&name[index + 1..]);
            binary(decoded)
        } else {
            cb(calls, "unhex", vec![key.value()])?
        };
        put(result.value_mut(), &decoded, value.value())?;
    }
    Ok(copy(result.value()))
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_header_utils_query))
}
