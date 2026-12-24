use super::headers::cb;
use crate::registry::{array, copy, pending_exception};
use crate::values::{CheckedCall, Property};
use base64::{Engine as _, engine::general_purpose::URL_SAFE_NO_PAD};
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use hmac::{Hmac, KeyInit, Mac};
use sha2::Sha256;

fn bytes(value: &Zval) -> Option<&[u8]> {
    value.dereference().zend_str().map(|s| s.as_bytes())
}

fn binary(value: Vec<u8>) -> Zval {
    let mut result = Zval::null();
    result.set_binary(value);
    result
}

fn valid_secrets(value: &Zval) -> PhpResult<bool> {
    let secrets = array(value.dereference())?;
    Ok(!secrets.iter().any(|(_, secret)| bytes(secret) == Some(b"")))
}

#[php_function]
#[php(sensitive(source))]
pub fn symfony_rust_uri_secrets(source: &Zval) -> PhpResult<bool> {
    if let Some(values) = source.dereference().array() {
        return Ok(!values.is_empty() && valid_secrets(source)?);
    }
    // A subclass can supply a different array on the second property read.
    let first = source.try_call(vec![])?;
    let nonempty = first.dereference().coerce_to_bool();
    drop(first);
    pending_exception()?;
    Ok(nonempty && valid_secrets(&source.try_call(vec![])?)?)
}

// Resolve at the first use of the corresponding PHP call site in each
// request. Keep disabled builtins and user functions on the PHP path.
macro_rules! builtin {
    ($name:literal) => {
        crate::values::builtin_function(concat!(r"symfony\component\httpfoundation\", $name), $name)
    };
}

mod canonical;

#[php_function]
pub fn symfony_rust_uri_builtin_parser() -> bool {
    builtin!("parse_url")
}

#[php_function]
pub fn symfony_rust_uri_builtin_digest() -> bool {
    builtin!("hash_hmac") && builtin!("base64_encode") && builtin!("rtrim") && builtin!("strtr")
}

#[php_function]
#[php(sensitive(secret, uri, version))]
pub fn symfony_rust_uri_digest(secret: &Zval, uri: &Zval, version: &Zval) -> PhpResult<Zval> {
    let key = bytes(secret).ok_or_else(|| PhpException::from("Expected a URI secret."))?;
    let uri = bytes(uri).ok_or_else(|| PhpException::from("Expected a URI string."))?;
    let version =
        version_bytes(version).ok_or_else(|| PhpException::from("Expected a URI version."))?;
    let encoded = digest(key, uri, version)?;
    let mut result = Zval::null();
    result.set_zend_string(ZendStr::new(encoded, false));
    Ok(result)
}

fn version_bytes(version: &Zval) -> Option<Option<&[u8]>> {
    if version.dereference().is_null() {
        Some(None)
    } else {
        Some(Some(bytes(version)?))
    }
}

fn digest(key: &[u8], uri: &[u8], version: Option<&[u8]>) -> PhpResult<[u8; 43]> {
    let mut mac = Hmac::<Sha256>::new_from_slice(key)
        .map_err(|_| PhpException::from("Invalid URI secret."))?;
    mac.update(uri);
    if let Some(token) = version {
        mac.update(b"\0");
        mac.update(token);
    }
    // A SHA-256 digest encodes to 43 unpadded Base64 characters.
    let mut encoded = [0; 43];
    URL_SAFE_NO_PAD
        .encode_slice(mac.finalize().into_bytes(), &mut encoded)
        .map_err(|_| PhpException::from("Invalid URI digest length."))?;
    Ok(encoded)
}

#[php_function]
#[php(sensitive(uri, version))]
pub fn symfony_rust_uri_payload(uri: &Zval, version: &Zval) -> PhpResult<Zval> {
    if version.dereference().is_null() {
        return Ok(copy(uri));
    }
    let uri = bytes(uri).ok_or_else(|| PhpException::from("Expected a URI string."))?;
    let version = bytes(version).ok_or_else(|| PhpException::from("Expected a URI version."))?;
    let mut payload = Vec::with_capacity(uri.len() + 1 + version.len());
    payload.extend_from_slice(uri);
    payload.push(0);
    payload.extend_from_slice(version);
    Ok(binary(payload))
}

fn field<'a>(url: &'a ZendHashTable, name: &str) -> Option<&'a Zval> {
    url.get(name)
        .map(Zval::dereference)
        .filter(|v| !v.is_null())
}

