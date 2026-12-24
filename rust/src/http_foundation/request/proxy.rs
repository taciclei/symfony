use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ArrayKey, ZendHashTable, Zval};

use super::super::headers::{builtin, cb, text};
use crate::registry::{array, copy, key_value, pending_exception};
use crate::subscriber::read;
use crate::values::{call_closure, visit};

const FORWARDED: i64 = 1;
const PORT: i64 = 16;

fn header(kind: i64) -> PhpResult<&'static str> {
    match kind {
        1 => Ok("FORWARDED"),
        2 => Ok("X_FORWARDED_FOR"),
        4 => Ok("X_FORWARDED_HOST"),
        8 => Ok("X_FORWARDED_PROTO"),
        16 => Ok("X_FORWARDED_PORT"),
        32 => Ok("X_FORWARDED_PREFIX"),
        _ => Err(PhpException::from("Unknown trusted header type.")),
    }
}

fn bytes(value: &Zval) -> PhpResult<&[u8]> {
    value
        .dereference()
        .zend_str()
        .map(|value| value.as_bytes())
        .ok_or_else(|| PhpException::from("Expected a proxy header string."))
}

// HeaderUtils::combine returns true for a parameter without "=". PHP
// converts it to "1" only for string operations. The filter still receives
// the original value and decides whether it belongs in the address chain.
pub(super) fn parameter_bytes(value: &Zval) -> PhpResult<&[u8]> {
    if value.dereference().bool() == Some(true) {
        return Ok(b"1");
    }
    bytes(value)
}

fn binary(value: Vec<u8>) -> Zval {
    let mut result = Zval::null();
    result.set_binary(value);
    result
}

fn list(values: Vec<Zval>) -> PhpResult<Zval> {
    let mut result = Zval::new_array();
    for value in values {
        crate::listener_array(&mut result)?.push(value)?;
    }
    Ok(result)
}

enum ProxyUpdate {
    Remote(Zval),
    Private(Zval),
    Done,
}

fn proxy_call(calls: &ZendHashTable, name: &str) -> PhpResult<Zval> {
    if let Some(callback) = calls.get(name)
        && let Some(result) = call_closure(callback, [])?
    {
        return Ok(result);
    }
    cb(calls, name, vec![])
}

// Compare only string values, as in a strict array_search. A remote
// address is handled first. Among private ranges, PRIVATE_SUBNETS wins
// even if private_ranges occurs earlier. Own only the selected key.
fn proxy_update(calls: &ZendHashTable, find_remote: bool) -> PhpResult<ProxyUpdate> {
    let values = proxy_call(calls, "read")?;
    let mut remote = None;
    let mut private = None;
    let mut fallback = None;
    visit(array(&values)?, |entry| {
        let Some(value) = entry.value.dereference().zend_str() else {
            return true;
        };
        let key = || {
            entry
                .key
                .map_or(ArrayKey::Long(entry.index as i64), ArrayKey::ZendString)
        };
        match value.as_bytes() {
            b"REMOTE_ADDR" if find_remote => {
                remote = Some(key());
                return false;
            }
            b"PRIVATE_SUBNETS" if private.is_none() => {
                private = Some(key());
                return find_remote;
            }
            b"private_ranges" if fallback.is_none() => fallback = Some(key()),
            _ => {}
        }
        true
    });
    if let Some(remote) = remote {
        return Ok(ProxyUpdate::Remote(key_value(remote)?));
    }
    match private.or(fallback) {
        Some(key) => Ok(ProxyUpdate::Private(key_value(key)?)),
        None => Ok(ProxyUpdate::Done),
    }
}

