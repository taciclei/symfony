use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb, text};
use crate::registry::{array, copy, get, pending_exception};
use crate::subscriber::read;

mod direct;
pub(in crate::http_foundation) mod query;

fn bytes(value: &Zval) -> PhpResult<&[u8]> {
    value
        .dereference()
        .zend_str()
        .map(|value| value.as_bytes())
        .ok_or_else(|| PhpException::from("Expected a request path string."))
}

fn binary(value: Vec<u8>) -> Zval {
    let mut result = Zval::null();
    result.set_binary(value);
    result
}

fn boundary(uri: &Zval, prefix: &Zval) -> PhpResult<bool> {
    Ok(bytes(uri)?
        .get(bytes(prefix)?.len())
        .is_none_or(|byte| b"/?".contains(byte)))
}

fn concat(left: &Zval, right: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    if left.is_string() && right.is_string() {
        let mut joined = bytes(left)?.to_vec();
        joined.push(b'?');
        joined.extend_from_slice(bytes(right)?);
        return Ok(binary(joined));
    }
    cb(calls, "concat", vec![left, right])
}

#[php_function]
pub fn symfony_rust_request_iis(calls: &ZendHashTable) -> PhpResult<Zval> {
    if copy(&cb(calls, "marker", vec![])?).long() == Some(1) {
        cb(calls, "write", vec![])?;
        cb(calls, "remove", vec![])?;
        pending_exception()?;
    }
    cb(calls, "read", vec![])
}

#[php_function]
pub fn symfony_rust_request_prepare_uri(calls: &ZendHashTable) -> PhpResult<Zval> {
    let mut uri = text("")?;
    if cb(calls, "iis", vec![])?.coerce_to_bool()
        && cb(calls, "unencoded", vec![])?.coerce_to_bool()
    {
        uri = copy(&cb(calls, "get", vec![&"UNENCODED_URL"])?);
        cb(calls, "remove", vec![&"UNENCODED_URL"])?;
        pending_exception()?;
    } else if cb(calls, "has", vec![&"REQUEST_URI"])?.coerce_to_bool() {
        uri = copy(&cb(calls, "get", vec![&"REQUEST_URI"])?);
        if !uri.is_identical(&text("")?)
            && read(&uri, 0_i64.into_zval(false)?, false)?.str() == Some("/")
        {
            let position = builtin("strpos", vec![&uri, &"#"])?;
            if !position.is_false() {
                uri = builtin("substr", vec![&uri, &0_i64, &position])?;
            }
        } else {
            let components = builtin("parse_url", vec![&uri])?;
            if components.is_array() {
                uri = get(&components, &text("path")?)?.unwrap_or(text("/")?);
                if let Some(query) = get(&components, &text("query")?)? {
                    uri = concat(&uri, &query, calls)?;
                }
            }
        }
    } else if cb(calls, "has", vec![&"ORIG_PATH_INFO"])?.coerce_to_bool() {
        uri = copy(&cb(calls, "get", vec![&"ORIG_PATH_INFO"])?);
        if cb(calls, "query", vec![])?.coerce_to_bool() {
            uri = concat(&uri, &cb(calls, "get", vec![&"QUERY_STRING"])?, calls)?;
        }
        cb(calls, "remove", vec![&"ORIG_PATH_INFO"])?;
        pending_exception()?;
    }
    cb(calls, "publish", vec![&uri])?;
    pending_exception()?;
    Ok(uri)
}

#[php_function]
pub fn symfony_rust_request_url_prefix(
    value: &Zval,
    prefix: &Zval,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let iis = cb(calls, "iis", vec![])?.coerce_to_bool();
    let decoded = builtin("rawurldecode", vec![value])?;
    let prefix = bytes(prefix)?;
    let decoded = bytes(&decoded)?;
    if !decoded.get(..prefix.len()).is_some_and(|start| {
        if iis {
            start.eq_ignore_ascii_case(prefix)
        } else {
            start == prefix
        }
    }) {
        return Ok(Zval::null());
    }
    let value = bytes(value)?;
    let input = binary(value[..value.len().min(prefix.len().saturating_mul(3))].to_vec());
    let tokens = cb(calls, "tokens", vec![&input])?;
    let mut result = Vec::new();
    for (_, token) in array(&tokens)?.iter().take(prefix.len()) {
        result.extend_from_slice(bytes(token)?);
    }
    Ok(binary(result))
}