// Namespace overrides can supply objects or arrays. Leave those conversions
// to the original PHP expressions so warnings and callbacks occur in order.
fn prefix(url: &ZendHashTable, extra: usize) -> Option<Vec<u8>> {
    let host = field(url, "host");
    let path = field(url, "path");
    // Reserve room for the variable-length components and common delimiters.
    let capacity = [host, path]
        .into_iter()
        .flatten()
        .filter_map(bytes)
        .map(<[u8]>::len)
        .sum::<usize>();
    let mut result = Vec::with_capacity(capacity + extra + 16);
    if let Some(scheme) = field(url, "scheme") {
        result.extend_from_slice(bytes(scheme)?);
        result.extend_from_slice(b"://");
    } else if host.is_some() {
        result.extend_from_slice(b"//");
    }
    let user = field(url, "user");
    let pass = field(url, "pass");
    if let Some(user) = user {
        result.extend_from_slice(bytes(user)?);
    }
    if let Some(pass) = pass {
        result.push(b':');
        result.extend_from_slice(bytes(pass)?);
    }
    if user.is_some() || pass.is_some() {
        result.push(b'@');
    }
    if let Some(host) = host {
        result.extend_from_slice(bytes(host)?);
    }
    if let Some(port) = field(url, "port") {
        result.push(b':');
        if let Some(port) = port.long() {
            result.extend_from_slice(port.to_string().as_bytes());
        } else {
            result.extend_from_slice(bytes(port)?);
        }
    }
    if let Some(path) = path {
        result.extend_from_slice(bytes(path)?);
    }
    Some(result)
}

fn assemble(url: &ZendHashTable) -> Option<Vec<u8>> {
    let query = match field(url, "query") {
        Some(value) => bytes(value)?,
        None => b"".as_slice(),
    };
    let mut result = prefix(url, query.len())?;
    if !query.is_empty() && query != b"0" {
        result.push(b'?');
        result.extend_from_slice(query);
    }
    finish(url, result)
}

fn finish(url: &ZendHashTable, mut result: Vec<u8>) -> Option<Vec<u8>> {
    if let Some(fragment) = field(url, "fragment") {
        result.push(b'#');
        result.extend_from_slice(bytes(fragment)?);
    }
    Some(result)
}

#[php_function]
#[php(sensitive(url))]
pub fn symfony_rust_uri_build(url: &ZendHashTable) -> Zval {
    assemble(url).map_or_else(Zval::null, binary)
}

#[php_function]
#[php(sensitive(request, query))]
pub fn symfony_rust_uri_request(request: &Zval, query: &Zval) -> PhpResult<Zval> {
    // Concatenation reads a by-reference authority after evaluating the base URL.
    let object = request
        .dereference()
        .object()
        .ok_or_else(|| PhpException::from("Expected a request."))?;
    let host = object.try_call_method("getSchemeAndHttpHost", vec![])?;
    pending_exception()?;
    let base = object.try_call_method("getBaseUrl", vec![])?;
    pending_exception()?;
    let mut result = Vec::new();
    for value in [&host, &base] {
        result.extend_from_slice(
            bytes(value).ok_or_else(|| PhpException::from("Expected a request URL."))?,
        );
    }
    drop(host);
    drop(base);
    let path = request.call_method("getPathInfo", vec![])?;
    result.extend_from_slice(
        bytes(&path).ok_or_else(|| PhpException::from("Expected a request path."))?,
    );
    if query.dereference().coerce_to_bool() {
        result.push(b'?');
        result.extend_from_slice(
            bytes(query).ok_or_else(|| PhpException::from("Expected a request query."))?,
        );
    }
    Ok(binary(result))
}

