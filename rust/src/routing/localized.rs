//! Select a canonical locale variant without changing the order in which
//! PHP tries regional and base locales.
use crate::values::lookup_string;
use ext_php_rs::ffi::zend_hash_str_find;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::mem::MaybeUninit;

fn qualify<'a>(name: &[u8], locale: &[u8], buffer: &'a mut [u8]) -> Option<&'a [u8]> {
    let len = name.len().checked_add(1)?.checked_add(locale.len())?;
    let key = buffer.get_mut(..len)?;
    key[..name.len()].copy_from_slice(name);
    key[name.len()] = b'.';
    key[name.len() + 1..].copy_from_slice(locale);
    Some(key)
}

pub(super) fn lookup<'a>(rows: &'a ZendHashTable, key: &[u8]) -> Option<&'a Zval> {
    // SAFETY: The dotted key cannot be a numeric index. Zend reads exactly
    // key.len() bytes and no PHP callbacks can mutate the borrowed table.
    unsafe { zend_hash_str_find(rows, key.as_ptr().cast(), key.len()).as_ref() }
}

unsafe extern "C" {
    fn symfony_zend_localized_defaults(route: &Zval) -> *const ZendHashTable;
}

pub(super) fn matches_default(defaults: &ZendHashTable, field: &str, name: &[u8]) -> bool {
    defaults
        .get(field)
        .and_then(|v| v.dereference().zend_str())
        .is_some_and(|s| s.as_bytes() == name)
}

// A false result continues the generator's locale loop. A null result
// leaves the current candidate, including any observable calls, to PHP.
fn select(
    rows: &ZendHashTable,
    aliases: Option<&ZendHashTable>,
    key: &[u8],
    name: &[u8],
    locale: &[u8],
    builtin_search: bool,
) -> Option<Zval> {
    let mut result = Zval::null();
    result.set_bool(false);
    if let Some(aliases) = aliases {
        let alias = (aliases.nNumOfElements != 0)
            .then(|| lookup(aliases, key))
            .flatten();
        let row = if let Some(alias) = alias {
            // Let PHP bind array_search first. Leave chains, cycles and
            // deprecated aliases to RouteCollection::get on every call.
            if !builtin_search {
                return None;
            }
            let target = super::alias::read_id(alias)?;
            if lookup_string(aliases, target).is_some() {
                return None;
            }
            lookup_string(rows, target)
        } else {
            lookup(rows, key).map(Zval::dereference)
        };
        let Some(row) = row else { return Some(result) };
        // SAFETY: The bridge checks the exact Route class, its backed
        // defaults and lazy state. The live collection roots this row.
        let defaults = unsafe { symfony_zend_localized_defaults(row).as_ref()? };
        if matches_default(defaults, "_canonical_route", name)
            || (alias.is_some() && matches_default(defaults, "_locale", locale))
        {
            return Some(row.shallow_clone());
        }
    } else {
        let Some(row) = lookup(rows, key) else {
            return Some(result);
        };
        let defaults = row
            .dereference()
            .array()?
            .get_index(1)?
            .dereference()
            .array()?;
        if matches_default(defaults, "_canonical_route", name) {
            result.set_zend_string(ZendStr::new(key, false));
        }
    }
    Some(result)
}

fn localized(
    rows: &ZendHashTable,
    aliases: Option<&ZendHashTable>,
    name: &ZendStr,
    locale: &ZendStr,
    builtin_search: bool,
) -> Option<Zval> {
    let mut buffer = [0; 128];
    let mut long = Vec::new();
    let name = name.as_bytes();
    let locale = locale.as_bytes();
    let key = if let Some(key) = qualify(name, locale, &mut buffer) {
        key
    } else {
        let len = name.len().checked_add(1)?.checked_add(locale.len())?;
        long.try_reserve_exact(len).ok()?;
        long.extend_from_slice(name);
        long.push(b'.');
        long.extend_from_slice(locale);
        &long
    };
    select(rows, aliases, key, name, locale, builtin_search)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_localized(
    output: &mut MaybeUninit<Zval>,
    rows: &ZendHashTable,
    aliases: Option<&ZendHashTable>,
    name: &ZendStr,
    locale: &ZendStr,
    builtin_search: bool,
) {
    output.write(localized(rows, aliases, name, locale, builtin_search).unwrap_or_else(Zval::null));
}

#[cfg(test)]
mod tests {
    use super::qualify;

    #[test]
    fn exact_fit_and_overflow() {
        let mut buffer = [0; 128];
        assert_eq!(
            qualify(&[b'x'; 125], b"fr", &mut buffer).unwrap().len(),
            128
        );
        let before = buffer;
        assert_eq!(qualify(&[b'x'; 126], b"fr", &mut buffer), None);
        assert_eq!(buffer, before);
    }

    #[test]
    fn preserves_bytes_and_empty_segments() {
        let mut buffer = [0; 128];
        assert_eq!(
            qualify(b"\xff.\0", b"fr_\0", &mut buffer),
            Some(b"\xff.\0.fr_\0".as_slice())
        );
        assert_eq!(qualify(b"", b"", &mut buffer), Some(b".".as_slice()));
    }
}
