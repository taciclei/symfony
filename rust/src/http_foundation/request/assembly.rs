use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::ffi::{IS_STRING, MAY_BE_ANY};
use ext_php_rs::prelude::*;
use ext_php_rs::types::Zval;

use super::super::internal::dispatch;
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
    Ok(relative(bytes(&base)?, target))
}

pub(super) fn relative(base: &[u8], target: &[u8]) -> Zval {
    if target == base {
        return super::prepare::string(b"");
    }
    crate::relative_path::RelativePath::between(base, target).value()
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
    let secure = super::network::secure_value(https.dereference());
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

fn assemble(request: &Zval, kind: &Zval, path: &Zval) -> PhpResult<Zval> {
    let kind = bytes(kind)?;
    if kind == b"authority" {
        let mut result = bytes(&dispatch(request, "getscheme", [])?)?.to_vec();
        result.extend_from_slice(b"://");
        result.extend_from_slice(bytes(&dispatch(request, "gethttphost", [])?)?);
        return Ok(binary(result));
    }
    let query = if kind == b"full" {
        copy(&dispatch(request, "getquerystring", [])?)
    } else {
        Zval::null()
    };
    let authority = dispatch(request, "getschemeandhttphost", [])?;
    let base = dispatch(request, "getbaseurl", [])?;
    let mut result = bytes(&authority)?.to_vec();
    result.extend_from_slice(bytes(&base)?);
    if kind == b"full" {
        result.extend_from_slice(bytes(&dispatch(request, "getpathinfo", [])?)?);
        if !query.is_null() {
            result.push(b'?');
            result.extend_from_slice(bytes(&query)?);
        }
    } else {
        result.extend_from_slice(bytes(path)?);
    }
    Ok(binary(result))
}

crate::frameless::framed!(
    ASSEMBLE,
    c"symfony_rust_request_assemble_uri",
    MAY_BE_ANY,
    assemble,
    request: c"request",
    kind: c"kind",
    path: c"path";
    2: 1 << IS_STRING
);

pub(super) fn register_direct(kind: u32) -> i32 {
    ASSEMBLE.register_for(kind)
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
    let user = copy(&dispatch(request, "getuser", [])?);
    let password = copy(&dispatch(request, "getpassword", [])?);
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
        .function(wrap_function!(symfony_rust_request_query))
        .function(wrap_function!(symfony_rust_request_user_info))
}
