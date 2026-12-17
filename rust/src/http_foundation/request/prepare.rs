use super::super::dense_buckets;
use super::uri::Payload;
use crate::registry::copy;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::cell::Cell;

unsafe extern "C" {
    fn symfony_zend_pcre_defaults() -> bool;
}

thread_local! {
    static URL_CODEC: Cell<bool> = const { Cell::new(false) };
    static HOST_PATTERNS: Cell<bool> = const { Cell::new(false) };
}

pub(in crate::http_foundation) fn reset() {
    URL_CODEC.set(false);
    HOST_PATTERNS.set(false);
}

macro_rules! standard {
    ($name:literal) => {
        crate::values::builtin_function(concat!(r"symfony\component\httpfoundation\", $name), $name)
    };
}

struct Authority<'a> {
    secure: bool,
    host: &'a [u8],
    credentials: Option<(&'a [u8], &'a [u8])>,
}

struct Target<'a> {
    authority: Option<Authority<'a>>,
    request_uri: &'a [u8],
    query: Option<&'a [u8]>,
}

fn split(bytes: &[u8], separator: u8) -> (&[u8], Option<&[u8]>) {
    match bytes.iter().position(|&b| b == separator) {
        Some(i) => (&bytes[..i], Some(&bytes[i + 1..])),
        None => (bytes, None),
    }
}

// This subset cannot enter PHP's IPv4, IPv6 or port branches. A valid
// label followed by an optional dot is exactly what the DNS regex removes.
fn ordinary_host(host: &[u8]) -> bool {
    if host.len() > 253
        || !host.last().is_some_and(u8::is_ascii_alphabetic)
        || !host.split(|&b| b == b'.').all(|label| {
            !label.is_empty()
                && label
                    .iter()
                    .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'-' | b'_'))
        })
    {
        return false;
    }
    // SAFETY: Reads only this request's limits, error and observer flags.
    if !unsafe { symfony_zend_pcre_defaults() } {
        return false;
    }
    if !HOST_PATTERNS.get() {
        if !standard!("preg_match") || !standard!("preg_replace") {
            return false;
        }
        HOST_PATTERNS.set(true);
    }
    true
}

fn target(raw: &[u8]) -> Option<Target<'_>> {
    // parse_url replaces embedded ASCII controls. It also distinguishes
    // ambiguous schemes, relative paths, network paths and port suffixes.
    if raw.last() == Some(&b' ') || raw.iter().any(|b| b.is_ascii_control() || *b == b'#') {
        return None;
    }
    let (location, query) = split(raw, b'?');
    if location.contains(&b'\\') {
        return None;
    }
    let (authority, path) = if location.starts_with(b"/") && !location.starts_with(b"//") {
        if location.contains(&b':') {
            return None;
        }
        (None, location)
    } else {
        let (secure, rest) = if let Some(value) = location.strip_prefix(b"https://") {
            (true, value)
        } else {
            (false, location.strip_prefix(b"http://")?)
        };
        let end = rest.iter().position(|&b| b == b'/').unwrap_or(rest.len());
        let (auth, path) = rest.split_at(end);
        let (first, host) = split(auth, b'@');
        let (credentials, host) = if let Some(host) = host {
            let (user, password) = split(first, b':');
            let password = password?;
            if user.is_empty()
                || password.is_empty()
                || !first
                    .iter()
                    .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'-' | b'_' | b'.' | b':'))
            {
                return None;
            }
            (Some((user, password)), host)
        } else {
            (None, first)
        };
        if !ordinary_host(host) {
            return None;
        }
        (
            Some(Authority {
                secure,
                host,
                credentials,
            }),
            path,
        )
    };
    if !URL_CODEC.get() {
        if !standard!("parse_url") || !standard!("strtoupper") {
            return None;
        }
        URL_CODEC.set(true);
    }
    // Keep the original tail, including its raw query. A bare question
    // mark is omitted, and the empty path receives its slash on publication.
    let request_uri = match query {
        Some(q) if !q.is_empty() => &raw[location.len() - path.len()..],
        _ => path,
    };
    Some(Target {
        authority,
        request_uri,
        query,
    })
}

fn string(raw: &[u8]) -> Zval {
    let mut value = Zval::null();
    value.set_zend_string(ZendStr::new(raw, false));
    value
}

// Return a private server map, the optional raw query for PHP's input
// decoder and the request body. Null leaves all writes to the live path.
#[php_function]
#[php(sensitive(uri, method, parameters, server, factory))]
pub fn symfony_rust_request_prepare(
    uri: &Zval,
    method: &Zval,
    parameters: &Zval,
    server: &ZendHashTable,
    factory: &Zval,
) -> PhpResult<Zval> {
    let (Some(raw), Some(verb), Some(params)) =
        (uri.zend_str(), method.zend_str(), parameters.array())
    else {
        return Ok(Zval::null());
    };
    if !factory.is_null()
        || !dense_buckets(server).is_some_and(|buckets| {
            buckets
                .iter()
                .all(|entry| entry.val.is_scalar() || entry.val.is_null())
        })
    {
        return Ok(Zval::null());
    }
    let method = if verb.as_bytes().iter().any(u8::is_ascii_lowercase) {
        string(&verb.as_bytes().to_ascii_uppercase())
    } else {
        copy(method)
    };
    let payload = Payload::for_method(super::uri::bytes(&method)?);
    if matches!(payload, Payload::Query) && !params.is_empty() {
        return Ok(Zval::null());
    }
    let Some(target) = target(raw.as_bytes()) else {
        return Ok(Zval::null());
    };
    let mut fields = server.to_owned();
    fields.insert("PATH_INFO", "")?;
    fields.insert("REQUEST_METHOD", method)?;
    if let Some(auth) = target.authority {
        let host = string(auth.host);
        fields.insert("SERVER_NAME", copy(&host))?;
        fields.insert("HTTP_HOST", host)?;
        if auth.secure {
            fields.insert("HTTPS", "on")?;
            fields.insert("SERVER_PORT", 443_i64)?;
        } else {
            fields.remove("HTTPS");
            fields.insert("SERVER_PORT", 80_i64)?;
        }
        if let Some((user, password)) = auth.credentials {
            fields.insert("PHP_AUTH_USER", string(user))?;
            fields.insert("PHP_AUTH_PW", string(password))?;
        }
    }
    if matches!(payload, Payload::Form) && fields.get("CONTENT_TYPE").is_none_or(Zval::is_null) {
        fields.insert("CONTENT_TYPE", super::uri::FORM_TYPE)?;
    }
    let query = target.query.map(string);
    let path = match target.request_uri {
        [] => string(b"/"),
        [b'?', ..] => string(&[b"/", target.request_uri].concat()),
        path if path.len() == raw.as_bytes().len() => copy(uri),
        path => string(path),
    };
    fields.insert("REQUEST_URI", path)?;
    fields.insert(
        "QUERY_STRING",
        query.as_ref().map_or_else(|| string(b""), copy),
    )?;
    let mut output = ZendHashTable::with_capacity(3);
    output.push(fields)?;
    output.push(query.unwrap_or_else(Zval::null))?;
    output.push(if matches!(payload, Payload::Query) {
        Zval::new_array()
    } else {
        copy(parameters)
    })?;
    let mut result = Zval::null();
    result.set_hashtable(output);
    Ok(result)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_request_prepare))
}
