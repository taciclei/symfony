use super::normalize_byte;
use ext_php_rs::types::{ZendHashTable, Zval};

unsafe extern "C" {
    fn symfony_zend_header_find(
        headers: *const ZendHashTable,
        bytes: *const u8,
        length: usize,
    ) -> *const Zval;
}

// A present empty list still satisfies has(). A malformed field needs the
// scoped reader so PHP can report the original warning or return type error.
enum Field<'a> {
    Missing,
    Present(&'a Zval),
    Scoped,
}

#[inline]
fn lookup<'a>(headers: &'a Zval, key: &Zval, response: bool) -> Field<'a> {
    let (Some(table), Some(name)) = (headers.array(), key.zend_str()) else {
        return Field::Scoped;
    };
    let bytes = name.as_bytes();
    let mut scratch = [0; 128];
    let mut long;
    let normalized = if let Some(slice) = scratch.get_mut(..bytes.len()) {
        slice
    } else {
        long = vec![0; bytes.len()];
        long.as_mut_slice()
    };
    for (out, byte) in normalized.iter_mut().zip(bytes) {
        *out = normalize_byte(byte);
    }
    if response && normalized == b"set-cookie" {
        return Field::Scoped;
    }

    // SAFETY: Zend reads the bytes synchronously and returns either a
    // slot rooted by the live header map or null. No callback runs here.
    let slot =
        unsafe { symfony_zend_header_find(table, normalized.as_ptr(), normalized.len()).as_ref() };
    match slot {
        None => Field::Missing,
        Some(value) => Field::Present(value.dereference()),
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_header_values<'a>(
    headers: &'a Zval,
    key: &Zval,
    empty: &'a Zval,
    response: bool,
) -> Option<&'a Zval> {
    if key.dereference().is_null() {
        return Some(headers);
    }
    match lookup(headers, key, response) {
        Field::Missing => Some(empty),
        Field::Present(value) if value.is_null() => Some(empty),
        Field::Present(value) if value.is_array() => Some(value),
        _ => None,
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_header_first<'a>(
    headers: &'a Zval,
    key: &Zval,
    default: &'a Zval,
    response: bool,
) -> Option<&'a Zval> {
    first_value(lookup(headers, key, response), default)
}

// Location is already normalized and cannot be the synthesized cookie
// header. Reuse get() semantics without allocating a PHP string key.
#[unsafe(no_mangle)]
extern "C" fn symfony_status_location<'a>(
    headers: &'a ZendHashTable,
    missing: &'a Zval,
) -> Option<&'a Zval> {
    let field = match headers.get("location") {
        Some(value) => Field::Present(value.dereference()),
        None => Field::Missing,
    };
    first_value(field, missing)
}

#[inline]
fn first_value<'a>(field: Field<'a>, default: &'a Zval) -> Option<&'a Zval> {
    let first = match field {
        Field::Scoped => return None,
        Field::Missing => default.dereference(),
        Field::Present(list) => {
            let values = list.array()?;
            if values.is_empty() {
                default.dereference()
            } else {
                // A nonempty sparse list without index zero must warn.
                values.get_index(0)?.dereference()
            }
        }
    };
    (first.is_string() || first.is_null()).then_some(first)
}

// Negative results ask the adapter to perform the observable PHP calls.
#[unsafe(no_mangle)]
extern "C" fn symfony_header_exists(headers: &Zval, key: &Zval, response: bool) -> i32 {
    match lookup(headers, key, response) {
        Field::Scoped => -1,
        Field::Missing => 0,
        Field::Present(_) => 1,
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_header_includes(
    headers: &Zval,
    key: &Zval,
    needle: &Zval,
    response: bool,
) -> i32 {
    let values = match lookup(headers, key, response) {
        Field::Missing => return 0,
        Field::Present(list) => list.array(),
        Field::Scoped => None,
    };
    let (Some(values), Some(needle)) = (values, needle.zend_str()) else {
        return -1;
    };
    let matches = |value: &Zval| {
        value
            .zend_str()
            .is_some_and(|s| s.as_bytes() == needle.as_bytes())
    };
    if let Some(items) = super::super::packed(values) {
        return i32::from(items.iter().any(matches));
    }
    i32::from(values.iter().any(|(_, value)| matches(value)))
}
