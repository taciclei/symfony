use ext_php_rs::ffi::zend_hash_str_find;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

use crate::values::packed;

// A reflection default or an attribute can execute application code. Leave
// the whole list in PHP in that case, before creating the first object.
#[unsafe(no_mangle)]
extern "C" fn symfony_plain_metadata(rows: &ZendHashTable) -> bool {
    let Some(rows) = packed(rows) else {
        return false;
    };
    rows.iter().all(|row| {
        if !row.is_array() {
            return false;
        }
        let Some(
            [
                name,
                kind,
                variadic,
                default,
                nullable,
                attributes,
                controller,
            ],
        ) = row.array().and_then(packed)
        else {
            return false;
        };
        default.is_null()
            && attributes.is_array()
            && attributes.array().is_some_and(ZendHashTable::is_empty)
            && name.is_string()
            && (kind.is_null() || kind.is_string())
            && variadic.is_bool()
            && nullable.is_bool()
            && controller.is_string()
    })
}

// The two scopes can differ for an inherited method. Misses, including
// very long names, go back through the regular PHP reflector.
fn callable_key<'a>(
    called: &[u8],
    name: &[u8],
    scope: &[u8],
    bytes: &'a mut [u8],
) -> Option<&'a [u8]> {
    let len = called
        .len()
        .checked_add(name.len())?
        .checked_add(scope.len())?
        .checked_add(3)?;
    let key = bytes.get_mut(..len)?;
    let mut at = 0;
    for part in [called, b"::", name, b"@", scope] {
        key[at..at + part.len()].copy_from_slice(part);
        at += part.len();
    }
    Some(key)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_cached_parameters<'a>(
    entries: &'a ZendHashTable,
    called: Option<&ZendStr>,
    name: &ZendStr,
    scope: Option<&ZendStr>,
) -> Option<&'a Zval> {
    let mut buffer = [0; 384];
    let key = callable_key(
        called.map_or(&[][..], ZendStr::as_bytes),
        name.as_bytes(),
        scope.map_or(&[][..], ZendStr::as_bytes),
        &mut buffer,
    )?;
    // SAFETY: Zend reads exactly key.len() bytes from this buffer. The
    // table is borrowed for the lookup and no user code runs during it.
    unsafe { zend_hash_str_find(entries, key.as_ptr().cast(), key.len()).as_ref() }
}

#[cfg(test)]
mod tests {
    use super::callable_key;

    #[test]
    fn inherited_methods_keep_both_scopes() {
        let mut b = [0; 32];
        assert_eq!(
            callable_key(b"Child", b"view", b"Base", &mut b),
            Some(&b"Child::view@Base"[..])
        );
        assert_eq!(
            callable_key(b"", b"strlen", b"", &mut b),
            Some(&b"::strlen@"[..])
        );
    }

    #[test]
    fn binary_class_name_and_bounded_key() {
        let mut b = [0; 9];
        assert_eq!(
            callable_key(b"\xff\0", b"one", b"X", &mut b),
            Some(&b"\xff\0::one@X"[..])
        );
        assert!(callable_key(b"\xff\0", b"more", b"X", &mut b).is_none());
    }
}
