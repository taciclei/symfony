//! Parse the type declarations returned by one environment variable processor.
//! Only borrow ordinary strings. A failed batch leaves the original PHP loop
//! in charge of conversions, diagnostics and their order.

use super::{symfony_zend_inherit_append, symfony_zend_inherit_write};
use crate::values::{builtin_function, dense_buckets, packed};
use ext_php_rs::types::{ZendHashTable, Zval};

fn parse<T>(declaration: &[u8], allowed: &[(&[u8], T)], mut emit: impl FnMut(&T) -> bool) -> bool {
    declaration.split(|&c| c == b'|').all(|name| {
        !name.is_empty()
            && allowed
                .iter()
                .find(|(key, _)| *key == name)
                .is_some_and(|(_, value)| emit(value))
    })
}

fn batch<'a>(
    out: &mut Zval,
    declarations: &'a ZendHashTable,
    allowed: &ZendHashTable,
) -> Option<()> {
    if !builtin_function(
        r"symfony\component\dependencyinjection\compiler\explode",
        "explode",
    ) {
        return None;
    }
    let names: &[Zval; 6] = packed(allowed)?.try_into().ok()?;
    let mut symbols = [(b"".as_slice(), &names[0]); 6];
    for (slot, value) in symbols.iter_mut().zip(names) {
        if value.is_reference() {
            return None;
        }
        *slot = (value.zend_str()?.as_bytes(), value);
    }

    let mut result = ZendHashTable::with_capacity(declarations.nNumOfElements);
    // Several prefixes often share a declaration. Keep only eight rows
    // within this call. Zend separates each list on the first PHP write.
    let mut rows: [Option<(&[u8], Zval)>; 8] = [const { None }; 8];
    let mut write = |key, index, value: &'a Zval| {
        if value.is_reference() {
            return None;
        }
        let bytes = value.zend_str()?.as_bytes();
        let slot = &mut rows[bytes.len() % 8];
        if slot.as_ref().is_none_or(|(seen, _)| *seen != bytes) {
            let mut types = ZendHashTable::with_capacity(1);
            if !parse(bytes, &symbols, |&symbol| {
                // SAFETY: Only strings from the rooted allowlist enter a fresh list.
                unsafe { symfony_zend_inherit_append(&mut *types, symbol) }
            }) {
                return None;
            }
            let mut row = Zval::new();
            row.set_hashtable(types);
            *slot = Some((bytes, row));
        }
        let (_, row) = slot.as_ref()?;
        // SAFETY: The key belongs to the input map. The destination has no
        // references, and Zend copies the new row before this slot can be reused.
        unsafe { symfony_zend_inherit_write(&mut *result, key, index, false, row) }.then_some(())
    };
    if let Some(values) = packed(declarations) {
        for (i, value) in values.iter().enumerate() {
            write(std::ptr::null(), i as u64, value)?;
        }
    } else {
        for item in dense_buckets(declarations)? {
            write(item.key, item.h, &item.val)?;
        }
    }
    out.set_hashtable(result);
    Some(())
}

#[unsafe(no_mangle)]
extern "C" fn symfony_processor_types(
    out: &mut Zval,
    declarations: &ZendHashTable,
    allowed: &ZendHashTable,
) {
    let _ = batch(out, declarations, allowed);
}

#[cfg(test)]
mod tests {
    use super::*;

    const TYPES: &[(&[u8], u8)] = &[(b"array", 0), (b"bool", 1), (b"BackedEnum", 2)];

    #[test]
    fn preserves_union_order_and_duplicates() {
        let mut seen = Vec::new();
        assert!(parse(b"bool|BackedEnum|array|bool", TYPES, |&index| {
            seen.push(index);
            true
        }));
        assert_eq!(seen, [1, 2, 0, 1]);
    }

    #[test]
    fn disallows_empty_tokens_and_matches_exact_bytes() {
        for invalid in [
            b"".as_slice(),
            b"|bool",
            b"bool|",
            b"bool||array",
            b"Bool",
            b"array ",
            b"bool\0",
            b"\xff",
        ] {
            assert!(!parse(invalid, TYPES, |_| true));
        }
    }

    #[test]
    fn stops_at_the_first_invalid_token_or_failed_append() {
        let mut seen = Vec::new();
        assert!(!parse(b"array|unknown|bool", TYPES, |&n| {
            seen.push(n);
            true
        }));
        assert_eq!(seen, [0]);
        assert!(!parse(b"bool|array", TYPES, |&n| {
            seen.push(n);
            false
        }));
        assert_eq!(seen, [0, 1]);
    }
}
