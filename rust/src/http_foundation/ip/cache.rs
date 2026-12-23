use super::super::headers::cb;
use super::{perform, test};
use crate::registry::{array, insert, key_value, pending_exception};
use crate::values::Property;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

// Only replay complete chains of plain boolean hits. A partial replay
// would move entries before the PHP callbacks have seen the original LRU.
#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_ip_cached_4(
    request: &Zval,
    ranges: &Zval,
    slots: &ZendHashTable,
) -> Option<bool> {
    let host = request.zend_str()?.as_bytes();
    if host.contains(&b':') {
        // IPv6 also checks embedded hosts and calls the address codecs.
        return None;
    }
    let slot = slots.get_index(0).filter(|slot| slot.is_reference())?;
    let checked = slot.array()?;
    if checked.is_empty() {
        return None;
    }

    // Enough for an IPv4 host and an IPv6 subnet, including a prefix.
    // Unusual spellings and large lists keep the general path.
    let mut buffer = [0; 96];
    buffer.get_mut(..host.len())?.copy_from_slice(host);
    *buffer.get_mut(host.len())? = b'-';
    let mut hit = |range: &Zval| {
        let range = range.zend_str()?.as_bytes();
        let start = host.len() + 1;
        let end = start + range.len();
        buffer.get_mut(start..end)?.copy_from_slice(range);
        buffer.get_mut(end..end + 3)?.copy_from_slice(b"-v4");
        let key = ZendStr::new(&buffer[..end + 3], false);
        let value = checked.get(&*key)?;
        value.is_bool().then(|| (key, value.is_true()))
    };

    let mut cache = slot.shallow_clone();
    if ranges.is_string() {
        let (key, matched) = hit(ranges)?;
        promote(crate::listener_array(&mut cache).ok()?, &key)?;
        return Some(matched);
    }

    let ranges = ranges.array()?;
    if ranges.len() > 64 {
        return None;
    }
    let mut keys = Vec::with_capacity(ranges.len());
    let mut matched = false;
    for (_, range) in ranges.iter() {
        let (key, result) = hit(range)?;
        keys.push(key);
        if result {
            matched = true;
            break;
        }
    }
    let cache = crate::listener_array(&mut cache).ok()?;
    for key in keys {
        promote(cache, &key)?;
    }
    Some(matched)
}

fn promote(cache: &mut ZendHashTable, key: &ZendStr) -> Option<()> {
    let value = cache.remove(key)?;
    cache.insert(key, value).ok()
}

#[php_function]
pub fn symfony_rust_ip_cache_get(calls: &ZendHashTable) -> PhpResult<Zval> {
    if !test(calls, "present")? {
        return Ok(Zval::null());
    }
    for operation in ["copy", "remove", "append"] {
        perform(calls, operation)?;
    }
    cb(calls, "result", vec![])
}

#[php_function]
pub fn symfony_rust_ip_cache_set(slots: &ZendHashTable, calls: &ZendHashTable) -> PhpResult<Zval> {
    let count = cb(calls, "count", vec![])?
        .long()
        .ok_or_else(|| PhpException::from("Expected an IP cache count."))?;
    if count > 1000 {
        let snapshot = cb(calls, "cache", vec![])?;
        let mut selected = Zval::new_array();
        for (key, value) in array(&snapshot)?.iter().skip(500) {
            insert(&mut selected, &key_value(key)?, value.shallow_clone())?;
        }
        drop(snapshot);
        pending_exception()?;
        let mut temporary = Property::at(slots, 0)?;
        temporary.set(selected)?;
        perform(calls, "replace")?;
        temporary.set(Zval::null())?;
    }
    cb(calls, "store", vec![])
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_ip_cached_4))
        .function(wrap_function!(symfony_rust_ip_cache_get))
        .function(wrap_function!(symfony_rust_ip_cache_set))
}
