use super::{insert, insert_field, key, normalize_byte, plain, refused, scalar, string};
use crate::dependency_injection::lookup::retained_key;
use crate::http_foundation::{dense_buckets, packed};
use ext_php_rs::ffi::Bucket;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

use std::borrow::Cow;
use std::collections::BTreeMap;
use std::mem::MaybeUninit;

#[unsafe(no_mangle)]
extern "C" fn symfony_response_header_builtins() -> bool {
    standard!("stripos")
        && standard!("strtr")
        && standard!("array_values")
        && standard!("implode")
        && standard!("preg_match")
        && standard!("explode")
        && standard!("trim")
        && standard!("strtolower")
        && standard!("strspn")
        && standard!("ksort")
        && standard!("substr")
        && standard!("preg_split")
        && standard!("array_merge")
        && standard!("max")
        && standard!("str_replace")
        && standard!("array_keys")
        && standard!("array_diff")
        && standard!("str_starts_with")
        && standard!("strcasecmp")
        && standard!("strncmp")
}

fn array(table: ext_php_rs::boxed::ZBox<ZendHashTable>) -> Zval {
    let mut value = Zval::null();
    value.set_hashtable(table);
    value
}

// Token-only fields can be sorted once. Keep the unaugmented directives for
// later mutations and the computed map for reads. Quoted values, extensions
// with unusual keys and headers requiring coercion use the scoped parser.
pub(in crate::http_foundation) fn explicit(raw: &[u8]) -> Option<(Zval, Zval, Zval, Zval)> {
    if raw.len() > 4096 || raw.is_empty() || !raw.is_ascii() {
        return None;
    }
    let mut directives = BTreeMap::new();
    for piece in raw.split(|b| *b == b',') {
        if piece.iter().any(|b| b.is_ascii_control()) {
            return None;
        }
        let mut parts = piece.splitn(2, |b| *b == b'=');
        let name = parts.next()?.trim_ascii();
        if !name.first()?.is_ascii_alphabetic()
            || !name.iter().all(|b| b.is_ascii_alphanumeric() || *b == b'-')
        {
            return None;
        }
        let value = parts.next().map(<[u8]>::trim_ascii);
        if let Some(bytes) = value
            && (bytes.is_empty()
                || !bytes
                    .iter()
                    .all(|b| b.is_ascii_alphanumeric() || b"-._".contains(b)))
        {
            return None;
        }
        directives.insert(name.to_ascii_lowercase(), value);
    }
    let private = ![b"private".as_slice(), b"public", b"s-maxage"]
        .iter()
        .any(|key| directives.contains_key(*key));
    let mut sorted = Vec::with_capacity(raw.len() + 16);
    let mut original = ZendHashTable::with_capacity(directives.len() as u32);
    let mut computed = ZendHashTable::with_capacity(directives.len() as u32 + 1);
    let mut flag = Zval::null();
    flag.set_bool(true);
    for (name, value) in directives {
        if !sorted.is_empty() {
            sorted.extend_from_slice(b", ");
        }
        sorted.extend_from_slice(&name);
        let item = if let Some(bytes) = value {
            sorted.push(b'=');
            sorted.extend_from_slice(bytes);
            string(bytes)
        } else {
            flag.shallow_clone()
        };
        insert(&mut original, &name, &item, false);
        insert(&mut computed, &name, &item, false);
    }
    let token = string(&sorted);
    if private {
        insert(&mut computed, b"private", &flag, false);
        sorted.extend_from_slice(b", private");
    }
    Some((string(&sorted), array(original), array(computed), token))
}

// Restored cache entries hold unserialized lists. Those keep buckets even
// when their keys are ordered from zero, unlike lists built by PHP code.
fn lines(list: &ZendHashTable) -> Option<Vec<&Zval>> {
    let values: Vec<_> = if let Some(values) = packed(list) {
        values.iter().collect()
    } else {
        dense_buckets(list)?
            .iter()
            .enumerate()
            .map(|(i, entry)| (entry.key.is_null() && entry.h == i as _).then_some(&entry.val))
            .collect::<Option<_>>()?
    };
    values.iter().all(|value| plain(value)).then_some(values)
}

