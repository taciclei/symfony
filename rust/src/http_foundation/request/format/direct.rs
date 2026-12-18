use super::super::prepare::string;
use super::{subtype, suffix, without_parameters};
use crate::http_foundation::{dense_buckets, packed};
use crate::registry::copy;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::mem::MaybeUninit;

unsafe extern "C" {
    fn symfony_zend_format_key(result: &mut MaybeUninit<Zval>, key: &ZendStr);
}

// A false result asks the adapter to run the scoped operations. A null
// result is a successful lookup without a matching format.
fn finish(out: &mut MaybeUninit<Zval>, value: Option<Zval>) {
    out.write(value.unwrap_or_else(|| {
        let mut flag = Zval::null();
        flag.set_bool(false);
        flag
    }));
}

fn registered_suffix(map: &ZendHashTable, value: &[u8]) -> Option<Zval> {
    let key = std::str::from_utf8(suffix(value)?).ok()?;
    map.get(key).filter(|v| v.is_string()).map(copy)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_suffix_read(out: &mut MaybeUninit<Zval>, mime: &Zval, suffixes: &Zval) {
    let selected = mime.dereference().zend_str().and_then(|mime| {
        let raw = mime.as_bytes();
        registered_suffix(
            suffixes.dereference().array()?,
            without_parameters(raw).unwrap_or(raw),
        )
    });
    out.write(selected.unwrap_or_else(Zval::null));
}

// Keep the scan synchronous. An initialization hook, invalid row or sparse
// table must be handled before exposing any result to the PHP caller.
fn resolve(
    formats: &ZendHashTable,
    raw: Option<&[u8]>,
    suffixes: &ZendHashTable,
    fallback: bool,
) -> Option<Zval> {
    let canonical = raw.and_then(without_parameters);
    let mut exact = None;
    let mut matched = None;
    for entry in dense_buckets(formats)? {
        // SAFETY: A dense bucket owns its string key for this borrow.
        // Numeric aliases require PHP's original return coercion.
        let key = unsafe { entry.key.as_ref() }?;
        for item in packed(entry.val.dereference().array()?)? {
            let item = item.dereference();
            if let Some(value) = item.zend_str() {
                let bytes = value.as_bytes();
                if raw == Some(bytes) {
                    exact = Some(key);
                } else if canonical == Some(bytes) {
                    matched = Some(key);
                }
            } else if raw.is_none() && item.is_null() {
                exact = Some(key);
            }
        }
    }
    if let Some(key) = exact.or(matched)
        && !key.as_bytes().is_empty()
        && key.as_bytes() != b"0"
    {
        let mut result = MaybeUninit::uninit();
        // SAFETY: The live bucket owns this key. Zend initializes the
        // result and retains the original string, including interned keys.
        return Some(unsafe {
            symfony_zend_format_key(&mut result, key);
            result.assume_init()
        });
    }
    let Some(value) = canonical.or(raw) else {
        return Some(Zval::null());
    };
    if let Some(format) = registered_suffix(suffixes, value) {
        return Some(format);
    }
    if fallback && let Some(name) = subtype(value) {
        return Some(string(name));
    }
    Some(Zval::null())
}

#[unsafe(no_mangle)]
extern "C" fn symfony_format_read(
    out: &mut MaybeUninit<Zval>,
    formats: &Zval,
    mime: &Zval,
    suffixes: &Zval,
    fallback: bool,
) {
    let mime = mime.dereference();
    let value = formats.dereference().array().and_then(|formats| {
        let raw = if mime.is_null() {
            None
        } else {
            Some(mime.zend_str()?.as_bytes())
        };
        resolve(formats, raw, suffixes.dereference().array()?, fallback)
    });
    finish(out, value);
}

#[unsafe(no_mangle)]
extern "C" fn symfony_mime_read(out: &mut MaybeUninit<Zval>, row: Option<&Zval>, all: bool) {
    let Some(value) = row.map(Zval::dereference).filter(|v| !v.is_null()) else {
        out.write(if all { Zval::new_array() } else { Zval::null() });
        return;
    };
    let result = value.array().and_then(|list| {
        if all {
            return Some(copy(value));
        }
        let first = list.get_index(0)?.dereference();
        (first.is_string() || first.is_null()).then(|| copy(first))
    });
    finish(out, result);
}

#[repr(i32)]
enum FormatRead {
    Scoped = -1,
    Resolve = 0,
    Cached = 1,
}

// A route can cache any string. When negotiating a preferred response,
// PHP continues to the Accept header for an empty string or "0".
#[unsafe(no_mangle)]
extern "C" fn symfony_format_cache_state(value: &Zval, preferred: bool) -> FormatRead {
    if value.is_null() {
        FormatRead::Resolve
    } else if value.is_string() && (!preferred || value.coerce_to_bool()) {
        FormatRead::Cached
    } else {
        FormatRead::Scoped
    }
}

// Missing and explicit null both mean that the caller may supply a default.
// Non-string values require PHP's original typed property assignment.
#[unsafe(no_mangle)]
extern "C" fn symfony_route_format<'a>(
    attributes: &'a ZendHashTable,
    missing: &'a Zval,
) -> Option<&'a Zval> {
    let value = attributes.get("_format").unwrap_or(missing).dereference();
    (value.is_null() || value.is_string()).then_some(value)
}

// Only null, unaliased PHP cache slots can receive the final result.
// Reject a falsey route so the original incremental writes remain visible.
fn preferred(route: &Zval, accepted: &Zval, formats: &Zval, suffixes: &Zval) -> Option<Zval> {
    let route = route.dereference();
    if !route.is_null() {
        return (route.is_string() && route.coerce_to_bool()).then(|| copy(route));
    }
    let types = packed(accepted.dereference().array()?)?;
    for mime in types {
        let mime = mime.dereference().zend_str()?.as_bytes();
        let name = resolve(
            formats.dereference().array()?,
            Some(mime),
            suffixes.dereference().array()?,
            false,
        )?;
        if name.is_string() {
            return Some(name);
        }
    }
    Some(Zval::null())
}

#[unsafe(no_mangle)]
extern "C" fn symfony_preferred_select(
    result: &mut MaybeUninit<Zval>,
    route: &Zval,
    accepted: &Zval,
    formats: &Zval,
    suffixes: &Zval,
) -> bool {
    let Some(value) = preferred(route, accepted, formats, suffixes) else {
        return false;
    };
    result.write(value);
    true
}
