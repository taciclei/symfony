use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb};
use super::bytes;
use crate::registry::{array, assign, copy, pending_exception};
use crate::values::CheckedCall;

use crate::http_foundation::request;
use ext_php_rs::types::ZendStr;

fn first<'a>(headers: &'a ZendHashTable, name: &str) -> Option<Option<&'a [u8]>> {
    let Some(row) = headers.get(name) else {
        return Some(None);
    };
    let items = row.array()?;
    if items.is_empty() {
        return Some(None);
    }
    let value = items.get_index(0)?.dereference();
    if value.is_null() {
        return Some(None);
    }
    Some(Some(value.zend_str()?.as_bytes()))
}

fn strip_weak(tag: &[u8]) -> &[u8] {
    tag.strip_prefix(b"W/").unwrap_or(tag)
}

// Whitespace belongs to the separator around commas. The first leading
// and last trailing bytes are significant for Request::getETags().
fn tags_match(raw: &[u8], etag: &[u8]) -> Option<bool> {
    let mut found = false;
    let mut pieces = raw.split(|b| *b == b',').peekable();
    let mut first = true;
    while let Some(mut item) = pieces.next() {
        if !first {
            item = item.trim_ascii_start();
        }
        if pieces.peek().is_some() {
            item = item.trim_ascii_end();
        }
        first = false;
        if !item.is_empty() {
            found = true;
            let tag = strip_weak(item);
            if tag == b"*" || tag == strip_weak(etag) {
                return Some(true);
            }
        }
    }
    found.then_some(false)
}

fn conditional(method: &ZendStr, headers: &ZendHashTable, request: &ZendHashTable) -> Option<bool> {
    if !request::cacheable_method(method.as_bytes()) {
        return Some(false);
    }
    let last = first(headers, "last-modified")?;
    let since = first(request, "if-modified-since")?;
    let tags = first(request, "if-none-match")?;
    if let Some(raw) = tags {
        if raw.len() > 512 || !raw.is_ascii() || raw.contains(&11) {
            return None;
        }
        if let Some(etag) = first(headers, "etag")?
            && let Some(result) = tags_match(raw, etag)
        {
            return Some(result);
        }
    } else if request.get("if-none-match").is_some() {
        // A null first element can raise a preg_split deprecation.
        return None;
    }
    if since.is_some() && last.is_some() {
        return None;
    }
    Some(false)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_response_conditional(
    method: &ZendStr,
    headers: &ZendHashTable,
    request: &ZendHashTable,
) -> i32 {
    conditional(method, headers, request).map_or(-1, i32::from)
}

const REMOVE: [&str; 7] = [
    "Allow",
    "Content-Encoding",
    "Content-Language",
    "Content-Length",
    "Content-MD5",
    "Content-Type",
    "Last-Modified",
];

#[repr(C)]
struct Field {
    name: *const u8,
    len: usize,
}

unsafe extern "C" {
    fn symfony_zend_remove_response_fields(
        response: &Zval,
        names: *const Field,
        count: usize,
    ) -> bool;
}

fn prune(response: &Zval) -> bool {
    let fields = REMOVE.map(|name| Field {
        name: name.as_ptr(),
        len: name.len(),
    });
    // SAFETY: Each field points to a static ASCII literal. Zend consumes
    // this list synchronously and validates every slot before deletion.
    unsafe { symfony_zend_remove_response_fields(response, fields.as_ptr(), fields.len()) }
}

fn weak(value: &Zval) -> PhpResult<Zval> {
    if value.dereference().is_string() {
        let value = bytes(value)?;
        let mut result = Zval::null();
        result.set_binary(strip_weak(value).to_vec());
        return Ok(result);
    }
    if builtin("strncmp", vec![value, &"W/", &2_i64])?.long() == Some(0) {
        return builtin("substr", vec![value, &2_i64]);
    }
    Ok(copy(value))
}

#[php_function]
pub fn symfony_rust_http_response_not_modified(
    response: &Zval,
    request: &Zval,
    calls: &ZendHashTable,
) -> PhpResult<bool> {
    if !request
        .call_method("isMethodCacheable", vec![])?
        .coerce_to_bool()
    {
        return Ok(false);
    }
    let last_modified = copy(&cb(calls, "last", vec![])?);
    let modified_since = copy(&cb(calls, "since", vec![])?);
    let tags = copy(&request.call_method("getETags", vec![])?);
    let etag = if tags.coerce_to_bool() {
        copy(&response.call_method("getEtag", vec![])?)
    } else {
        Zval::null()
    };
    let mut matched = false;
    if !etag.is_null() {
        let etag = weak(&etag)?;
        let mut item = cb(calls, "item", vec![])?;
        if !item.is_reference() {
            return Err(PhpException::from("Expected an entity tag reference."));
        }
        for (_, value) in array(&tags)?.iter() {
            assign(&mut item, copy(value))?;
            let normalized = weak(&item)?;
            assign(&mut item, normalized)?;
            if item.dereference().is_string() {
                let value = bytes(&item)?;
                if value == bytes(&etag)? || value == b"*" {
                    matched = true;
                    break;
                }
            }
        }
    } else if modified_since.coerce_to_bool() && last_modified.coerce_to_bool() {
        matched = cb(calls, "date", vec![])?.coerce_to_bool();
    }
    if matched {
        response.call_method("setNotModified", vec![])?;
        pending_exception()?;
    }
    Ok(matched)
}

#[php_function]
pub fn symfony_rust_http_response_make_not_modified(response: &Zval, headers: &Zval) -> PhpResult {
    response.call_method("setStatusCode", vec![&304_i64])?;
    pending_exception()?;
    response.call_method("setContent", vec![&Zval::null()])?;
    pending_exception()?;
    if prune(response) {
        return Ok(());
    }
    for name in REMOVE {
        headers
            .try_call(vec![])?
            .call_method("remove", vec![&name])?;
        pending_exception()?;
    }
    Ok(())
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_http_response_not_modified))
        .function(wrap_function!(symfony_rust_http_response_make_not_modified))
}
