//! The structure of the JSON streams that JsonStreamer reads. Rust only
//! handles complete elements. PHP keeps the end of each chunk and every error.
use crate::{json_path, values::visit_raw};
use ext_php_rs::boxed::ZBox;
use ext_php_rs::ffi::zend_standard_class_def;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use memchr::{memchr, memchr2};
use std::borrow::Cow;
use std::collections::HashSet;
use std::ffi::{CStr, c_char, c_int};

pub(crate) mod encode;
mod plan;
pub(crate) mod word;
pub(crate) mod writer;
pub(crate) use writer::reset;

unsafe extern "C" {
    fn zend_ini_long(name: *const c_char, length: usize, original: c_int) -> i64;
}

const BACKTRACK_LIMIT: &CStr = c"pcre.backtrack_limit";
/// The value of this setting in PHP.
const DEFAULT_BACKTRACK_LIMIT: i64 = 1_000_000;

/// Splitter::MAX_DEPTH
const MAX_DEPTH: usize = 512;
const NEAR: usize = 16;
const BLOCK: usize = 32;

fn is_space(byte: u8) -> bool {
    matches!(byte, b' ' | b'\t' | b'\n' | b'\r')
}

/// The position after the string whose first quote is before this position.
fn string_end(text: &[u8], mut position: usize) -> Option<usize> {
    loop {
        // Most strings are short, and escapes can follow each other.
        let rest = text.get(position..)?;
        let is_mark = |byte: &u8| matches!(byte, b'"' | b'\\');
        position += match rest[..rest.len().min(NEAR)].iter().position(is_mark) {
            Some(length) => length,
            None => NEAR + memchr2(b'"', b'\\', rest.get(NEAR..)?)?,
        };
        if text[position] == b'"' {
            return Some(position + 1);
        }
        position += 2;
    }
}

/// The position of the next byte that has a role in the structure.
fn next_mark(text: &[u8], start: usize, is_mark: impl Fn(u8) -> bool) -> Option<usize> {
    let rest = text.get(start..)?;
    let near = rest.len().min(NEAR);
    if let Some(length) = rest[..near].iter().position(|byte| is_mark(*byte)) {
        return Some(start + length);
    }
    let mut position = start + near;
    // The compiler checks each block at once.
    for block in text[position..].as_chunks::<BLOCK>().0 {
        if block
            .iter()
            .fold(false, |found, byte| found | is_mark(*byte))
        {
            break;
        }
        position += BLOCK;
    }
    let length = text[position..].iter().position(|byte| is_mark(*byte))?;
    Some(position + length)
}

/// The position after the collection whose first bracket is there.
fn collection_end(text: &[u8], start: usize, closers: &mut Vec<u8>) -> Option<usize> {
    closers.clear();
    let mut position = start;
    loop {
        position = next_mark(text, position, |byte| {
            matches!(byte, b'"' | b'{' | b'}' | b'[' | b']')
        })?;
        let byte = text[position];
        position += 1;
        match byte {
            b'"' => position = string_end(text, position)?,
            b'{' | b'[' => {
                // The split collection is the first level.
                if closers.len() + 2 >= MAX_DEPTH {
                    return None;
                }
                closers.push(if byte == b'{' { b'}' } else { b']' });
            }
            _ => {
                if closers.pop() != Some(byte) {
                    return None;
                }
                if closers.is_empty() {
                    return Some(position);
                }
            }
        }
    }
}

/// The start of an element and the position of the delimiter after it.
fn element(text: &[u8], position: usize, closers: &mut Vec<u8>) -> Option<(usize, usize)> {
    let rest = text.get(position..)?;
    let start = position + rest.iter().position(|byte| !is_space(*byte))?;
    let end = match text[start] {
        b'"' => string_end(text, start + 1)?,
        b'{' | b'[' => collection_end(text, start, closers)?,
        _ => start,
    };
    // Like PHP, leave the check of what precedes the comma to the decoder.
    let end = end
        + text[end..]
            .iter()
            .position(|byte| matches!(byte, b'"' | b'{' | b'}' | b'[' | b']' | b',' | b':'))?;
    (end > start).then_some((start, end))
}

