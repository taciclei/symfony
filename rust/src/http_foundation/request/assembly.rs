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
    let mut source_dirs: Vec<_> = base
        .strip_prefix(b"/")
        .unwrap_or(base)
        .split(|byte| *byte == b'/')
        .collect();
    source_dirs.pop();
    let target_dirs: Vec<_> = target[1..].split(|byte| *byte == b'/').collect();
    let common = source_dirs
        .iter()
        .zip(target_dirs.iter().take(target_dirs.len() - 1))
        .take_while(|(source, target)| source == target)
        .count();
    let mut path = b"../".repeat(source_dirs.len() - common);
    for (index, directory) in target_dirs[common..].iter().enumerate() {
        if index > 0 {
            path.push(b'/');
        }
        path.extend_from_slice(directory);
    }
    let colon = path.iter().position(|byte| *byte == b':');
    let slash = path.iter().position(|byte| *byte == b'/');
    if path
        .first()
        .is_none_or(|byte| *byte <= 32 || b"/\\".contains(byte))
        || colon.is_some_and(|colon| slash.is_none_or(|slash| colon < slash))
    {
        path.splice(0..0, b"./".iter().copied());
    }
    Ok(binary(path))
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
        .function(wrap_function!(symfony_rust_request_assemble_uri))
        .function(wrap_function!(symfony_rust_request_query))
        .function(wrap_function!(symfony_rust_request_user_info))
}
