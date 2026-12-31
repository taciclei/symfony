use crate::http_foundation::packed;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::mem::MaybeUninit;

pub(super) fn cacheable_status(status: i64) -> bool {
    matches!(status, 200 | 203 | 300 | 301 | 302 | 308 | 404 | 410)
}

fn flag(value: bool) -> Zval {
    let mut out = Zval::null();
    out.set_bool(value);
    out
}

// Prefixes, exponents, conversions with warnings and overflowing differences
// use PHP numeric conversion and the original ordered method calls.
fn seconds(value: &Zval) -> Option<i64> {
    let bytes = value.zend_str()?.as_bytes();
    if bytes.is_empty() || bytes.len() > 19 {
        return None;
    }
    std::str::from_utf8(bytes).ok()?.parse().ok()
}

fn first_age(headers: &ZendHashTable) -> Option<&Zval> {
    let value = headers.get("age")?.array()?.get_index(0)?;
    value.is_string().then_some(value)
}

enum Lifetime {
    Unspecified,
    Seconds(i64),
}

impl Lifetime {
    fn fresh(&self) -> bool {
        matches!(self, Self::Seconds(n) if *n > 0)
    }
}

fn lifetime(headers: &ZendHashTable, cache: &ZendHashTable) -> Option<Lifetime> {
    let Some(maximum) = cache.get("s-maxage").or_else(|| cache.get("max-age")) else {
        return headers
            .get("expires")
            .is_none()
            .then_some(Lifetime::Unspecified);
    };
    let limit = if maximum.is_true() {
        1
    } else {
        seconds(maximum)?
    };
    let age = seconds(first_age(headers)?)?;
    Some(Lifetime::Seconds(limit.checked_sub(age)?.max(0)))
}

fn validateable(headers: &ZendHashTable) -> bool {
    headers.get("last-modified").is_some() || headers.get("etag").is_some()
}

fn cacheable(headers: &ZendHashTable, cache: &ZendHashTable, status: i64) -> Option<bool> {
    if !cacheable_status(status) || cache.get("no-store").is_some() {
        return Some(false);
    }
    if let Some(value) = cache.get("private") {
        if value.is_true() {
            return Some(false);
        }
        if !value.is_false()
            && !value.is_null()
            && !matches!(value.zend_str()?.as_bytes(), b"" | b"0")
        {
            return Some(false);
        }
    }
    Some(validateable(headers) || lifetime(headers, cache)?.fresh())
}

// preg_split keeps empty tokens at both ends of each individual field.
// The bridge checks PCRE state before the split. Non-ASCII input can use
// locale-specific character tables and stays with the original codec.
fn vary(headers: &ZendHashTable) -> Option<Zval> {
    let Some(lines) = headers.get("vary") else {
        return Some(Zval::new_array());
    };
    let lines = packed(lines.array()?)?;
    if lines.len() > 128 {
        return None;
    }
    let mut result = ZendHashTable::with_capacity(lines.len() as u32);
    let mut budget = 8192_usize;
    for line in lines {
        let bytes = line.zend_str()?.as_bytes();
        budget = budget.checked_sub(bytes.len())?;
        if !bytes.is_ascii() {
            return None;
        }
        let mut start = 0;
        for (i, byte) in bytes.iter().enumerate() {
            if matches!(byte, b',' | b' ' | 9..=13) {
                if start != i || i == 0 {
                    result.push(text(&bytes[start..i])).ok()?;
                }
                start = i + 1;
            }
        }
        result.push(text(&bytes[start..])).ok()?;
    }
    let mut out = Zval::null();
    out.set_hashtable(result);
    Some(out)
}

pub(super) fn text(bytes: &[u8]) -> Zval {
    let mut value = Zval::null();
    value.set_zend_string(ZendStr::new(bytes, false));
    value
}

// Keep the order shared by the direct table read and the virtual bag calls.
// A present null entry satisfies array_key_exists just like a true flag.
#[derive(Clone, Copy)]
#[repr(u8)]
pub(super) enum CacheFlag {
    Immutable,
    MustRevalidate,
}

impl CacheFlag {
    pub(super) fn names(self) -> &'static [&'static str] {
        match self {
            Self::Immutable => &["immutable"],
            Self::MustRevalidate => &["must-revalidate", "proxy-revalidate"],
        }
    }

    fn present(self, directives: &ZendHashTable) -> bool {
        self.names()
            .iter()
            .any(|&name| directives.get(name).is_some())
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_response_cache_flag(cache: &ZendHashTable, flag: CacheFlag) -> bool {
    flag.present(cache)
}

fn read(headers: &ZendHashTable, cache: &ZendHashTable, status: i64, kind: &[u8]) -> Option<Zval> {
    match kind {
        b"getVary" => vary(headers),
        b"getAge" => Some(first_age(headers)?.shallow_clone()),
        b"getTtl" => {
            let mut out = Zval::null();
            if let Lifetime::Seconds(seconds) = lifetime(headers, cache)? {
                out.set_long(seconds);
            }
            Some(out)
        }
        b"isFresh" => Some(flag(lifetime(headers, cache)?.fresh())),
        b"isCacheable" => Some(flag(cacheable(headers, cache, status)?)),
        b"isValidateable" => Some(flag(validateable(headers))),
        b"mustRevalidate" => Some(flag(CacheFlag::MustRevalidate.present(cache))),
        b"isImmutable" => Some(flag(CacheFlag::Immutable.present(cache))),
        _ => None,
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_response_cacheable(status: i64) -> bool {
    cacheable_status(status)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_response_policy(
    headers: &ZendHashTable,
    cache: &ZendHashTable,
    status: i64,
    operation: &ZendStr,
    result: &mut MaybeUninit<Zval>,
) {
    if let Some(value) = read(headers, cache, status, operation.as_bytes()) {
        result.write(value);
    }
}
