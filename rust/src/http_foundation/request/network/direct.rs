use super::super::{prepare, request_header};
use super::{port_separator, secure_value};
use crate::values::builtin_function;
use ext_php_rs::types::{ZendHashTable, Zval};
use std::mem::MaybeUninit;

mod proxy_cache;

#[unsafe(no_mangle)]
extern "C" fn symfony_network_builtins() -> bool {
    macro_rules! standard {
        ($name:literal) => {
            builtin_function(concat!(r"symfony\component\httpfoundation\", $name), $name)
        };
    }
    standard!("strtolower")
        && standard!("strpos")
        && standard!("strrpos")
        && standard!("substr")
        && standard!("trim")
        && standard!("rtrim")
        && standard!("explode")
        && standard!("strrchr")
        && standard!("str_ends_with")
        && standard!("preg_match_all")
        && standard!("preg_quote")
        && standard!("str_starts_with")
        && standard!("strstr")
        && standard!("substr_count")
        && standard!("preg_match")
        && standard!("preg_replace")
        && standard!("filter_var")
}

fn boolean(value: bool) -> Zval {
    let mut result = Zval::null();
    result.set_bool(value);
    result
}

fn field(parameters: &ZendHashTable, key: &'static str) -> Zval {
    parameters
        .get(key)
        .map_or_else(Zval::null, crate::registry::copy)
}

fn secure(parameters: &ZendHashTable) -> Option<bool> {
    let Some(value) = parameters.get("HTTPS") else {
        return Some(false);
    };
    let value = value.dereference();
    // An internal object may implement a custom boolean cast.
    (!value.is_object()).then(|| secure_value(value))
}

fn port_number(raw: &[u8], secure: impl FnOnce() -> Option<bool>) -> Option<i32> {
    let suffix = port_separator(raw, raw.starts_with(b"[")).map(|i| &raw[i + 1..]);
    let number = match suffix {
        None | Some(b"" | b"0") => {
            if secure()? {
                443
            } else {
                80
            }
        }
        Some(bytes) if bytes.len() <= 9 && bytes.iter().all(u8::is_ascii_digit) => bytes
            .iter()
            .fold(0_i32, |n, &c| n * 10 + i32::from(c - b'0')),
        // Keep signs, exponent syntax, partial numbers and overflow in Zend.
        _ => return None,
    };
    Some(number)
}

fn integer(number: i32) -> Zval {
    let mut result = Zval::null();
    result.set_long(number);
    result
}

fn port(parameters: &ZendHashTable, host: Option<&Zval>) -> Option<Zval> {
    let Some(host) = host.filter(|host| host.coerce_to_bool()) else {
        let value = field(parameters, "SERVER_PORT");
        return (value.is_string() || value.is_long() || value.is_null()).then_some(value);
    };
    Some(integer(port_number(host.zend_str()?.as_bytes(), || {
        secure(parameters)
    })?))
}

fn authority(host: &Zval, key: &[u8], secure: bool, forwarded_port: Option<i32>) -> Option<Zval> {
    let raw = host.zend_str()?.as_bytes();
    // Keep PHP's regex diagnostics, validation failures and unusual address
    // forms on the ordered path. Never accept a host on port syntax alone.
    if !prepare::ordinary_pcre() {
        return None;
    }
    let (name, port) = prepare::endpoint(raw)?;
    let prefix = key == b"origin";
    let scheme: &[u8] = match (prefix, secure) {
        (true, true) => b"https://",
        (true, false) => b"http://",
        _ => b"",
    };
    // A single zero is false in PHP, whereas "00" denotes port zero.
    let port = forwarded_port.or_else(|| port.map(i32::from).filter(|_| !raw.ends_with(b":0")));
    let default = if secure { 443 } else { 80 };
    let suffix = port.filter(|&port| key != b"host" && port != default);
    let lowercase = !name.iter().any(u8::is_ascii_uppercase);
    if !prefix && suffix.is_none() && lowercase && raw.len() == name.len() {
        return Some(host.shallow_clone());
    }
    let mut out = Vec::with_capacity(raw.len() + scheme.len());
    out.extend_from_slice(scheme);
    out.extend_from_slice(name);
    if !lowercase {
        out[scheme.len()..].make_ascii_lowercase();
    }
    if let Some(port) = suffix {
        out.push(b':');
        out.extend_from_slice(port.to_string().as_bytes());
    }
    Some(prepare::string(&out))
}

// The host, the scheme, the HTTPS flag and the port of a request context.
fn context(host: Zval, secure: bool, port: Zval) -> Option<Zval> {
    let mut result = Zval::new_array();
    let list = crate::listener_array(&mut result).ok()?;
    let scheme = prepare::string(if secure { b"https" } else { b"http" });
    for value in [host, scheme, boolean(secure), port] {
        list.push(value).ok()?;
    }
    Some(result)
}

fn select(
    request: &Zval,
    parameters: &ZendHashTable,
    key: &[u8],
    proxies: &Zval,
    mask: &Zval,
    unrestricted: bool,
    updated: &mut Zval,
) -> Option<Zval> {
    // A local subrequest may have a separate mask, even an explicit null.
    if parameters
        .get("SYMFONY_SUB_REQUEST_TRUSTED_HEADER_SET")
        .is_some()
    {
        return None;
    }
    let rules = proxies.dereference().array()?;
    if !rules.is_empty()
        && let Some(peer) = proxy_cache::trusted(parameters, rules)?
    {
        return proxy_cache::read(
            request,
            parameters,
            key,
            peer,
            mask.dereference().long()?,
            unrestricted,
            updated,
        );
    }
    match key {
        b"trusted" | b"prefix" => Some(boolean(false)),
        b"context" if unrestricted => context(
            authority(request_header(request, "host")??, b"host", false, None)?,
            secure(parameters)?,
            port(parameters, request_header(request, "host")?)?,
        ),
        b"secure" => Some(boolean(secure(parameters)?)),
        b"scheme" => Some(prepare::string(if secure(parameters)? {
            b"https"
        } else {
            b"http"
        })),
        b"client" | b"protocol" => {
            let name = if key == b"client" {
                "REMOTE_ADDR"
            } else {
                "SERVER_PROTOCOL"
            };
            let value = field(parameters, name);
            (value.is_null() || value.is_string()).then_some(value)
        }
        b"clients" => {
            let remote = if parameters.is_empty() {
                Zval::null()
            } else {
                field(parameters, "REMOTE_ADDR")
            };
            let mut list = Zval::new_array();
            crate::listener_array(&mut list).ok()?.push(remote).ok()?;
            Some(list)
        }
        b"port" => port(parameters, request_header(request, "host")?),
        b"host" | b"httpHost" | b"origin" if unrestricted => authority(
            request_header(request, "host")??,
            key,
            key != b"host" && secure(parameters)?,
            None,
        ),
        _ => None,
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_network_select(
    request: &Zval,
    parameters: &ZendHashTable,
    key: &Zval,
    proxies: &Zval,
    mask: &Zval,
    unrestricted: bool,
    result: &mut [MaybeUninit<Zval>; 2],
) -> bool {
    let mut updated = Zval::null();
    let Some(value) = key.zend_str().and_then(|name| {
        select(
            request,
            parameters,
            name.as_bytes(),
            proxies,
            mask,
            unrestricted,
            &mut updated,
        )
    }) else {
        return false;
    };
    result[0].write(value);
    result[1].write(updated);
    true
}