fn pair(first: i64, second: i64) -> Option<Zval> {
    let mut list = ZendHashTable::with_capacity(2);
    list.push(first).ok()?;
    list.push(second).ok()?;
    let mut value = Zval::new();
    value.set_hashtable(list);
    Some(value)
}

fn split(chunk: &Zval, position: i64, offset: i64, limit: i64) -> Option<Zval> {
    let text = chunk.dereference().zend_str()?.as_bytes();
    let mut position = usize::try_from(position).ok()?;
    let mut closers = Vec::new();
    let mut elements = ZendHashTable::new();
    let limit = usize::try_from(limit).ok()?;
    while elements.len() < limit {
        let Some((start, end)) = element(text, position, &mut closers) else {
            break;
        };
        if text[end] != b',' {
            break;
        }
        elements
            .push(pair(
                offset.checked_add(i64::try_from(start).ok()?)?,
                i64::try_from(end - start).ok()?,
            )?)
            .ok()?;
        position = end + 1;
    }
    if elements.is_empty() {
        return None;
    }
    let mut result = ZendHashTable::with_capacity(2);
    result.push(i64::try_from(position).ok()?).ok()?;
    result.push(elements).ok()?;
    let mut value = Zval::new();
    value.set_hashtable(result);
    Some(value)
}

/// Return the position after the last complete elements of a list in this
/// chunk, and the offset and length of each one, up to a limit. Return null
/// without any.
#[php_function]
pub fn symfony_rust_json_split(chunk: &Zval, position: i64, offset: i64, limit: i64) -> Zval {
    split(chunk, position, offset, limit).unwrap_or_else(Zval::null)
}

fn split_dict(chunk: &Zval, position: i64, offset: i64, limit: i64) -> Option<Zval> {
    let text = chunk.dereference().zend_str()?.as_bytes();
    let mut position = usize::try_from(position).ok()?;
    let limit = usize::try_from(limit).ok()?;
    let mut closers = Vec::new();
    let mut elements = ZendHashTable::new();
    for _ in 0..limit {
        let Some((quoted, start, end)) = member(text, position, &mut closers) else {
            break;
        };
        let Some(decoded) = decoded_key(quoted) else {
            break;
        };
        let key = &quoted[1..quoted.len() - 1];
        let mut name = Zval::new();
        name.set_zend_string(ZendStr::new(key, false));
        elements
            .push(if decoded[..] == *key {
                name.shallow_clone()
            } else {
                let mut decoded_name = Zval::new();
                decoded_name.set_zend_string(ZendStr::new(&decoded, false));
                decoded_name
            })
            .ok()?;
        elements.push(name).ok()?;
        elements
            .push(pair(
                offset.checked_add(i64::try_from(start).ok()?)?,
                i64::try_from(end - start).ok()?,
            )?)
            .ok()?;
        position = end + 1;
    }
    if elements.is_empty() {
        return None;
    }
    let mut result = ZendHashTable::with_capacity(2);
    result.push(i64::try_from(position).ok()?).ok()?;
    result.push(elements).ok()?;
    let mut value = Zval::new();
    value.set_hashtable(result);
    Some(value)
}

/// A key, then the start of its value and the comma after it.
fn member<'a>(
    text: &'a [u8],
    position: usize,
    closers: &mut Vec<u8>,
) -> Option<(&'a [u8], usize, usize)> {
    let start = skip_spaces(text, position);
    if text.get(start) != Some(&b'"') {
        return None;
    }
    let end = string_end(text, start + 1)?;
    let quoted = &text[start..end];
    let colon = skip_spaces(text, end);
    if text.get(colon) != Some(&b':') {
        return None;
    }
    let (start, end) = element(text, colon + 1, closers)?;
    (text[end] == b',').then_some((quoted, start, end))
}

