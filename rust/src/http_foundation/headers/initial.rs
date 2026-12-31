use super::super::dense_buckets;
use super::normalize_byte;
use base64::{Engine as _, engine::general_purpose::STANDARD};
use ext_php_rs::boxed::ZBox;
use ext_php_rs::ffi::Bucket;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

use std::cell::Cell;

macro_rules! standard {
    ($name:literal) => {
        crate::values::builtin_function(concat!(r"symfony\component\httpfoundation\", $name), $name)
    };
}

mod response;

pub(in crate::http_foundation) use response::explicit;

thread_local! {
    static SERVER_FUNCTIONS: Cell<u8> = const { Cell::new(0) };
}

pub(in crate::http_foundation) fn reset() {
    SERVER_FUNCTIONS.set(0);
}

unsafe extern "C" {
    fn symfony_zend_initial_cache(bag: &Zval) -> bool;
    fn symfony_zend_header_insert(
        result: *mut ZendHashTable,
        source: *mut ZendStr,
        name: *const u8,
        length: usize,
        value: *const Zval,
        as_list: bool,
    );
    fn zend_double_to_str(value: f64) -> *mut ZendStr;
}

// HeaderBag::set() stores a number or a flag as its PHP string. Other
// values, and NAN with its warning, keep the ordered PHP calls.
fn scalar(value: &Zval) -> Option<Zval> {
    if !value.is_scalar() {
        return None;
    }
    let mut result = Zval::null();
    if let Some(number) = value.long() {
        result.set_zend_string(ZendStr::new(itoa::Buffer::new().format(number), false));
    } else if let Some(flag) = value.bool() {
        result.set_zend_string(ZendStr::new(if flag { "1" } else { "" }, false));
    } else {
        let number = value.double().filter(|number| !number.is_nan())?;
        // SAFETY: Zend returns a new string owned by the caller.
        result.set_zend_string(unsafe { ZBox::from_raw(zend_double_to_str(number)) });
    }
    Some(result)
}

// array_values() copies these items without any conversion.
fn plain(value: &Zval) -> bool {
    value.is_scalar() || value.is_null()
}

pub(in crate::http_foundation) fn key(entry: &Bucket) -> Option<&[u8]> {
    // SAFETY: The unmodified input array owns each non-null key.
    unsafe { entry.key.as_ref() }.map(|name| name.as_bytes())
}

pub(in crate::http_foundation) fn insert(
    result: &mut ZendHashTable,
    name: &[u8],
    value: &Zval,
    as_list: bool,
) {
    // SAFETY: Zend copies the bytes and value into a fresh table. All input
    // values remain rooted, so replacing a duplicate cannot run user code.
    unsafe {
        symfony_zend_header_insert(
            result,
            std::ptr::null_mut(),
            name.as_ptr(),
            name.len(),
            value,
            as_list,
        );
    }
}

/// Insert under a name that may already be the one of a string.
fn insert_field(
    result: &mut ZendHashTable,
    source: *mut ZendStr,
    name: &[u8],
    value: &Zval,
    as_list: bool,
) {
    // SAFETY: As above. A live array owns the source and Zend only retains it.
    unsafe {
        // Most names start with an uppercase letter. Skip their comparison.
        let source = match source.as_ref() {
            Some(text) if text.as_bytes().first() == name.first() => source,
            _ => std::ptr::null_mut(),
        };
        symfony_zend_header_insert(result, source, name.as_ptr(), name.len(), value, as_list);
    }
}

#[php_function]
#[php(sensitive(headers))]
pub fn symfony_rust_header_map(headers: &ZendHashTable) -> Zval {
    normalize(headers, None).map_or_else(Zval::null, |map| map.headers)
}

#[php_function]
#[php(sensitive(bag, headers))]
pub fn symfony_rust_header_initial(bag: &Zval, headers: &ZendHashTable) -> Zval {
    normalize(headers, Some(bag.dereference())).map_or_else(Zval::null, |map| map.headers)
}

// Zend roots both arguments through the whole normalization. Publish the
// map only after every field qualifies for construction without callbacks.
#[unsafe(no_mangle)]
extern "C" fn symfony_initial_headers(
    result: &mut std::mem::MaybeUninit<Zval>,
    bag: &Zval,
    headers: &ZendHashTable,
) -> bool {
    // Only the plain map can go directly into the verified empty property.
    // The PHP adapter owns cache parsing and replay of observable writes.
    match normalize(headers, Some(bag)) {
        Some(map) => {
            result.write(map.headers);
            !map.parse_cache
        }
        None => {
            result.write(Zval::null());
            false
        }
    }
}

struct InitialHeaders {
    headers: Zval,
    parse_cache: bool,
}

// Build a private map until we know no coercion, virtual set() or cache
// parsing can observe the intermediate writes. None asks for ordered replay.
// Find the values that only PHP can store before any copy.
fn refused(entry: &Bucket) -> bool {
    let value = entry.val.dereference();
    key(entry).is_none()
        || value.is_object()
        || value.double().is_some_and(f64::is_nan)
        || value.array().is_some_and(|items| {
            items.nNumOfElements != items.nNumUsed
                || items.nNextFreeElement != items.nNumUsed.into()
        })
}

fn normalize(headers: &ZendHashTable, bag: Option<&Zval>) -> Option<InitialHeaders> {
    let mut parse_cache = false;
    let entries = dense_buckets(headers)?;
    if entries.iter().any(refused) {
        return None;
    }
    let mut result = ZendHashTable::with_capacity(headers.nNumUsed);
    let mut scratch = [0; 128];
    for entry in entries {
        let name = key(entry)?;
        if entry.val.is_indirect() {
            return None;
        }
        let mut value = entry.val.dereference();
        let list = value.array();
        let text;
        if let Some(items) = list {
            // array_values() returns packed lists unchanged. A trailing
            // deletion can still leave a different next integer key.
            if bag.is_none()
                || items.nNextFreeElement != items.nNumUsed.into()
                || !super::super::packed(items).is_some_and(|row| row.iter().all(plain))
                || !standard!("array_values")
            {
                return None;
            }
        } else if !value.is_string() && !value.is_null() {
            text = scalar(value)?;
            value = &text;
        }
        let mut long;
        let normalized = if let Some(bytes) = scratch.get_mut(..name.len()) {
            bytes
        } else {
            long = vec![0; name.len()];
            long.as_mut_slice()
        };
        for (byte, original) in normalized.iter_mut().zip(name) {
            *byte = normalize_byte(original);
        }
        if normalized == b"cache-control" {
            // Only a single, plain field can be parsed after publication.
            // A second spelling must replay both assignments in input order.
            if parse_cache {
                return None;
            }
            let bag = bag?;
            parse_cache = true;
            let line = value.zend_str()?;
            // SAFETY: The live argument roots the bag. The bridge only
            // inspects class metadata and backed fields without callbacks.
            if !unsafe { symfony_zend_initial_cache(bag) }
                || !standard!("implode")
                || !standard!("strtr")
                || line
                    .as_bytes()
                    .iter()
                    .any(|b| !(b' '..=b'~').contains(b) || matches!(b, b'"' | b'\\'))
                || line
                    .as_bytes()
                    .split(|&b| b == b',')
                    .any(|part| part.iter().filter(|&&b| b == b'=').nth(1).is_some())
            {
                return None;
            }
        }
        insert_field(
            &mut result,
            entry.key.cast(),
            normalized,
            value,
            list.is_none(),
        );
    }
    let mut output = Zval::null();
    output.set_hashtable(result);
    Some(InitialHeaders {
        headers: output,
        parse_cache,
    })
}

fn string(bytes: &[u8]) -> Zval {
    let mut value = Zval::null();
    value.set_zend_string(ZendStr::new(bytes, false));
    value
}

// Functions already reached by a previous extraction. Each one keeps its
// binding until the end of the request, like the call sites of the PHP code.
const FIELDS: u8 = 1;
const ENCODE: u8 = 2;
const COMPARE: u8 = 4;
const DECODE: u8 = 8;

fn bound(function: u8, check: impl FnOnce() -> bool) -> bool {
    let known = SERVER_FUNCTIONS.get();
    if known & function != 0 {
        return true;
    }
    let found = check();
    if found {
        SERVER_FUNCTIONS.set(known | function);
    }
    found
}

/// base64_decode() without its strict mode: other bytes are ignored.
fn decode(text: &[u8]) -> Vec<u8> {
    let mut output = Vec::with_capacity(text.len() / 4 * 3 + 2);
    let (mut bits, mut count) = (0_u32, 0);
    for byte in text {
        let value = match byte {
            b'A'..=b'Z' => byte - b'A',
            b'a'..=b'z' => byte - b'a' + 26,
            b'0'..=b'9' => byte - b'0' + 52,
            b'+' => 62,
            b'/' => 63,
            _ => continue,
        };
        bits = bits << 6 | u32::from(value);
        count += 6;
        if count >= 8 {
            count -= 8;
            output.push((bits >> count) as u8);
        }
    }
    output
}

// Digest can update the server bag. Leave it and all conversions with side
// effects to the live path.
fn authorization(
    result: &mut ZendHashTable,
    user: Option<&Zval>,
    password: Option<&Zval>,
    header: Option<&Zval>,
) -> Option<()> {
    if let Some(user) = user {
        let user_bytes = user.zend_str()?.as_bytes();
        let empty = string(b"");
        let password = password.unwrap_or(&empty);
        let password_bytes = password.zend_str()?.as_bytes();
        insert(result, b"PHP_AUTH_USER", user, false);
        insert(result, b"PHP_AUTH_PW", password, false);
        if header.is_none() {
            if !bound(ENCODE, || standard!("base64_encode")) {
                return None;
            }
            let credentials = [user_bytes, b":", password_bytes].concat();
            let mut encoded = vec![0; 6 + credentials.len().div_ceil(3) * 4];
            encoded[..6].copy_from_slice(b"Basic ");
            STANDARD.encode_slice(credentials, &mut encoded[6..]).ok()?;
            insert(result, b"AUTHORIZATION", &string(&encoded), false);
        }
    } else if let Some(header) = header {
        let raw = header.zend_str()?.as_bytes();
        if raw
            .get(..7)
            .is_some_and(|s| s.eq_ignore_ascii_case(b"digest "))
            || !bound(COMPARE, || standard!("stripos"))
        {
            return None;
        }
        if raw
            .get(..6)
            .is_some_and(|s| s.eq_ignore_ascii_case(b"basic "))
        {
            if !bound(DECODE, || {
                standard!("base64_decode") && standard!("explode")
            }) {
                return None;
            }
            let decoded = decode(&raw[6..]);
            if let Some(colon) = decoded.iter().position(|byte| *byte == b':') {
                insert(result, b"PHP_AUTH_USER", &string(&decoded[..colon]), false);
                insert(
                    result,
                    b"PHP_AUTH_PW",
                    &string(&decoded[colon + 1..]),
                    false,
                );
            }
        }
    }
    Some(())
}

#[php_function]
#[php(sensitive(parameters))]
pub fn symfony_rust_server_extract(parameters: &ZendHashTable) -> Zval {
    let Some(entries) = dense_buckets(parameters) else {
        return Zval::null();
    };
    let known = SERVER_FUNCTIONS.get() & FIELDS != 0;
    if !known && (!standard!("str_starts_with") || !standard!("substr")) {
        return Zval::null();
    }
    let mut result = ZendHashTable::new();
    let mut user = None;
    let mut header = None;
    for entry in entries {
        let Some(name) = key(entry) else {
            continue;
        };
        if entry.val.is_indirect() {
            return Zval::null();
        }
        let value = entry.val.dereference();
        match name {
            b"REDIRECT_HTTP_AUTHORIZATION" | b"HTTP_PHP_AUTH_USER" | b"HTTP_PHP_AUTH_DIGEST" => {
                return Zval::null();
            }
            b"PHP_AUTH_USER" if !value.is_null() => user = Some(value),
            b"HTTP_AUTHORIZATION" => {
                if !value.is_null() {
                    header = Some(value);
                }
                insert(&mut result, b"AUTHORIZATION", value, false);
            }
            b"CONTENT_TYPE" | b"CONTENT_LENGTH" | b"CONTENT_MD5" => {
                if !value.zend_str().is_some_and(|s| s.as_bytes().is_empty()) {
                    insert(&mut result, name, value, false);
                }
            }
            _ => {
                if let Some(header) = name.strip_prefix(b"HTTP_") {
                    insert(&mut result, header, value, false);
                }
            }
        }
    }
    // Only remember resolution after an HTTP_ key reached both call sites.
    // The request startup hook clears this flag between worker requests.
    if !known
        && entries
            .iter()
            .any(|entry| key(entry).is_some_and(|name| name.starts_with(b"HTTP_")))
    {
        SERVER_FUNCTIONS.set(SERVER_FUNCTIONS.get() | FIELDS);
    }
    if header.is_some() || user.is_some() {
        // Most requests have no user: look for its password only here.
        let password = user.and_then(|_| {
            entries
                .iter()
                .find(|entry| key(entry) == Some(b"PHP_AUTH_PW"))
                .map(|entry| entry.val.dereference())
                .filter(|value| !value.is_null())
        });
        if authorization(&mut result, user, password, header).is_none() {
            return Zval::null();
        }
    }
    let mut output = Zval::null();
    output.set_hashtable(result);
    output
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_header_map))
        .function(wrap_function!(symfony_rust_header_initial))
        .function(wrap_function!(symfony_rust_server_extract))
}

#[cfg(test)]
mod tests {
    use super::decode;

    #[test]
    fn lenient_base64_skips_other_bytes_and_a_lone_character() {
        for (text, expected) in [
            (&b"dTpwdw=="[..], &b"u:pw"[..]),
            (b"dTpwdw", b"u:pw"),
            (b"d T\tp\xff w!", b"u:p"),
            (b"dTpw=dTpw", b"u:pu:p"),
            (b"dTpwd", b"u:p"),
            (b"+/+/", b"\xfb\xff\xbf"),
            (b"", b""),
            (b"=", b""),
        ] {
            assert_eq!(decode(text), expected);
        }
    }
}
