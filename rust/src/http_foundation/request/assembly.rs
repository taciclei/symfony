use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::Zval;

use super::super::headers::text;
use crate::registry::copy;
use crate::values::CheckedCall;

fn bytes(value: &Zval) -> PhpResult<&[u8]> {
    value
        .dereference()
        .zend_str()
        .map(|value| value.as_bytes())
        .ok_or_else(|| PhpException::from("Expected a URI string."))
}

fn binary(value: Vec<u8>) -> Zval {
    let mut result = Zval::null();
    result.set_binary(value);
    result
}

#[php_function]
pub fn symfony_rust_request_relative_uri(request: &Zval, path: &Zval) -> PhpResult<Zval> {
    let target = bytes(path)?;
    if !target.starts_with(b"/") {
        return Ok(copy(path));
    }
    let base = copy(&request.call_method("getPathInfo", vec![])?);
    let base = bytes(&base)?;
    if target == base {
        return text("");
    }
    // Compare complete directory components without allocating two vectors of
    // slices. The final component belongs to the target, even when it is empty.
    let source = base.strip_prefix(b"/").unwrap_or(base);
    let target = &target[1..];
    let mut common = 0;
    for (index, (&left, &right)) in source.iter().zip(target).enumerate() {
        if left != right {
            break;
        }
        if left == b'/' {
            common = index + 1;
        }
    }
    let parents = source[common..].iter().filter(|&&c| c == b'/').count();
    let tail = &target[common..];
    let escape = parents == 0
        && (tail
            .first()
            .is_none_or(|byte| *byte <= 32 || b"/\\".contains(byte))
            || tail.iter().take_while(|&&c| c != b'/').any(|&c| c == b':'));
    let mut path = Vec::with_capacity(parents * 3 + tail.len() + if escape { 2 } else { 0 });
    if escape {
        path.extend_from_slice(b"./");
    }
    for _ in 0..parents {
        path.extend_from_slice(b"../");
    }
    path.extend_from_slice(tail);
    Ok(binary(path))
}

// Only handle ordinary DNS authorities. The original host validator remains
// authoritative. Complex port conversions, IP literals and invalid hosts go
// through the general path, including its exceptions and invalidation state.
struct DirectDns<'a> {
    name: Zval,
    port: Option<&'a [u8]>,
}

fn direct_dns(host: &Zval) -> PhpResult<Option<DirectDns<'_>>> {
    let raw = bytes(host)?;
    let (name, port) = match raw.iter().position(|c| *c == b':') {
        Some(i) => {
            let digits = &raw[i + 1..];
            if digits.is_empty()
                || digits.len() > 5
                || digits[0] == b'0'
                || !digits.iter().all(u8::is_ascii_digit)
            {
                return Ok(None);
            }
            (&raw[..i], Some(digits))
        }
        None => (raw, None),
    };
    if name.is_empty()
        || !name.last().is_some_and(u8::is_ascii_alphabetic)
        || !name
            .iter()
            .all(|c| c.is_ascii_alphanumeric() || matches!(c, b'.' | b'-' | b'_'))
    {
        return Ok(None);
    }
    let lower = if port.is_none() && !name.iter().any(u8::is_ascii_uppercase) {
        copy(host)
    } else {
        binary(name.to_ascii_lowercase())
    };
    // A final ASCII letter excludes the numeric suffix and IPv6 branches.
    if !super::host::valid_dns(&lower)? {
        return Ok(None);
    }
    Ok(Some(DirectDns { name: lower, port }))
}

#[php_function]
#[php(sensitive(host))]
pub fn symfony_rust_request_direct_host(host: &Zval) -> PhpResult<Zval> {
    Ok(direct_dns(host)?.map_or_else(Zval::null, |dns| dns.name))
}

#[php_function]
#[php(sensitive(host, https))]
pub fn symfony_rust_request_direct_authority(host: &Zval, https: &Zval) -> PhpResult<Zval> {
    let raw = bytes(host)?;
    let Some(DirectDns { name: lower, port }) = direct_dns(host)? else {
        return Ok(Zval::null());
    };
    let secure = https.dereference().coerce_to_bool()
        && !https
            .dereference()
            .zend_str()
            .is_some_and(|s| s.as_bytes().eq_ignore_ascii_case(b"off"));
    let mut result = Vec::with_capacity(8 + raw.len());
    result.extend_from_slice(if secure { b"https://" } else { b"http://" });
    result.extend_from_slice(bytes(&lower)?);
    if let Some(port) = port
        && !matches!((secure, port), (true, b"443") | (false, b"80"))
    {
        result.push(b':');
        result.extend_from_slice(port);
    }
    Ok(binary(result))
}

#[php_function]
pub fn symfony_rust_request_assemble_uri(
    request: &Zval,
    kind: &str,
    path: &Zval,
) -> PhpResult<Zval> {
    if kind == "authority" {
        let mut result = bytes(&request.call_method("getScheme", vec![])?)?.to_vec();
        result.extend_from_slice(b"://");
        result.extend_from_slice(bytes(&request.call_method("getHttpHost", vec![])?)?);
        return Ok(binary(result));
    }
    let query = if kind == "full" {
        copy(&request.call_method("getQueryString", vec![])?)
    } else {
        Zval::null()
    };
    let authority = request.call_method("getSchemeAndHttpHost", vec![])?;
    let base = request.call_method("getBaseUrl", vec![])?;
    let mut result = bytes(&authority)?.to_vec();
    result.extend_from_slice(bytes(&base)?);
    if kind == "full" {
        result.extend_from_slice(bytes(&request.call_method("getPathInfo", vec![])?)?);
        if !query.is_null() {
            result.push(b'?');
            result.extend_from_slice(bytes(&query)?);
        }
    } else {
        result.extend_from_slice(bytes(path)?);
    }
    Ok(binary(result))
}

#[php_function]
pub fn symfony_rust_request_query(normalize: &Zval) -> PhpResult<Zval> {
    let query = copy(&normalize.try_call(vec![])?);
    Ok(if query.str() == Some("") {
        Zval::null()
    } else {
        query
    })
}

#[php_function]
pub fn symfony_rust_request_user_info(request: &Zval) -> PhpResult<Zval> {
    let user = copy(&request.call_method("getUser", vec![])?);
    let password = copy(&request.call_method("getPassword", vec![])?);
    if password.is_null() || password.str() == Some("") {
        return Ok(user);
    }
    let mut result = if user.is_null() {
        Vec::new()
    } else {
        bytes(&user)?.to_vec()
    };
    result.push(b':');
    result.extend_from_slice(bytes(&password)?);
    Ok(binary(result))
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_request_relative_uri))
        .function(wrap_function!(symfony_rust_request_direct_host))
        .function(wrap_function!(symfony_rust_request_direct_authority))
        .function(wrap_function!(symfony_rust_request_assemble_uri))
        .function(wrap_function!(symfony_rust_request_query))
        .function(wrap_function!(symfony_rust_request_user_info))
}