fn initial(input: &ZendHashTable, token: &ZendHashTable) -> Option<Zval> {
    let [previous, text] = packed(token)? else {
        return None;
    };
    if !previous.array()?.is_empty()
        || !text.zend_str()?.as_bytes().is_empty()
        || input.nNumUsed > 256
    {
        return None;
    }
    let entries = dense_buckets(input)?;
    if entries.iter().any(|entry| {
        refused(entry)
            || key(entry).is_some_and(|name| {
                name.len() == 10
                    && name
                        .iter()
                        .map(normalize_byte)
                        .eq(b"set-cookie".iter().copied())
            })
    }) {
        return None;
    }
    let mut headers = ZendHashTable::with_capacity(input.nNumUsed + 2);
    let mut names = ZendHashTable::with_capacity(input.nNumUsed + 2);
    let mut cache = None;
    let mut revalidate = false;
    let mut reserved = false;
    let mut scratch = [0; 256];
    for entry in entries {
        let name = key(entry)?;
        let normalized = scratch.get_mut(..name.len())?;
        for (byte, original) in normalized.iter_mut().zip(name) {
            *byte = normalize_byte(original);
        }
        let mut value = &entry.val;
        let list = value.array();
        let text;
        if let Some(values) = list {
            if !value.is_array()
                || values.nNextFreeElement != values.nNumUsed.into()
                || lines(values).is_none()
            {
                return None;
            }
        } else if !value.is_string() && !value.is_null() {
            text = scalar(value)?;
            value = &text;
        }
        if normalized == b"cache-control" {
            if cache.is_some() {
                return None;
            }
            // PHP joins the lines of a list before parsing them.
            let raw = match list {
                Some(list) => {
                    let parts: Option<Vec<_>> = lines(list)?
                        .into_iter()
                        .map(|line| line.zend_str().map(ZendStr::as_bytes))
                        .collect();
                    Cow::Owned(parts?.join(&b", "[..]))
                }
                None => Cow::Borrowed(value.zend_str()?.as_bytes()),
            };
            cache = Some(explicit(&raw)?);
        } else {
            insert_field(
                &mut headers,
                entry.key.cast(),
                normalized,
                value,
                list.is_none(),
            );
            insert_field(
                &mut names,
                entry.key.cast(),
                normalized,
                &written(entry),
                false,
            );
        }
        let expires = matches!(&*normalized, b"last-modified" | b"expires");
        revalidate |= expires;
        // The first cache-related field publishes Cache-Control here.
        // Overwriting the reserved row below must keep its insertion order.
        if !reserved && (expires || matches!(&*normalized, b"etag" | b"cache-control")) {
            insert(&mut headers, b"cache-control", &Zval::null(), false);
            insert(
                &mut names,
                b"cache-control",
                &string(b"Cache-Control"),
                false,
            );
            reserved = true;
        }
    }
    if !reserved {
        insert(
            &mut names,
            b"cache-control",
            &string(b"Cache-Control"),
            false,
        );
    }
    let mut result = ZendHashTable::with_capacity(5);
    let (line, state) = if let Some((line, original, computed, token)) = cache {
        (line, Some((original, computed, token)))
    } else {
        let line = if revalidate {
            b"private, must-revalidate".as_slice()
        } else {
            b"no-cache, private"
        };
        (string(line), None)
    };
    insert(&mut headers, b"cache-control", &line, true);
    result.push(array(headers)).ok()?;
    result.push(array(names)).ok()?;
    if let Some((original, computed, token)) = state {
        result.push(computed).ok()?;
        result.push(original).ok()?;
        result.push(token).ok()?;
    } else {
        result.push(line).ok()?;
    }
    Some(array(result))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_initial_response(
    input: &ZendHashTable,
    token: &ZendHashTable,
    out: &mut MaybeUninit<Zval>,
) {
    if let Some(value) = initial(input, token) {
        out.write(value);
    }
}

// The names keep the string of the input, like an assignment in PHP.
fn written(entry: &Bucket) -> Zval {
    // SAFETY: The live input array owns the key of its entry.
    unsafe { retained_key(entry.key.cast(), entry.h) }
}

fn preserve(headers: &ZendHashTable, names: &ZendHashTable, without: bool) -> Option<Zval> {
    if headers.nNumUsed > 256 || (without && names.get("set-cookie").is_some()) {
        return None;
    }
    let mut result = ZendHashTable::with_capacity(headers.nNumUsed);
    for entry in dense_buckets(headers)? {
        // SAFETY: The live header array owns the key throughout this read.
        let key = unsafe { entry.key.as_ref()? };
        let (name, source) = match names.get(key) {
            // SAFETY: A string holds this pointer.
            Some(original) => (original.zend_str()?, unsafe { original.value.str_ }.cast()),
            None => (key, entry.key.cast()),
        };
        if !entry.val.is_array() {
            return None;
        }
        insert_field(&mut result, source, name.as_bytes(), &entry.val, false);
    }
    Some(array(result))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_response_case(
    headers: &ZendHashTable,
    names: &ZendHashTable,
    without: bool,
    out: &mut MaybeUninit<Zval>,
) {
    if let Some(value) = preserve(headers, names, without) {
        out.write(value);
    }
}