/// Do the same as symfony_rust_json_split() for an object, with the key of
/// each element and its text in the document before its position. PHP checks
/// that the keys differ.
#[php_function]
pub fn symfony_rust_json_split_dict(chunk: &Zval, position: i64, offset: i64, limit: i64) -> Zval {
    split_dict(chunk, position, offset, limit).unwrap_or_else(Zval::null)
}

fn skip_spaces(text: &[u8], position: usize) -> usize {
    let rest = text.get(position..).unwrap_or_default();
    position
        + rest
            .iter()
            .position(|byte| !is_space(*byte))
            .unwrap_or(rest.len())
}

/// The text of a key, given with its quotes.
fn decoded_key(quoted: &[u8]) -> Option<Cow<'_, [u8]>> {
    let key = &quoted[1..quoted.len() - 1];
    if key.iter().all(|byte| *byte >= b' ' && *byte != b'\\')
        && (key.is_ascii() || std::str::from_utf8(key).is_ok())
    {
        return Some(Cow::Borrowed(key));
    }
    let mut json = Zval::new();
    json.set_zend_string(ZendStr::new(quoted, false));
    let key = json_path::decode(&json)?;
    Some(Cow::Owned(key.zend_str()?.as_bytes().to_vec()))
}

fn boundaries(
    contents: &Zval,
    offset: i64,
    is_dict: bool,
    skip: i64,
    limit: i64,
) -> Option<ZBox<ZendHashTable>> {
    let text = contents.dereference().zend_str()?.as_bytes();
    let (skip, limit) = (usize::try_from(skip).ok()?, usize::try_from(limit).ok()?);
    let (opening, closing) = if is_dict { (b'{', b'}') } else { (b'[', b']') };
    let mut position = skip_spaces(text, 0);
    if text.get(position) != Some(&opening) {
        return None;
    }
    let mut elements = ZendHashTable::new();
    let mut closers = Vec::new();
    // These hashes have a random seed: a document cannot make them collide.
    let mut keys = HashSet::new();
    let mut end = skip_spaces(text, position + 1);
    if text.get(end) != Some(&closing) {
        for count in 0.. {
            if count == limit {
                return Some(elements);
            }
            position += 1;
            if is_dict {
                let start = skip_spaces(text, position);
                if text.get(start) != Some(&b'"') {
                    return None;
                }
                position = string_end(text, start + 1)?;
                let key = decoded_key(&text[start..position])?;
                position = skip_spaces(text, position);
                if text.get(position) != Some(&b':') {
                    return None;
                }
                position += 1;
                if count >= skip {
                    let mut name = Zval::new();
                    name.set_zend_string(ZendStr::new(&key, false));
                    elements.push(name).ok()?;
                }
                if !keys.insert(key) {
                    return None;
                }
            }
            let start;
            (start, end) = element(text, position, &mut closers)?;
            if count >= skip {
                elements
                    .push(pair(
                        offset.checked_add(i64::try_from(start).ok()?)?,
                        i64::try_from(end - start).ok()?,
                    )?)
                    .ok()?;
            }
            position = end;
            if text[end] == closing {
                break;
            }
            if text[end] != b',' {
                return None;
            }
        }
    }
    (skip_spaces(text, end + 1) == text.len()).then_some(elements)
}

/// Return the offset and length of the elements of a whole list, or null if
/// PHP has to read it. Each one comes after its key for an object. The result
/// starts after the skipped elements, and the limit includes them. It is
/// shorter than that at the end of the collection only.
#[php_function]
pub fn symfony_rust_json_boundaries(
    contents: &Zval,
    offset: i64,
    is_dict: bool,
    skip: i64,
    limit: i64,
) -> Zval {
    let mut value = Zval::new();
    if let Some(elements) = boundaries(contents, offset, is_dict, skip, limit) {
        value.set_hashtable(elements);
    }
    value
}

