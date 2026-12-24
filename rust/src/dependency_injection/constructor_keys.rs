//! Runtime argument names are processed after service resolution. The
//! compiler has a different job: it also resolves names against a signature.
use super::symfony_zend_export_insert;
use crate::values::{builtin_function, visit};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use memchr::{memchr2, memrchr};

unsafe extern "C" {
    fn symfony_zend_config_add(
        output: *mut ZendHashTable,
        key: *const ZendStr,
        index: u64,
        value: *const Zval,
    );
}

#[unsafe(no_mangle)]
extern "C" fn symfony_constructor_builtins() -> bool {
    macro_rules! standard {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\dependencyinjection\", $name),
                $name,
            )
        };
    }
    standard!("array_keys") && standard!("array_map") && standard!("preg_replace")
}

// /^.*\$/ consumes through the last dollar on the first line. Leave
// newline conventions and very large matches to the installed PCRE.
fn suffix(key: &[u8]) -> Option<&[u8]> {
    if key.len() > 512 * 1024 {
        return None;
    }
    let Some(last) = memrchr(b'$', key) else {
        return Some(key);
    };
    if memchr2(b'\r', b'\n', &key[..last]).is_some() {
        return None;
    }
    Some(&key[last + 1..])
}

#[unsafe(no_mangle)]
extern "C" fn symfony_constructor_keys(out: &mut Zval, source: &ZendHashTable) {
    let mut result = ZendHashTable::with_capacity(source.nNumOfElements);
    let complete = visit(source, |entry| {
        if let Some(key) = entry.key {
            let Some(name) = suffix(key.as_bytes()) else {
                return false;
            };
            if name.len() != key.as_bytes().len() {
                // SAFETY: The suffix points into a live key. Zend handles
                // numeric conversion and overwrites in the original slot.
                unsafe {
                    symfony_zend_export_insert(&mut *result, name.as_ptr(), name.len(), entry.value)
                }
                return true;
            }
        }
        // SAFETY: The original table roots every value, even when a
        // collision replaces an earlier copy. Preserve PHP references.
        unsafe {
            symfony_zend_config_add(
                &mut *result,
                entry.key.map_or(std::ptr::null(), std::ptr::from_ref),
                entry.index,
                entry.value,
            )
        }
        true
    });
    if complete {
        out.set_hashtable(result);
    }
}

#[cfg(test)]
mod tests {
    use super::suffix;

    #[test]
    fn greedy_byte_match_preserves_empty_and_binary_suffixes() {
        for (key, expected) in [
            (b"plain".as_slice(), b"plain".as_slice()),
            (b"", b""),
            (b"$a$b$", b""),
            (b"\xff\0$$a\xfe\0b", b"a\xfe\0b"),
            (b"int $01", b"01"),
            (b"Type $a\nb", b"a\nb"),
        ] {
            assert_eq!(Some(expected), suffix(key));
        }
    }

    #[test]
    fn uncertain_matches_do_not_publish_a_partial_result() {
        assert_eq!(None, suffix(b"before$one\nlater$two"));
        assert_eq!(None, suffix(b"\r$name"));
        assert_eq!(None, suffix(&vec![b'$'; 512 * 1024 + 1]));
    }
}
