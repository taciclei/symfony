use super::{classify, forbidden, listed, upper_string};
use crate::values::builtin_function;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::{mem::MaybeUninit, ptr};

unsafe extern "C" {
    fn symfony_zend_http_policy(
        request: &Zval,
        allowed: &mut *const Zval,
        enabled: &mut *const Zval,
    ) -> bool;
    fn symfony_zend_http_headers(request: &Zval) -> *const Zval;
    fn symfony_zend_http_input(request: &Zval, body: bool) -> *const Zval;
}

#[unsafe(no_mangle)]
extern "C" fn symfony_http_builtins() -> bool {
    builtin_function(r"symfony\component\httpfoundation\strtoupper", "strtoupper")
        && builtin_function(r"symfony\component\httpfoundation\strspn", "strspn")
}

// The outer Option asks the scoped reader to handle an observable access.
// The inner Option distinguishes an absent key from a present null value.
fn parameter(request: &Zval, body: bool) -> Option<Option<&Zval>> {
    // SAFETY: The caller has verified the Request. Zend lends its initialized
    // InputBag map for this operation. No PHP callback can run during the read.
    let map = unsafe { symfony_zend_http_input(request, body).as_ref()? }.array()?;
    let value = map.get("_method").map(Zval::dereference);
    value
        .is_none_or(|v| v.is_null() || v.is_scalar())
        .then_some(value)
}

fn header(request: &Zval) -> Option<Option<&Zval>> {
    // SAFETY: This borrows only a verified concrete HeaderBag on the same
    // live request. A lazy object or a custom reader requires the scoped path.
    let map = unsafe { symfony_zend_http_headers(request).as_ref()? }.array()?;
    let Some(list) = map.get("x-http-method-override") else {
        return Some(None);
    };
    let list = list.dereference().array()?;
    if list.is_empty() {
        return Some(None);
    }
    let value = list.get_index(0)?.dereference();
    (value.is_string() || value.is_null()).then_some(Some(value))
}

fn post(request: &Zval, real: Zval) -> Option<Zval> {
    let (mut allowed, mut enabled) = (ptr::null(), ptr::null());
    // SAFETY: Both pointers refer to entries in the verified, request-local
    // static member table. No callback or mutation occurs while borrowed.
    let (allowed, enabled) = unsafe {
        if !symfony_zend_http_policy(request, &mut allowed, &mut enabled) {
            return None;
        }
        (
            allowed.as_ref()?.dereference(),
            enabled.as_ref()?.dereference(),
        )
    };
    let allowed = if allowed.is_null() {
        None
    } else {
        Some(allowed.array()?)
    };
    if allowed.is_some_and(ZendHashTable::is_empty) {
        return Some(real);
    }
    let mut value = header(request)?;
    if value.is_none_or(|v| !v.coerce_to_bool()) && enabled.bool()? {
        // PHP evaluates the query default even when the body has the key.
        let query = parameter(request, false)?;
        value = parameter(request, true)?.or(query);
    }
    let Some(value) = value.filter(|v| v.is_string()) else {
        return Some(real);
    };
    let method = upper_string(value)?;
    let bytes = method.zend_str()?.as_bytes();
    if forbidden(bytes) || allowed.is_some_and(|list| !listed(list, &method)) {
        return Some(real);
    }
    // Invalid tokens need the original throw site with POST already visible.
    bytes.iter().all(u8::is_ascii_uppercase).then_some(method)
}

fn resolve(request: &Zval, parameters: &ZendHashTable, real: bool) -> Option<Zval> {
    let Some(value) = parameters.get("REQUEST_METHOD") else {
        let mut default = Zval::null();
        default.set_zend_string(ZendStr::new(b"GET", false));
        return Some(default);
    };
    let method = upper_string(value.dereference())?;
    if !real && method.zend_str()?.as_bytes() == b"POST" {
        return post(request, method);
    }
    Some(method)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_http_resolve(
    request: &Zval,
    parameters: &ZendHashTable,
    real: bool,
    result: &mut MaybeUninit<Zval>,
) {
    // Transfer one owned string or null. An inconclusive read must never
    // publish an intermediate method before the scoped reader takes over.
    result.write(resolve(request, parameters, real).unwrap_or_else(Zval::null));
}

#[unsafe(no_mangle)]
extern "C" fn symfony_http_classify(method: &Zval, kind: &Zval, expected: &Zval) -> i32 {
    let Some(kind) = kind.dereference().zend_str() else {
        return -1;
    };
    classify(method, kind.as_bytes(), expected.dereference()).map_or(-1, i32::from)
}
