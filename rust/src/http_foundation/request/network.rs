use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb, text};
use crate::registry::{array, copy, pending_exception};
use crate::subscriber::read;
use crate::values::CheckedCall;

fn first(value: &Zval) -> PhpResult<Zval> {
    read(value, 0_i64.into_zval(false)?, false)
}

fn bytes(value: &Zval) -> PhpResult<&[u8]> {
    value
        .dereference()
        .zend_str()
        .map(|value| value.as_bytes())
        .ok_or_else(|| PhpException::from("Expected a network header string."))
}

fn binary(value: Vec<u8>) -> Zval {
    let mut result = Zval::null();
    result.set_binary(value);
    result
}

#[php_function]
pub fn symfony_rust_request_secure(calls: &ZendHashTable) -> PhpResult<bool> {
    if cb(calls, "trusted", vec![])?.coerce_to_bool() {
        let proto = copy(&cb(calls, "proto", vec![])?);
        if proto.coerce_to_bool() {
            let proto = bytes(&first(&proto)?)?.to_ascii_lowercase();
            return Ok(matches!(proto.as_slice(), b"https" | b"on" | b"ssl" | b"1"));
        }
    }
    let https = copy(&cb(calls, "https", vec![])?);
    let secure = https.coerce_to_bool()
        && (!https.is_string() || !bytes(&https)?.eq_ignore_ascii_case(b"off"));
    drop(https);
    pending_exception()?;
    Ok(secure)
}

#[php_function]
pub fn symfony_rust_request_scheme(request: &Zval) -> PhpResult<Zval> {
    text(
        if request.call_method("isSecure", vec![])?.coerce_to_bool() {
            "https"
        } else {
            "http"
        },
    )
}

#[php_function]
pub fn symfony_rust_request_port(calls: &ZendHashTable) -> PhpResult<Zval> {
    let mut host = Zval::null();
    if cb(calls, "trusted", vec![])?.coerce_to_bool() {
        host = copy(&cb(calls, "port", vec![])?);
    }
    if host.coerce_to_bool() {
        host = copy(&first(&host)?);
    } else {
        if cb(calls, "trusted", vec![])?.coerce_to_bool() {
            host = copy(&cb(calls, "forwarded_host", vec![])?);
        }
        if host.coerce_to_bool() {
            host = copy(&first(&host)?);
        } else {
            host = copy(&cb(calls, "host", vec![])?);
            if !host.coerce_to_bool() {
                return cb(calls, "server", vec![]);
            }
        }
    }
    let bracketed = first(&host)?.is_identical(&text("[")?);
    let raw = bytes(&host)?;
    let position = if bracketed {
        let close = raw.iter().rposition(|byte| *byte == b']').unwrap_or(0);
        raw[close..]
            .iter()
            .position(|byte| *byte == b':')
            .map(|index| close + index)
    } else {
        raw.iter().rposition(|byte| *byte == b':')
    };
    if let Some(position) = position {
        let port = binary(raw[position + 1..].to_vec());
        if port.coerce_to_bool() {
            return cb(calls, "integer", vec![&port]);
        }
    }
    Ok(if cb(calls, "scheme", vec![])?.str() == Some("https") {
        443_i64
    } else {
        80_i64
    }
    .into_zval(false)?)
}

#[php_function]
pub fn symfony_rust_request_host(calls: &ZendHashTable) -> PhpResult<Zval> {
    let mut host = Zval::null();
    if cb(calls, "trusted", vec![])?.coerce_to_bool() {
        host = copy(&cb(calls, "forwarded", vec![])?);
    }
    if host.coerce_to_bool() {
        host = copy(&first(&host)?);
    } else {
        host = copy(&cb(calls, "host", vec![])?);
        if !host.coerce_to_bool() {
            host = copy(&cb(calls, "name", vec![])?);
            if !host.coerce_to_bool() {
                host = copy(&cb(calls, "address", vec![])?);
            }
        }
    }
    let trimmed = builtin("trim", vec![&host])?;
    let mut normalized = bytes(&trimmed)?.to_ascii_lowercase();
    if let Some(index) = normalized.iter().rposition(|byte| !byte.is_ascii_digit())
        && normalized[index] == b':'
        && index + 1 < normalized.len()
    {
        normalized.truncate(index);
    }
    let normalized = binary(normalized);
    drop(host);
    pending_exception()?;
    let host = normalized;
    if host.coerce_to_bool() && !cb(calls, "validate", vec![&host])?.coerce_to_bool() {
        if !cb(calls, "valid", vec![])?.coerce_to_bool() {
            return text("");
        }
        cb(calls, "invalidate", vec![])?;
        return cb(calls, "invalid", vec![&host]);
    }
    if cb(calls, "literals", vec![])?.coerce_to_bool()
        || cb(calls, "regexps", vec![])?.coerce_to_bool()
    {
        if cb(calls, "deprecated", vec![])?.coerce_to_bool() {
            cb(calls, "deprecate", vec![])?;
        }
        if cb(calls, "literal", vec![&host])?.coerce_to_bool() {
            return Ok(host);
        }
        let regexps = copy(&cb(calls, "regexps", vec![])?);
        for (_, regexp) in array(&regexps)?.iter() {
            if builtin("preg_match", vec![regexp, &host])?.coerce_to_bool() {
                return Ok(host);
            }
        }
        if !cb(calls, "valid", vec![])?.coerce_to_bool() {
            return text("");
        }
        cb(calls, "invalidate", vec![])?;
        return cb(calls, "untrusted", vec![&host]);
    }
    Ok(host)
}

#[php_function]
pub fn symfony_rust_request_http_host(request: &Zval, compare: &Zval) -> PhpResult<Zval> {
    let scheme = copy(&request.call_method("getScheme", vec![])?);
    let port = copy(&request.call_method("getPort", vec![])?);
    let standard = (scheme.str() == Some("http")
        && compare.try_call(vec![&80_i64, &port])?.coerce_to_bool())
        || (scheme.str() == Some("https")
            && compare.try_call(vec![&443_i64, &port])?.coerce_to_bool());
    let host = request.call_method("getHost", vec![])?;
    if standard {
        return Ok(host);
    }
    builtin("sprintf", vec![&"%s:%s", &host, &port])
}

#[php_function]
pub fn symfony_rust_request_protocol(calls: &ZendHashTable) -> PhpResult<Zval> {
    if cb(calls, "trusted", vec![])?.coerce_to_bool() {
        let matches = cb(calls, "via", vec![])?;
        if matches.coerce_to_bool() {
            return builtin(
                "sprintf",
                vec![&"HTTP/%s", &read(&matches, 2_i64.into_zval(false)?, false)?],
            );
        }
    }
    cb(calls, "server", vec![])
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_request_secure))
        .function(wrap_function!(symfony_rust_request_scheme))
        .function(wrap_function!(symfony_rust_request_port))
        .function(wrap_function!(symfony_rust_request_host))
        .function(wrap_function!(symfony_rust_request_http_host))
        .function(wrap_function!(symfony_rust_request_protocol))
}