#[php_function]
pub fn symfony_rust_request_prepare_base(
    separator: &str,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let filename = builtin(
        "basename",
        vec![&cb(calls, "get_default", vec![&"SCRIPT_FILENAME"])?],
    )?;
    let mut base = None;
    for key in ["SCRIPT_NAME", "PHP_SELF", "ORIG_SCRIPT_NAME"] {
        if builtin("basename", vec![&cb(calls, "get_default", vec![&key])?])?
            .is_identical(&filename)
        {
            base = Some(copy(&cb(calls, "get", vec![&key])?));
            break;
        }
    }
    let mut backtrack = None;
    let mut base = match base {
        Some(base) => base,
        None => {
            backtrack = Some((
                copy(&cb(calls, "get_default", vec![&"PHP_SELF"])?),
                copy(&cb(calls, "get_default", vec![&"SCRIPT_FILENAME"])?),
            ));
            let (path, file) = backtrack
                .as_ref()
                .ok_or_else(|| PhpException::from("Missing path state."))?;
            let trimmed = builtin("trim", vec![file, &"/"])?;
            let segments: Vec<_> = bytes(&trimmed)?.split(|byte| *byte == b'/').collect();
            let mut base = Vec::new();
            for (index, segment) in segments.iter().rev().enumerate() {
                let mut next = Vec::with_capacity(1 + segment.len() + base.len());
                next.push(b'/');
                next.extend_from_slice(segment);
                next.extend_from_slice(&base);
                base = next;
                if index + 1 == segments.len()
                    || !builtin("strpos", vec![path, &binary(base.clone())])?.coerce_to_bool()
                {
                    break;
                }
            }
            binary(base)
        }
    };
    let mut uri = copy(&cb(calls, "uri", vec![])?);
    if !bytes(&uri)?.is_empty() && !bytes(&uri)?.starts_with(b"/") {
        let mut absolute = vec![b'/'];
        absolute.extend_from_slice(bytes(&uri)?);
        uri = binary(absolute);
    }
    if cb(calls, "unsafe", vec![&uri])?.coerce_to_bool() {
        return text("");
    }
    if base.coerce_to_bool() {
        let prefix = cb(calls, "prefix", vec![&uri, &base])?;
        if !prefix.is_null() && boundary(&uri, &prefix)? {
            return Ok(prefix);
        }
    }
    let trim = format!("/{separator}");
    if base.coerce_to_bool() {
        let directory = builtin("rtrim", vec![&builtin("dirname", vec![&base])?, &trim])?;
        let mut directory = bytes(&directory)?.to_vec();
        directory.push(b'/');
        let prefix = cb(calls, "prefix", vec![&uri, &binary(directory)])?;
        if !prefix.is_null() {
            return builtin("rtrim", vec![&prefix, &trim]);
        }
    }
    let raw_uri = bytes(&uri)?;
    let truncated = binary(
        raw_uri[..raw_uri
            .iter()
            .position(|byte| *byte == b'?')
            .unwrap_or(raw_uri.len())]
            .to_vec(),
    );
    let decoded = builtin("rawurldecode", vec![&truncated])?;
    if !base.coerce_to_bool() {
        return text("");
    }
    let operation = if cb(calls, "iis", vec![])?.coerce_to_bool() {
        "stripos"
    } else {
        "strpos"
    };
    let position = builtin(operation, vec![&decoded, &base])?;
    if !position.coerce_to_bool() {
        return text("");
    }
    let length = builtin("strlen", vec![&base])?.long().unwrap_or(0);
    let decoded_prefix = builtin(
        "substr",
        vec![&decoded, &0_i64, &(position.long().unwrap_or(0) + length)],
    )?;
    let prefix = cb(calls, "prefix", vec![&truncated, &decoded_prefix])?;
    base = if prefix.is_null() { text("")? } else { prefix };
    pending_exception()?;
    if !boundary(&uri, &base)? {
        return text("");
    }
    let result = builtin("rtrim", vec![&base, &trim]);
    drop(backtrack);
    pending_exception()?;
    result
}

