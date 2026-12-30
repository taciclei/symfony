//! Keys and functions whose hash is known when the extension is compiled.
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

/// A literal key that cannot be an integer, with the hash that Zend gives it.
pub(crate) struct Known {
    text: &'static str,
    #[cfg(target_pointer_width = "64")]
    hash: u64,
}

impl Known {
    pub(crate) const fn new(text: &'static str) -> Self {
        Self {
            text: {
                assert!(text.is_ascii());
                text
            },
            #[cfg(target_pointer_width = "64")]
            hash: hash(text.as_bytes()),
        }
    }

    /// `$table[$key]`, behind the reference if there is one.
    #[inline]
    pub(crate) fn find<'a>(&self, table: &'a ZendHashTable) -> Option<&'a Zval> {
        self.slot(table).map(Zval::dereference)
    }

    /// `$table[$key] ?? null`
    #[inline]
    pub(crate) fn value<'a>(&self, table: &'a ZendHashTable) -> Option<&'a Zval> {
        self.find(table).filter(|value| !value.is_null())
    }

    #[cfg(target_pointer_width = "64")]
    #[inline]
    fn slot<'a>(&self, table: &'a ZendHashTable) -> Option<&'a Zval> {
        probe(table, self.hash, |key| key == self.text.as_bytes())
    }

    #[cfg(not(target_pointer_width = "64"))]
    fn slot<'a>(&self, table: &'a ZendHashTable) -> Option<&'a Zval> {
        table.get(self.text)
    }
}

/// Find a key from its hash. The key is not an integer.
#[cfg(target_pointer_width = "64")]
#[inline]
fn probe(table: &ZendHashTable, hash: u64, equals: impl Fn(&[u8]) -> bool) -> Option<&Zval> {
    // SAFETY: The flags are always initialized.
    if table.nNumOfElements == 0 || unsafe { table.u.flags } & super::HASH_FLAG_PACKED != 0 {
        return None;
    }
    // SAFETY: A mixed table that has elements stores its hash heads right
    // before the buckets. The mask turns each hash into one of them. Zend
    // unlinks the deleted entries, and no PHP code runs meanwhile.
    unsafe {
        let head = (hash as u32 | table.nTableMask) as i32 as isize;
        let mut index = *table.__bindgen_anon_1.arHash.offset(head);
        while index != u32::MAX {
            let bucket = &*table.__bindgen_anon_1.arData.add(index as usize);
            if bucket.h == hash
                && let Some(key) = bucket.key.as_ref()
                && equals(key.as_bytes())
            {
                return Some(&bucket.val);
            }
            index = bucket.val.u2.next;
        }
    }
    None
}

/// Find the key made of a name, a dot and a suffix, without writing it.
#[inline]
pub(crate) fn find_dotted<'a>(
    table: &'a ZendHashTable,
    name: &ZendStr,
    suffix: &[u8],
) -> Option<&'a Zval> {
    // The hash of the other bytes depends on the platform and on their position.
    #[cfg(target_pointer_width = "64")]
    if name.as_bytes().is_ascii() && suffix.is_ascii() {
        let start = if name.h == 0 {
            hash(name.as_bytes())
        } else {
            name.h
        };
        // Zend sets the highest bit at the end. A lost carry only reaches it.
        let key = resume(resume(start, b"."), suffix) | 1 << 63;
        let length = name.len() + 1;
        return probe(table, key, |key| {
            key.len() == length + suffix.len()
                && key[length - 1] == b'.'
                && key.starts_with(name.as_bytes())
                && key.ends_with(suffix)
        })
        .map(Zval::dereference);
    }
    let key = [name.as_bytes(), b".", suffix].concat();
    // SAFETY: Zend reads the bytes of the key and borrows the value.
    unsafe { ext_php_rs::ffi::zend_hash_str_find(table, key.as_ptr().cast(), key.len()).as_ref() }
        .map(Zval::dereference)
}

/// zend_inline_hash_func() for ASCII texts
#[cfg(target_pointer_width = "64")]
const fn hash(text: &[u8]) -> u64 {
    resume(5381, text) | 1 << 63
}

#[cfg(target_pointer_width = "64")]
const fn resume(mut hash: u64, text: &[u8]) -> u64 {
    let mut at = 0;
    while at < text.len() {
        hash = hash.wrapping_mul(33).wrapping_add(text[at] as u64);
        at += 1;
    }
    hash
}

/// The functions that PHP code calls from its namespace without a prefix.
pub(crate) struct Functions<const N: usize> {
    pub(crate) global: [&'static str; N],
    /// The same names in lower case, after the namespace.
    pub(crate) local: [Known; N],
}

macro_rules! functions {
    ($namespace:literal, $($name:literal),+ $(,)?) => {
        crate::values::Functions {
            global: [$($name),+],
            local: [$(crate::values::Known::new(concat!($namespace, $name))),+],
        }
    };
}
pub(crate) use functions;

impl<const N: usize> Functions<N> {
    /// Whether none of them is replaced. The caller remembers in $internal
    /// that PHP itself provides the global functions: this never changes.
    pub(crate) fn standard(&self, table: &ZendHashTable, internal: &std::cell::Cell<bool>) -> bool {
        if !internal.get() {
            use ext_php_rs::flags::FunctionType;
            use ext_php_rs::zend::Function;
            if !self.global.iter().all(|name| {
                Function::try_from_function(name).is_some_and(|function| {
                    matches!(function.function_type(), Ok(FunctionType::Internal))
                })
            }) {
                return false;
            }
            internal.set(true);
        }
        self.local.iter().all(|name| name.find(table).is_none())
    }
}

#[cfg(all(test, target_pointer_width = "64"))]
mod tests {
    use super::{hash, resume};

    #[test]
    fn hashes_are_those_of_zend() {
        assert_eq!(hash(b""), 5381 | 1 << 63);
        assert_eq!(hash(b"a"), (5381 * 33 + 97) | 1 << 63);
        // The literal that Zend precomputes for "id" in zend_known_strings.
        assert_eq!(hash(b"id"), ((5381 * 33 + 105) * 33 + 100) | 1 << 63);
        assert_eq!(
            resume(hash(b"blog_index"), b".en") | 1 << 63,
            hash(b"blog_index.en")
        );
        assert_ne!(hash(b"_locale"), hash(b"_Locale"));
    }
}
