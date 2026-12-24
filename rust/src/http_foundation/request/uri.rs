use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb, text};
use crate::registry::{array, copy, pending_exception};

pub(super) const FORM_TYPE: &str = "application/x-www-form-urlencoded";

pub(super) enum Payload {
    Query,
    Form,
    Body,
}

impl Payload {
    pub(super) fn for_method(method: &[u8]) -> Self {
        match method {
            b"POST" | b"PUT" | b"DELETE" | b"QUERY" => Self::Form,
            b"PATCH" => Self::Body,
            _ => Self::Query,
        }
    }
}

pub(super) fn bytes(value: &Zval) -> PhpResult<&[u8]> {
    value
        .dereference()
        .zend_str()
        .map(|value| value.as_bytes())
        .ok_or_else(|| PhpException::from("Expected a request URI string."))
}

fn binary(value: Vec<u8>) -> Zval {
    let mut result = Zval::null();
    result.set_binary(value);
    result
}

fn component(values: &Zval, name: &str) -> PhpResult<Option<Zval>> {
    Ok(array(values)?
        .get(name)
        .map(copy)
        .filter(|value| !value.is_null()))
}

fn put(calls: &ZendHashTable, name: &str, value: &Zval) -> PhpResult {
    cb(calls, "put", vec![&name, value])?;
    pending_exception()
}

fn invalid(calls: &ZendHashTable, message: &str) -> PhpResult<Zval> {
    cb(calls, "invalid", vec![&message])
}

fn parse(uri: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    let source = bytes(uri)?;
    let end = source
        .iter()
        .position(|byte| b":/?#".contains(byte))
        .unwrap_or(source.len());
    if end > 0
        && source.get(end) == Some(&b':')
        && (!source[0].is_ascii_alphabetic()
            || !source[..end]
                .iter()
                .all(|byte| byte.is_ascii_alphanumeric() || b"+-.".contains(byte)))
    {
        return invalid(calls, "Invalid URI: Scheme is malformed.");
    }
    let query_start = source
        .iter()
        .position(|byte| b"?#".contains(byte))
        .unwrap_or(source.len());
    let input = if query_start == source.len() {
        let mut input = source.to_vec();
        input.push(b'#');
        binary(input)
    } else {
        copy(uri)
    };
    let components = builtin("parse_url", vec![&input])?;
    if components.is_false() {
        return invalid(calls, "Invalid URI.");
    }
    for name in ["user", "pass"] {
        if let Some(value) = component(&components, name)?
            && bytes(&value)?.iter().any(|byte| b"[]".contains(byte))
        {
            return invalid(calls, "Invalid URI: Userinfo is malformed.");
        }
    }
    if let Some(host) = component(&components, "host")?
        && host.coerce_to_bool()
        && !cb(calls, "host", vec![&host])?.coerce_to_bool()
    {
        return invalid(calls, "Invalid URI: Host is malformed.");
    }
    if source[..query_start].contains(&b'\\') {
        return invalid(calls, "Invalid URI: A URI cannot contain a backslash.");
    }
    if source.iter().any(|byte| b"\r\n\t".contains(byte)) {
        return invalid(
            calls,
            "Invalid URI: A URI cannot contain CR/LF/TAB characters.",
        );
    }
    if source.first().is_some_and(|byte| *byte <= 32)
        || source.last().is_some_and(|byte| *byte <= 32)
    {
        return invalid(
            calls,
            "Invalid URI: A URI must not start nor end with ASCII control characters or spaces.",
        );
    }
    Ok(components)
}

#[php_function]
pub fn symfony_rust_request_create(
    uri: &Zval,
    method: &Zval,
    parameters: &Zval,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    put(calls, "PATH_INFO", &text("")?)?;
    let method = binary(bytes(method)?.to_ascii_uppercase());
    put(calls, "REQUEST_METHOD", &method)?;
    let components = parse(uri, calls)?;

    if let Some(host) = component(&components, "host")? {
        put(calls, "SERVER_NAME", &host)?;
        put(calls, "HTTP_HOST", &host)?;
    }
    if let Some(scheme) = component(&components, "scheme")? {
        if bytes(&scheme)? == b"https" {
            put(calls, "HTTPS", &text("on")?)?;
            cb(calls, "put", vec![&"SERVER_PORT", &443_i64])?;
        } else {
            cb(calls, "remove_https", vec![])?;
            pending_exception()?;
            cb(calls, "put", vec![&"SERVER_PORT", &80_i64])?;
        }
        pending_exception()?;
    }
    if let Some(port) = component(&components, "port")? {
        put(calls, "SERVER_PORT", &port)?;
        cb(calls, "append_port", vec![&port])?;
        pending_exception()?;
    }
    for (name, key) in [("user", "PHP_AUTH_USER"), ("pass", "PHP_AUTH_PW")] {
        if let Some(value) = component(&components, name)? {
            put(calls, key, &value)?;
        }
    }

    let path = component(&components, "path")?.unwrap_or(text("")?);
    let mut path = bytes(&path)?.to_vec();
    if path.is_empty() {
        path.push(b'/');
    } else if component(&components, "scheme")?.is_none()
        && component(&components, "host")?.is_none()
        && path[0] != b'/'
        && path
            .split(|byte| *byte == b'/')
            .next()
            .is_some_and(|segment| segment.contains(&b':'))
    {
        return invalid(calls, "Invalid URI: Path is malformed.");
    }

    let (mut query, request) = match Payload::for_method(bytes(&method)?) {
        Payload::Form => {
            if !cb(calls, "content_type", vec![])?.coerce_to_bool() {
                put(calls, "CONTENT_TYPE", &text(FORM_TYPE)?)?;
            }
            (Zval::new_array(), copy(parameters))
        }
        Payload::Body => (Zval::new_array(), copy(parameters)),
        Payload::Query => (copy(parameters), Zval::new_array()),
    };
    let mut query_string = text("")?;
    if let Some(raw) = component(&components, "query")? {
        let parsed = cb(calls, "parse_query", vec![&raw])?;
        if query.coerce_to_bool() {
            query = builtin("array_replace", vec![&parsed, &query])?;
            query_string = builtin("http_build_query", vec![&query, &"", &"&"])?;
        } else {
            query = parsed;
            query_string = raw;
        }
    } else if query.coerce_to_bool() {
        query_string = builtin("http_build_query", vec![&query, &"", &"&"])?;
    }
    if !bytes(&query_string)?.is_empty() {
        path.push(b'?');
        path.extend_from_slice(bytes(&query_string)?);
    }
    put(calls, "REQUEST_URI", &binary(path))?;
    put(calls, "QUERY_STRING", &query_string)?;
    cb(calls, "factory", vec![&query, &request])
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_request_create))
}
