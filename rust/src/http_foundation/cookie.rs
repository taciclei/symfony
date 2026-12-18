mod parse;
mod render;
pub(super) mod session;
mod time;

use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::headers::{cb, text};
use crate::registry::{copy, pending_exception};

const RESERVED: &[u8] = b"=,; \t\r\n\x0b\x0c";

fn bytes(value: &Zval) -> PhpResult<&[u8]> {
    value
        .dereference()
        .zend_str()
        .map(|value| value.as_bytes())
        .ok_or_else(|| PhpException::from("Expected a cookie string."))
}

fn binary(value: Vec<u8>) -> Zval {
    let mut result = Zval::null();
    result.set_binary(value);
    result
}

#[php_function]
pub fn symfony_rust_cookie_name(name: &Zval, raw: bool, invalid: &Zval) -> PhpResult {
    if raw && bytes(name)?.iter().any(|byte| RESERVED.contains(byte)) {
        invalid.try_call(vec![])?;
        pending_exception()?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_cookie_attribute(value: &Zval, invalid: &Zval) -> PhpResult {
    if !value.dereference().is_null()
        && bytes(value)?
            .iter()
            .any(|byte| RESERVED[1..].contains(byte))
    {
        invalid.try_call(vec![])?;
        pending_exception()?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_cookie_prefix(
    name: &Zval,
    secure: &Zval,
    domain: &Zval,
    path: &Zval,
    http_only: bool,
    calls: &ZendHashTable,
) -> PhpResult {
    let name = bytes(name)?;
    if secure.dereference().is_false()
        && [b"__Secure-".as_slice(), b"__Host-", b"__Http-"]
            .iter()
            .any(|prefix| name.starts_with(prefix))
    {
        cb(calls, "secure", vec![])?;
        pending_exception()?;
    }
    if !http_only && (name.starts_with(b"__Http-") || name.starts_with(b"__Host-Http-")) {
        cb(calls, "http", vec![])?;
        pending_exception()?;
    }
    if name.starts_with(b"__Host-") {
        if !domain.dereference().is_null() && !bytes(domain)?.is_empty() {
            cb(calls, "domain", vec![])?;
            pending_exception()?;
        }
        if bytes(path)? != b"/" {
            cb(calls, "path", vec![])?;
            pending_exception()?;
        }
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_cookie_path(path: &Zval, falsey: bool) -> PhpResult<Zval> {
    if if falsey {
        !path.coerce_to_bool()
    } else {
        bytes(path)?.is_empty()
    } {
        text("/")
    } else {
        Ok(copy(path))
    }
}

#[php_function]
pub fn symfony_rust_cookie_same_site(value: &Zval, invalid: &Zval) -> PhpResult<Zval> {
    if value.dereference().is_null() || bytes(value)?.is_empty() {
        return Ok(Zval::null());
    }
    let value = bytes(value)?.to_ascii_lowercase();
    if !matches!(value.as_slice(), b"lax" | b"strict" | b"none") {
        invalid.try_call(vec![])?;
        pending_exception()?;
    }
    Ok(binary(value))
}

// An ordinary session cookie with an already normalized SameSite value
// needs no date parser or temporary clone. Prefix validation and all
// virtual calls keep the ordered constructor on the PHP side.
#[php_function]
pub fn symfony_rust_cookie_session(
    name: &Zval,
    path: &Zval,
    domain: &Zval,
    raw: bool,
    same_site: &Zval,
) -> bool {
    let Some(name) = name.zend_str().map(|s| s.as_bytes()) else {
        return false;
    };
    if name.is_empty()
        || name.starts_with(b"__")
        || (raw && name.iter().any(|b| RESERVED.contains(b)))
    {
        return false;
    }
    for field in [path, domain] {
        if field.is_null() {
            continue;
        }
        let Some(value) = field.zend_str() else {
            return false;
        };
        if value.as_bytes().iter().any(|b| RESERVED[1..].contains(b)) {
            return false;
        }
    }
    if !same_site.is_null()
        && !same_site
            .zend_str()
            .is_some_and(|s| matches!(s.as_bytes(), b"lax" | b"strict" | b"none"))
    {
        return false;
    }
    macro_rules! standard {
        ($name:literal) => {
            crate::values::builtin_function(
                concat!(r"symfony\component\httpfoundation\", $name),
                $name,
            )
        };
    }
    standard!("strpbrk")
        && standard!("is_numeric")
        && standard!("str_starts_with")
        && standard!("strtolower")
}

#[php_function]
pub fn symfony_rust_cookie_init(name: &Zval, path: &Zval, calls: &ZendHashTable) -> PhpResult {
    cb(calls, "name", vec![])?;
    pending_exception()?;
    if bytes(name)?.is_empty() {
        cb(calls, "empty", vec![])?;
        pending_exception()?;
    }
    for operation in ["path_attribute", "domain_attribute"] {
        cb(calls, operation, vec![])?;
        pending_exception()?;
    }
    cb(
        calls,
        "prefix",
        vec![&symfony_rust_cookie_path(path, true)?],
    )?;
    pending_exception()?;
    cb(calls, "expires", vec![])?;
    pending_exception()?;
    cb(calls, "path", vec![&symfony_rust_cookie_path(path, true)?])?;
    pending_exception()?;
    cb(calls, "same_site", vec![])?;
    pending_exception()
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    time::register(render::register(parse::register(module)))
        .function(wrap_function!(symfony_rust_cookie_name))
        .function(wrap_function!(symfony_rust_cookie_attribute))
        .function(wrap_function!(symfony_rust_cookie_prefix))
        .function(wrap_function!(symfony_rust_cookie_path))
        .function(wrap_function!(symfony_rust_cookie_same_site))
        .function(wrap_function!(symfony_rust_cookie_session))
        .function(wrap_function!(symfony_rust_cookie_init))
}