#[php_function]
pub fn symfony_rust_request_proxies(calls: &ZendHashTable) -> PhpResult {
    let mut update = proxy_update(calls, true)?;
    if let ProxyUpdate::Remote(remote) = update {
        if proxy_call(calls, "remote_isset")?.coerce_to_bool() {
            cb(calls, "remote", vec![&remote])?;
        } else {
            cb(calls, "remove", vec![&remote])?;
            proxy_call(calls, "reindex")?;
        }
        // A write through a reference can change another entry, and
        // array_values() can replace every key. Search the resulting list.
        update = proxy_update(calls, false)?;
    }
    if let ProxyUpdate::Private(private) = update {
        cb(calls, "remove", vec![&private])?;
        proxy_call(calls, "expand")?;
    }
    proxy_call(calls, "publish")?;
    pending_exception()?;
    proxy_call(calls, "mask")?;
    pending_exception()
}

#[php_function]
pub fn symfony_rust_request_subrequest_mask(calls: &ZendHashTable) -> PhpResult<Zval> {
    if !copy(&cb(calls, "remote", vec![])?).is_identical(&text("127.0.0.1")?)
        || !cb(calls, "has", vec![])?.coerce_to_bool()
    {
        return Ok(Zval::null());
    }
    cb(calls, "mask", vec![])
}

#[php_function]
pub fn symfony_rust_request_from_proxy(calls: &ZendHashTable) -> PhpResult<bool> {
    Ok(!cb(calls, "subrequest", vec![])?.is_null()
        || (cb(calls, "configured", vec![])?.coerce_to_bool()
            && cb(calls, "check", vec![])?.coerce_to_bool()))
}

#[php_function]
pub fn symfony_rust_request_client_ips(calls: &ZendHashTable) -> PhpResult<Zval> {
    let ip = copy(&cb(calls, "remote", vec![])?);
    if cb(calls, "trusted", vec![])?.coerce_to_bool() {
        let values = cb(calls, "values", vec![&ip])?;
        if values.coerce_to_bool() {
            return Ok(values);
        }
    }
    list(vec![ip])
}

#[php_function]
pub fn symfony_rust_request_filter_ips(
    ips: &Zval,
    ip: &Zval,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    if !ips.coerce_to_bool() {
        return Ok(Zval::new_array());
    }
    let mut chain = copy(ips);
    crate::listener_array(&mut chain)?.push(copy(ip))?;
    let mut accepted = Vec::new();
    let mut first_trusted = None;
    for (_, value) in array(&chain)?.iter() {
        let value = copy(value);
        let raw = parameter_bytes(&value)?;
        let normalized = if raw.starts_with(b"[") {
            // PHP uses false - 1 as the length when the closing bracket is absent.
            let end = raw[1..]
                .iter()
                .position(|b| *b == b']')
                .map_or(raw.len().saturating_sub(1), |index| index + 1);
            binary(raw[1..end.max(1)].to_vec())
        } else if raw
            .iter()
            .position(|b| *b == b'.')
            .is_some_and(|index| index > 0)
            && raw.iter().filter(|b| **b == b':').count() == 1
        {
            binary(raw[..raw.iter().position(|b| *b == b':').unwrap_or(0)].to_vec())
        } else {
            value
        };
        if !cb(calls, "valid", vec![&normalized])?.coerce_to_bool() {
            continue;
        }
        if cb(calls, "check", vec![&normalized])?.coerce_to_bool()
            || (normalized.str() == Some("127.0.0.1")
                && !cb(calls, "subrequest", vec![])?.is_null())
        {
            if first_trusted.is_none() {
                first_trusted = Some(normalized);
            }
        } else {
            accepted.push(normalized);
        }
    }
    if accepted.is_empty() {
        list(vec![first_trusted.unwrap_or_else(Zval::null)])
    } else {
        accepted.reverse();
        list(accepted)
    }
}