#[php_function]
pub fn symfony_rust_request_base_url(calls: &ZendHashTable) -> PhpResult<Zval> {
    let mut prefix = text("")?;
    if cb(calls, "trusted", vec![])?.coerce_to_bool() {
        let values = cb(calls, "prefix", vec![])?;
        if values.coerce_to_bool() {
            prefix = builtin(
                "rtrim",
                vec![&read(&values, 0_i64.into_zval(false)?, false)?, &"/"],
            )?;
            if prefix.str() != Some("") && !cb(calls, "valid", vec![&prefix])?.coerce_to_bool() {
                prefix = text("")?;
            }
        }
    }
    let mut result = bytes(&prefix)?.to_vec();
    result.extend_from_slice(bytes(&cb(calls, "real", vec![])?)?);
    Ok(binary(result))
}

#[php_function]
pub fn symfony_rust_request_prepare_base_path(
    separator: &str,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let base = copy(&cb(calls, "base", vec![])?);
    if !base.coerce_to_bool() {
        return text("");
    }
    let filename = builtin("basename", vec![&cb(calls, "filename", vec![])?])?;
    let path = if builtin("basename", vec![&base])?.is_identical(&filename) {
        builtin("dirname", vec![&base])?
    } else {
        base
    };
    let mut path = bytes(&path)?.to_vec();
    if separator == "\\" {
        for byte in &mut path {
            if *byte == b'\\' {
                *byte = b'/';
            }
        }
    }
    while path.last() == Some(&b'/') {
        path.pop();
    }
    Ok(binary(path))
}

unsafe extern "C" {
    fn symfony_zend_path_string(result: &mut Zval, bytes: *const u8, len: usize);
}

fn path_info(uri: &Zval, base: Option<&Zval>) -> PhpResult<Zval> {
    let raw = bytes(uri)?;
    let path = raw.split(|&c| c == b'?').next().unwrap_or_default();
    let base = match base {
        Some(value) => bytes(value)?,
        None if path.is_empty() => return text(""),
        None => b"",
    };
    // Count the implicit slash on relative URIs without building a prefix.
    let start = base
        .len()
        .saturating_sub(usize::from(!path.starts_with(b"/")));
    let tail = &path[start.min(path.len())..];
    if tail.starts_with(b"/") {
        if tail.len() == raw.len() {
            return Ok(copy(uri));
        }
        let mut result = Zval::null();
        // SAFETY: Zend retains an existing literal or copies exactly these
        // live bytes into a request string. No pointer outlives this call.
        unsafe { symfony_zend_path_string(&mut result, tail.as_ptr(), tail.len()) };
        return Ok(result);
    }
    let mut result = Vec::with_capacity(tail.len() + 1);
    result.push(b'/');
    result.extend_from_slice(tail);
    Ok(binary(result))
}

#[php_function]
pub fn symfony_rust_request_path_info(uri: &Zval, base: &Zval) -> PhpResult<Zval> {
    path_info(uri, Some(base))
}

#[php_function]
pub fn symfony_rust_request_prepare_path(calls: &ZendHashTable) -> PhpResult<Zval> {
    let uri = copy(&cb(calls, "uri", vec![])?);
    if uri.is_null() {
        return text("/");
    }
    // Validate before the virtual base lookup, and keep an owned string
    // across it in case the callback replaces the original request URI.
    bytes(&uri)?;
    let base = cb(calls, "base", vec![])?;
    path_info(&uri, (!base.is_null()).then_some(&base))
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_request_iis))
        .function(wrap_function!(symfony_rust_request_prepare_uri))
        .function(wrap_function!(symfony_rust_request_url_prefix))
        .function(wrap_function!(symfony_rust_request_prepare_base))
        .function(wrap_function!(symfony_rust_request_base_url))
        .function(wrap_function!(symfony_rust_request_prepare_base_path))
        .function(wrap_function!(symfony_rust_request_path_info))
        .function(wrap_function!(symfony_rust_request_prepare_path))
}
