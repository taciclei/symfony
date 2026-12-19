use crate::values::builtin_function;
use ext_php_rs::types::{ZendStr, Zval};
use std::mem::MaybeUninit;

unsafe extern "C" {
    fn symfony_zend_body_stream(content: &Zval, resource: bool, result: &mut Zval) -> bool;
    fn symfony_zend_body_json(content: &Zval, result: &mut Zval) -> bool;
}

#[unsafe(no_mangle)]
extern "C" fn symfony_body_builtins() -> bool {
    macro_rules! standard {
        ($name:literal) => {
            builtin_function(concat!(r"symfony\component\httpfoundation\", $name), $name)
        };
    }
    standard!("rewind")
        && standard!("stream_get_contents")
        && standard!("fopen")
        && standard!("fwrite")
        && standard!("get_debug_type")
}

fn read(content: &Zval, resource: bool) -> Option<Zval> {
    if content.is_string() && !resource {
        return Some(content.shallow_clone());
    }
    if !content.is_resource() && !content.is_string() {
        // php://input can be replaced and the cache write can hit a typed reference.
        return None;
    }
    let mut value = Zval::null();
    // SAFETY: The bridge restricts operations to the standard memory streams
    // without user filters. A successful read owns a string or resource.
    unsafe { symfony_zend_body_stream(content, resource, &mut value) }.then_some(value)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_body_read(content: &Zval, resource: bool, result: &mut MaybeUninit<Zval>) {
    if !resource && (content.is_null() || content.is_false()) {
        // Only PHP can open the current php://input wrapper and publish
        // through a possibly referenced property. Never read it twice.
        let mut input = Zval::new();
        input.set_bool(true);
        result.write(input);
        return;
    }
    result.write(read(content, resource).unwrap_or_else(Zval::null));
}

// Keep the wire values disjoint. An array is a successful decode, true asks
// PHP to clone the live form, false denotes an empty body and a string names
// an invalid scalar. Null delegates observable reads to the scoped adapter.
fn decode(form: Option<&Zval>, content: &Zval, payload: bool) -> Option<Zval> {
    let mut value = Zval::null();
    if payload {
        // The form takes precedence over any stream, even a malformed one.
        if !form?.array()?.is_empty() {
            value.set_bool(true);
            return Some(value);
        }
    }
    let site = super::json_site(payload);
    // A custom decoder must receive the original stream exactly once.
    // Probing an empty stream must not bind the decoder prematurely.
    if content.is_resource() && !site.standard(false) {
        return None;
    }
    let stream;
    let data = if content.is_string() {
        content
    } else {
        stream = read(content, false)?;
        &stream
    };
    let bytes = data.zend_str()?.as_bytes();
    if bytes.is_empty() {
        value.set_bool(false);
        return Some(value);
    }
    if !super::resolve(site, payload) {
        return None;
    }
    if matches!(bytes.first(), Some(b'[' | b'{')) {
        if let Some(collection) = super::compact::collection(bytes) {
            return Some(collection);
        }
    } else if super::integer::wide(bytes) {
        return Some(diagnostic("string", payload));
    } else if let Some(kind) = super::scalar::kind(bytes) {
        return Some(diagnostic(kind, payload));
    }
    // SAFETY: The checked string stays rooted for PHP's JSON decoder. It
    // writes to an independent zval and leaves decode exceptions pending.
    if !unsafe { symfony_zend_body_json(data, &mut value) } {
        return None;
    }
    if !value.is_array() {
        let kind = if value.is_null() {
            "null"
        } else if value.is_bool() {
            "bool"
        } else if value.is_long() {
            "int"
        } else if value.is_double() {
            "float"
        } else {
            "string"
        };
        return Some(diagnostic(kind, payload));
    }
    Some(value)
}

fn diagnostic(kind: &str, payload: bool) -> Zval {
    // body_content has checked the builtin before any stream was read.
    // Remember it only when the method actually needs a scalar diagnostic.
    let site = super::type_site(payload);
    if !site.bound() && super::reader(payload) {
        site.remember();
    }
    let mut value = Zval::null();
    value.set_zend_string(ZendStr::new(kind.as_bytes(), false));
    value
}

#[unsafe(no_mangle)]
extern "C" fn symfony_body_decode(
    form: Option<&Zval>,
    content: &Zval,
    payload: bool,
    result: &mut MaybeUninit<Zval>,
) {
    result.write(decode(form, content, payload).unwrap_or_else(Zval::null));
}