#[php_function]
pub fn symfony_rust_request_trusted_values(
    kind: i64,
    ip: &Zval,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let name = header(kind)?;
    let mut key = kind.to_string().into_bytes();
    key.push(0);
    if cb(calls, "mask", vec![])?.long().unwrap_or(0) & kind != 0 {
        let value = cb(calls, "get", vec![&name])?;
        if !value.dereference().is_null() {
            key.extend_from_slice(bytes(&value)?);
        }
    }
    key.push(0);
    if !ip.is_null() {
        key.extend_from_slice(bytes(ip)?);
    }
    key.push(0);
    let forwarded = cb(calls, "get", vec![&"FORWARDED"])?;
    if !forwarded.dereference().is_null() {
        key.extend_from_slice(bytes(&forwarded)?);
    }
    drop(forwarded);
    let key = binary(key);
    if cb(calls, "cached", vec![&key])?.coerce_to_bool() {
        return cb(calls, "read", vec![&key]);
    }
    let subrequest = cb(calls, "subrequest", vec![])?;
    let mask = if subrequest.is_null() {
        cb(calls, "mask", vec![])?
    } else {
        subrequest
    };
    let mask = mask.long().unwrap_or(0);
    let mut client = Zval::new_array();
    let mut forwarded = Zval::new_array();
    if mask & kind != 0 && cb(calls, "has", vec![&name])?.coerce_to_bool() {
        let values = builtin("explode", vec![&",", &cb(calls, "get", vec![&name])?])?;
        for (_, value) in array(&values)?.iter() {
            let value = builtin("trim", vec![value])?;
            let mut item = if kind == PORT {
                b"0.0.0.0:".to_vec()
            } else {
                Vec::new()
            };
            item.extend_from_slice(bytes(&value)?);
            crate::listener_array(&mut client)?.push(binary(item))?;
        }
    }
    let param = match kind {
        2 => Some("for"),
        4 | 16 => Some("host"),
        8 => Some("proto"),
        _ => None,
    };
    if mask & FORWARDED != 0
        && let Some(param) = param
        && cb(calls, "has", vec![&"FORWARDED"])?.coerce_to_bool()
    {
        let parts = cb(calls, "split", vec![&cb(calls, "get", vec![&"FORWARDED"])?])?;
        for (_, part) in array(&parts)?.iter() {
            let combined = cb(calls, "combine", vec![part])?;
            let mut value = copy(&read(&combined, text(param)?, true)?);
            if value.is_null() {
                continue;
            }
            if kind == PORT {
                let raw = parameter_bytes(&value)?;
                let colon = raw.iter().rposition(|b| *b == b':');
                value = if raw.ends_with(b"]") || colon.is_none() {
                    if cb(calls, "secure", vec![])?.coerce_to_bool() {
                        text(":443")?
                    } else {
                        text(":80")?
                    }
                } else {
                    binary(raw[colon.unwrap_or(0)..].to_vec())
                };
                let mut port = b"0.0.0.0".to_vec();
                port.extend_from_slice(bytes(&value)?);
                value = binary(port);
            }
            crate::listener_array(&mut forwarded)?.push(value)?;
        }
    }
    if !ip.is_null() {
        client = cb(calls, "filter", vec![&client, ip])?;
        forwarded = cb(calls, "filter", vec![&forwarded, ip])?;
    }
    if forwarded.is_identical(&client) || !client.coerce_to_bool() {
        return cb(calls, "write", vec![&key, &forwarded]);
    }
    if !forwarded.coerce_to_bool() {
        return cb(calls, "write", vec![&key, &client]);
    }
    if !cb(calls, "valid", vec![])?.coerce_to_bool() {
        let fallback = if ip.is_null() {
            Zval::new_array()
        } else {
            list(vec![text("0.0.0.0")?, copy(ip)])?
        };
        return cb(calls, "write", vec![&key, &fallback]);
    }
    cb(calls, "invalidate", vec![])?;
    cb(calls, "conflict", vec![&name])
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_request_proxies))
        .function(wrap_function!(symfony_rust_request_subrequest_mask))
        .function(wrap_function!(symfony_rust_request_from_proxy))
        .function(wrap_function!(symfony_rust_request_client_ips))
        .function(wrap_function!(symfony_rust_request_filter_ips))
        .function(wrap_function!(symfony_rust_request_trusted_values))
}
