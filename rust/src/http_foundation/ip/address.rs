use super::super::headers::cb;
use super::{MAPPED, binary, bytes, perform};
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

#[php_function]
pub fn symfony_rust_ip_embedded(ip: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    if !bytes(ip)?.contains(&b':') {
        return Ok(Zval::null());
    }
    let packed = cb(calls, "pack", vec![])?;
    if packed.dereference().bool() == Some(false) {
        return Ok(Zval::null());
    }
    let packed = bytes(&packed)?;
    let host =
        if packed.starts_with(MAPPED) || packed.starts_with(b"\0\x64\xff\x9b\0\0\0\0\0\0\0\0") {
            packed.get(12..).unwrap_or_default().to_vec()
        } else if packed.starts_with(b"\x20\x02") {
            packed
                .get(2..)
                .unwrap_or_default()
                .iter()
                .take(4)
                .copied()
                .collect()
        } else if packed.starts_with(b"\x20\x01\0\0") {
            packed
                .get(12..)
                .unwrap_or_default()
                .iter()
                .map(|byte| !byte)
                .collect()
        } else {
            return Ok(Zval::null());
        };
    let host = cb(calls, "render", vec![&binary(host)])?;
    Ok(if host.coerce_to_bool() {
        host
    } else {
        Zval::null()
    })
}

fn groups(hex: &str) -> String {
    hex.as_bytes()
        .chunks(4)
        .map(|bytes| String::from_utf8_lossy(bytes))
        .collect::<Vec<_>>()
        .join(":")
}

#[php_function]
pub fn symfony_rust_ip_anonymize(
    ip: &Zval,
    v4_bytes: i64,
    v6_bytes: i64,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    if v4_bytes < 0 || v6_bytes < 0 {
        perform(calls, "negative")?;
    }
    if v4_bytes > 4 || v6_bytes > 16 {
        perform(calls, "large")?;
    }
    let mut ip = bytes(ip)?;
    let wrapped = ip.starts_with(b"[") && ip.ends_with(b"]");
    if wrapped {
        ip = &ip[1..ip.len() - 1];
    }
    if let Some(index) = ip.iter().position(|byte| *byte == b'%') {
        ip = &ip[..index];
    }
    let packed = cb(calls, "pack", vec![&binary(ip.to_vec())])?;
    let data = if packed.dereference().bool() == Some(false) {
        &[][..]
    } else {
        bytes(&packed)?
    };
    let v4_bytes = usize::try_from(v4_bytes)
        .ok()
        .filter(|value| *value <= 4)
        .ok_or_else(|| PhpException::from("Invalid IPv4 anonymization width."))?;
    let v6_bytes = usize::try_from(v6_bytes)
        .ok()
        .filter(|value| *value <= 16)
        .ok_or_else(|| PhpException::from("Invalid IPv6 anonymization width."))?;
    let mask = if data.len() == 4 {
        (0..4)
            .map(|index| if index < 4 - v4_bytes { "255" } else { "0" })
            .collect::<Vec<_>>()
            .join(".")
    } else if data.starts_with(MAPPED) || data.starts_with(&[0; 12]) {
        let prefix = if data.starts_with(MAPPED) { "ffff" } else { "" };
        format!(
            "::{}",
            groups(&format!(
                "{}{}{}",
                prefix,
                "ff".repeat(4 - v4_bytes),
                "00".repeat(v4_bytes)
            ))
        )
    } else {
        groups(&format!(
            "{}{}",
            "ff".repeat(16 - v6_bytes),
            "00".repeat(v6_bytes)
        ))
    };
    let mask = cb(calls, "pack", vec![&mask])?;
    let masked = if let (Some(address), Some(mask)) = (
        packed.dereference().zend_str(),
        mask.dereference().zend_str(),
    ) {
        binary(
            address
                .as_bytes()
                .iter()
                .zip(mask.as_bytes())
                .map(|(address, mask)| address & mask)
                .collect(),
        )
    } else {
        cb(calls, "and", vec![&packed, &mask])?
    };
    let result = cb(calls, "render", vec![&masked])?;
    if !wrapped {
        return Ok(result);
    }
    let mut output = vec![b'['];
    output.extend_from_slice(bytes(&cb(calls, "string", vec![&result])?)?);
    output.push(b']');
    Ok(binary(output))
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_ip_embedded))
        .function(wrap_function!(symfony_rust_ip_anonymize))
}
