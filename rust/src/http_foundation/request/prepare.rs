use super::super::dense_buckets;
use super::super::internal::{Builtin, call_closure};
use super::uri::Payload;
use crate::registry::copy;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::cell::Cell;
use std::net::{Ipv4Addr, Ipv6Addr};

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
    secure: Option<bool>,
    port: Option<u16>,
    host: &'a [u8],
    credentials: Option<(&'a [u8], &'a [u8])>,
}

struct Target<'a> {
    authority: Option<Authority<'a>>,
    path: &'a [u8],
    request_uri: &'a [u8],
    query: Option<&'a [u8]>,
}

fn split(bytes: &[u8], separator: u8) -> (&[u8], Option<&[u8]>) {
    match bytes.iter().position(|&b| b == separator) {
        Some(i) => (&bytes[..i], Some(&bytes[i + 1..])),
        None => (bytes, None),
    }
}

pub(super) fn ordinary_pcre() -> bool {
    // SAFETY: Reads only this request's limits, error and observer flags.
    unsafe { symfony_zend_pcre_defaults() }
}

// Accept only a canonical IPv4 address or simple DNS labels. Ambiguous
// numeric suffixes and invalid addresses still use Symfony's full checks.
fn ordinary_host(host: &[u8]) -> bool {
    let ipv4 = host.last().is_some_and(u8::is_ascii_digit)
        && std::str::from_utf8(host).is_ok_and(|s| s.parse::<Ipv4Addr>().is_ok());
    if host.len() > 253
        || !(ipv4 || host.last().is_some_and(u8::is_ascii_alphabetic))
        || (ipv4 && !standard!("filter_var"))
        || !host.split(|&b| b == b'.').all(|label| {
            !label.is_empty()
                && label
                    .iter()
                    .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'-' | b'_'))
        })
    {
        return false;
    }
    if !ordinary_pcre() {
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

// Keep the bracket spelling for both server keys. Scoped addresses,
// embedded dotted IPv4 and incomplete literals go through PHP's filter.
pub(super) fn endpoint(value: &[u8]) -> Option<(&[u8], Option<u16>)> {
    let (host, suffix) = if let Some(rest) = value.strip_prefix(b"[") {
        let end = rest.iter().position(|&b| b == b']')?;
        let ip = std::str::from_utf8(&rest[..end]).ok()?;
        if ip.contains('.') || !standard!("filter_var") {
            return None;
        }
        ip.parse::<Ipv6Addr>().ok()?;
        let (host, tail) = value.split_at(end + 2);
        (
            host,
            if tail.is_empty() {
                None
            } else {
                Some(tail.strip_prefix(b":")?)
            },
        )
    } else {
        let (host, suffix) = split(value, b':');
        if !ordinary_host(host) {
            return None;
        }
        (host, suffix)
    };
    let port = if let Some(raw) = suffix {
        if raw.len() > 5 || !raw.iter().all(u8::is_ascii_digit) {
            return None;
        }
        Some(std::str::from_utf8(raw).ok()?.parse::<u16>().ok()?)
    } else {
        None
    };
    Some((host, port))
}

fn target(raw: &[u8]) -> Option<Target<'_>> {
    // Validate the full byte string before discarding the fragment.
    if raw.last() == Some(&b' ') || raw.iter().any(u8::is_ascii_control) {
        return None;
    }
    let (resource, _) = split(raw, b'#');
    let (location, query) = split(resource, b'?');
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
            (Some(true), value)
        } else if let Some(value) = location.strip_prefix(b"http://") {
            (Some(false), value)
        } else {
            (None, location.strip_prefix(b"//")?)
        };
        let end = rest.iter().position(|&b| b == b'/').unwrap_or(rest.len());
        let (auth, path) = rest.split_at(end);
        // Without a scheme parse_url can also interpret a numeric suffix
        // inside a path segment as the host port (for example //host/a:1/b).
        if secure.is_none() && path.contains(&b':') {
            return None;
        }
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
        let (host, port) = endpoint(host)?;
        (
            Some(Authority {
                secure,
                host,
                port,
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
        Some(q) if !q.is_empty() => &resource[location.len() - path.len()..],
        _ => path,
    };
    Some(Target {
        authority,
        path,
        request_uri,
        query,
    })
}

pub(super) fn string(raw: &[u8]) -> Zval {
    let mut value = Zval::null();
    value.set_zend_string(ZendStr::new(raw, false));
    value
}

// The PHP callback applies the same error suppression and input limits
// as Request::create(). Preserve numeric keys, references and PHP's encoding.
fn rebuild_query(
    target: &Target<'_>,
    parameters: &Zval,
    decode: &Zval,
) -> PhpResult<(Zval, Zval, Zval)> {
    let query = if let Some(raw) = target.query {
        let parsed = call_closure(decode, [string(raw)])?
            .ok_or_else(|| PhpException::from("Expected a request query decoder."))?;
        Builtin::array_replace()
            .ok_or_else(|| PhpException::from("Missing array_replace."))?
            .call([parsed, copy(parameters)])?
    } else {
        copy(parameters)
    };
    let encoded = Builtin::http_build_query()
        .ok_or_else(|| PhpException::from("Missing http_build_query."))?
        .call([copy(&query), string(b""), string(b"&")])?;
    let bytes = super::uri::bytes(&encoded)?;
    let path = if target.path.is_empty() {
        b"/"
    } else {
        target.path
    };
    let uri = if bytes.is_empty() {
        string(path)
    } else {
        string(&[path, b"?", bytes].concat())
    };
    Ok((uri, encoded, query))
}

// The query slot contains raw bytes for PHP's input decoder, an already
// merged array, or null for a missing query. Null output keeps the live path.
#[php_function]
#[php(sensitive(uri, method, parameters, server, factory, decode))]
pub fn symfony_rust_request_prepare(
    uri: &Zval,
    method: &Zval,
    parameters: &Zval,
    server: &ZendHashTable,
    factory: &Zval,
    decode: Option<&Zval>,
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
    let rebuild = matches!(payload, Payload::Query) && !params.is_empty();
    if rebuild && (!standard!("array_replace") || !standard!("http_build_query")) {
        return Ok(Zval::null());
    }
    let Some(target) = target(raw.as_bytes()) else {
        return Ok(Zval::null());
    };
    let mut fields = server.to_owned();
    fields.insert("PATH_INFO", "")?;
    fields.insert("REQUEST_METHOD", method)?;
    if let Some(auth) = &target.authority {
        let host = string(auth.host);
        fields.insert("SERVER_NAME", copy(&host))?;
        let http_host = if let Some(port) = auth.port {
            string(&[auth.host, b":", port.to_string().as_bytes()].concat())
        } else {
            host
        };
        fields.insert("HTTP_HOST", http_host)?;
        if let Some(secure) = auth.secure {
            if secure {
                fields.insert("HTTPS", "on")?;
            } else {
                fields.remove("HTTPS");
            }
        }
        if let Some(port) = auth
            .port
            .or_else(|| auth.secure.map(|secure| if secure { 443 } else { 80 }))
        {
            fields.insert("SERVER_PORT", i64::from(port))?;
        }
        if let Some((user, password)) = auth.credentials {
            fields.insert("PHP_AUTH_USER", string(user))?;
            fields.insert("PHP_AUTH_PW", string(password))?;
        }
    }
    if matches!(payload, Payload::Form) && fields.get("CONTENT_TYPE").is_none_or(Zval::is_null) {
        fields.insert("CONTENT_TYPE", super::uri::FORM_TYPE)?;
    }
    let query = if rebuild {
        let Some(decode) = decode else {
            return Ok(Zval::null());
        };
        let (path, encoded, parsed) = rebuild_query(&target, parameters, decode)?;
        fields.insert("REQUEST_URI", path)?;
        fields.insert("QUERY_STRING", encoded)?;
        parsed
    } else {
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
        query.unwrap_or_else(Zval::null)
    };
    let mut output = ZendHashTable::with_capacity(3);
    output.push(fields)?;
    output.push(query)?;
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