/// The number of object keys in a valid document.
fn keys(text: &[u8]) -> Option<usize> {
    let mut count = 0;
    let mut position = 0;
    while let Some(start) = memchr(b'"', &text[position..]) {
        position = string_end(text, position + start + 1)?;
        let next = text[position..].iter().find(|byte| !is_space(**byte));
        count += usize::from(next == Some(&b':'));
    }
    Some(count)
}

/// The number of keys that the decoded objects have, like Decoder::countKeys().
fn known(value: &Zval, depth: usize) -> Option<usize> {
    let value = value.dereference();
    let (table, own) = if let Some(object) = value.object() {
        // SAFETY: The class of the engine lives as long as the process, and
        // the object owns its table. An object without one has no property.
        let table = unsafe {
            if !std::ptr::eq(object.ce, zend_standard_class_def) || object.extra_flags != 0 {
                return None;
            }
            object.properties.as_ref()
        };
        let Some(table) = table else {
            return Some(0);
        };
        (table, table.len())
    } else if let Some(table) = value.array() {
        (table, 0)
    } else {
        return Some(0);
    };
    if depth > MAX_DEPTH {
        return None;
    }
    let mut count = own;
    let done = visit_raw(table, |_, _, item| {
        let item = item.dereference();
        if item.is_array() || item.is_object() {
            let Some(nested) = known(item, depth + 1) else {
                return false;
            };
            count += nested;
        }
        true
    });
    done.then_some(count)
}

/// PHP finds the keys with an expression, and expects duplicates when it fails
/// because of a lowered limit.
fn is_limited(length: usize) -> bool {
    // SAFETY: The name lives as long as the process, and PHP only reads it.
    let limit =
        unsafe { zend_ini_long(BACKTRACK_LIMIT.as_ptr(), BACKTRACK_LIMIT.count_bytes(), 0) };
    limit < DEFAULT_BACKTRACK_LIMIT && usize::try_from(limit).is_ok_and(|limit| limit < length)
}

/// Tell whether a valid document has an object key twice, or return null if
/// PHP has to count the keys of its data.
#[php_function]
pub fn symfony_rust_json_duplicate_keys(contents: &Zval, data: &Zval) -> Option<bool> {
    let contents = contents.dereference().zend_str()?.as_bytes();
    if is_limited(contents.len()) {
        return None;
    }
    Some(keys(contents)? != known(data, 0)?)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    writer::register(module)
        .function(wrap_function!(symfony_rust_json_boundaries))
        .function(wrap_function!(symfony_rust_json_split))
        .function(wrap_function!(symfony_rust_json_split_dict))
        .function(wrap_function!(symfony_rust_json_duplicate_keys))
}

#[cfg(test)]
mod tests {
    use super::{element, keys};

    fn first(text: &str) -> Option<&str> {
        let (start, end) = element(text.as_bytes(), 0, &mut Vec::new())?;
        Some(&text[start..end])
    }

    #[test]
    fn elements_end_with_a_delimiter() {
        assert_eq!(Some("12 "), first(" 12 ,3"));
        assert_eq!(Some("\"a,\\\"]\""), first("\"a,\\\"]\",3"));
        assert_eq!(Some("{\"a\":[1,\"]\"]}"), first("{\"a\":[1,\"]\"]},"));
        for text in [
            "", " ", "1", ",1", " ,", "\"a", "\"a\\", "\"a\\\",", "[1", "[1},", "}", ":,",
        ] {
            assert_eq!(None, first(text), "{text}");
        }
    }

    #[test]
    fn deep_elements_go_to_php() {
        let nested = |depth| format!("{}{},", "[".repeat(depth), "]".repeat(depth));
        assert!(first(&nested(510)).is_some());
        assert!(first(&nested(511)).is_none());
    }

    #[test]
    fn strings_before_a_colon_are_keys() {
        assert_eq!(
            Some(3),
            keys(br#"{"a":":","b" : {"\":":"x"},"c\\":1}"#).map(|count| count - 1)
        );
        assert_eq!(Some(0), keys(b"[\"a\",\"b:\"]"));
        assert_eq!(None, keys(b"\"a"));
    }
}
