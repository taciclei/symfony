use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb, text};
use super::proxy::parameter_bytes;
use crate::registry::{array, copy, pending_exception};
use crate::subscriber::read;
use crate::values::CheckedCall;

mod direct;

pub(super) fn secure_value(https: &Zval) -> bool {
    https.coerce_to_bool()
        && !https
            .zend_str()
            .is_some_and(|s| s.as_bytes().eq_ignore_ascii_case(b"off"))
}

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
            let proto = first(&proto)?;
            let proto = parameter_bytes(&proto)?.to_ascii_lowercase();
            return Ok(matches!(proto.as_slice(), b"https" | b"on" | b"ssl" | b"1"));
        }
    }
    let https = copy(&cb(calls, "https", vec![])?);
    let secure = secure_value(&https);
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

fn port_separator(raw: &[u8], bracketed: bool) -> Option<usize> {
    if bracketed {
        let close = raw.iter().rposition(|byte| *byte == b']').unwrap_or(0);
        raw[close..]
            .iter()
            .position(|byte| *byte == b':')
            .map(|index| close + index)
    } else {
        raw.iter().rposition(|byte| *byte == b':')
    }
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
    let raw = parameter_bytes(&host)?;
    let position = port_separator(raw, bracketed);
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
    let stripped = builtin(
        "preg_replace",
        vec![&r"/:\d+$/", &"", &builtin("trim", vec![&host])?],
    )?;
    let normalized = if stripped.is_string() {
        binary(bytes(&stripped)?.to_ascii_lowercase())
    } else {
        builtin("strtolower", vec![&stripped])?
    };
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

#[cfg(test)]
mod tests {
    use super::port_separator;

    #[test]
    fn bracketed_addresses_start_the_search_at_the_closing_bracket() {
        assert_eq!(port_separator(b"[::1]", true), None);
        assert_eq!(port_separator(b"[::1]:443", true), Some(5));
        assert_eq!(port_separator(b"[::1]:80:90", true), Some(5));
        assert_eq!(port_separator(b"[::1", true), Some(1));
    }

    #[test]
    fn ordinary_hosts_use_the_last_separator() {
        assert_eq!(port_separator(b"host", false), None);
        assert_eq!(port_separator(b"host:8080", false), Some(4));
        assert_eq!(port_separator(b"host:80:90", false), Some(7));
        assert_eq!(port_separator(b"host:", false), Some(4));
    }
}