fn test(calls: &ZendHashTable, name: &str) -> PhpResult<bool> {
    let result = cb(calls, name, vec![])?.dereference().coerce_to_bool();
    pending_exception()?;
    Ok(result)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_uri_sign(slots: &ZendHashTable) -> PhpResult {
    let owned = copy(Property::at(slots, 0)?.value());
    let calls = array(&owned)?;
    for (guard, property) in [("hash", "hashParameter"), ("expiry", "expirationParameter")] {
        if test(calls, guard)? {
            cb(calls, "conflict", vec![&property])?;
            return pending_exception();
        }
    }
    let expiration = Property::at(slots, 1)?;
    let expiration = expiration.value().dereference();
    if !expiration.is_null() {
        let seconds = match expiration.long() {
            Some(timestamp) => timestamp.to_string().into_zval(false)?,
            None => Zval::null(),
        };
        cb(calls, "expire", vec![&seconds])?;
        pending_exception()?;
    }
    cb(calls, "sign", vec![])?;
    pending_exception()
}

#[repr(i64)]
enum Status {
    Valid = 1,
    Invalid,
    Missing,
    Expired,
}

fn builtin_any(slots: &ZendHashTable) -> PhpResult<bool> {
    let mut mode = Property::at(slots, 2)?;
    if mode.value().dereference().is_null() {
        mode.set(builtin!("array_any").into_zval(false)?)?;
    }
    Ok(mode.value().dereference().coerce_to_bool())
}

fn matches(calls: &ZendHashTable, slots: &ZendHashTable) -> PhpResult<bool> {
    if !builtin_any(slots)? {
        return test(calls, "any");
    }
    let candidates = cb(calls, "candidates", vec![])?;
    let candidates = array(&candidates)?;
    let secrets = candidates
        .get(0)
        .ok_or_else(|| PhpException::from("Missing URI secrets."))?;
    let compare = candidates
        .get(1)
        .ok_or_else(|| PhpException::from("Missing URI comparator."))?;
    for (_, secret) in array(secrets.dereference())?.iter() {
        let matched = compare
            .try_call(vec![secret.dereference()])?
            .dereference()
            .coerce_to_bool();
        pending_exception()?;
        if matched {
            return Ok(true);
        }
    }
    Ok(false)
}

fn verify(slots: &ZendHashTable) -> PhpResult<Status> {
    let hash = Property::at(slots, 1)?;
    if bytes(hash.value()).is_none_or(<[u8]>::is_empty) {
        return Ok(Status::Missing);
    }
    let owned = copy(Property::at(slots, 0)?.value());
    let calls = array(&owned)?;
    cb(calls, "prepare", vec![])?;
    pending_exception()?;
    let verified = matches(calls, slots)?;
    pending_exception()?;
    if !verified {
        return Ok(Status::Invalid);
    }

    // Only consult the clock after a successful signature check.
    let expiration = cb(calls, "expiration", vec![])?;
    if expiration.dereference().is_null()
        || cb(calls, "fresh", vec![&expiration])?
            .dereference()
            .coerce_to_bool()
    {
        Ok(Status::Valid)
    } else {
        Ok(Status::Expired)
    }
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_uri_verify(slots: &ZendHashTable) -> PhpResult<i64> {
    if slots.len() == 8 {
        // Zero asks the adapter to use the scoped callbacks. No PHP work
        // has been executed by the direct path when it yields this result.
        return canonical::verify(slots).map(|status| status.map_or(0, |s| s as i64));
    }
    let status = verify(slots)?;
    pending_exception()?;
    Ok(status as i64)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    canonical::register(module)
        .function(wrap_function!(symfony_rust_uri_secrets))
        .function(wrap_function!(symfony_rust_uri_builtin_parser))
        .function(wrap_function!(symfony_rust_uri_builtin_digest))
        .function(wrap_function!(symfony_rust_uri_digest))
        .function(wrap_function!(symfony_rust_uri_payload))
        .function(wrap_function!(symfony_rust_uri_build))
        .function(wrap_function!(symfony_rust_uri_request))
        .function(wrap_function!(symfony_rust_uri_sign))
        .function(wrap_function!(symfony_rust_uri_verify))
}
