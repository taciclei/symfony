//! DI and Config inspect raw slots, including stored nulls and references.
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

#[inline(always)]
fn numeric_candidate(first: u8) -> bool {
    matches!(first, b'0'..=b'9' | b'-')
}

// Zend stores 2 * capacity hash heads immediately before the buckets in
// a mixed array. Packed arrays have a two-word prefix and no buckets.
#[cfg(target_pointer_width = "64")]
#[inline(always)]
fn hash_offset(capacity: u32, mask: u32, hash: u32) -> Option<isize> {
    ((8..=0x4000_0000).contains(&capacity) && mask == (capacity * 2).wrapping_neg())
        .then_some((hash | mask) as i32 as isize)
}

pub(crate) enum Probe<'a> {
    Found(&'a Zval),
    Missing,
    Delegate,
}

#[inline(always)]
fn probe<'a>(table: &'a ZendHashTable, id: &Zval) -> Probe<'a> {
    if table.nNumOfElements == 0 || !id.is_string() {
        return Probe::Missing;
    }
    let Some(key) = id.zend_str() else {
        return Probe::Missing;
    };
    probe_key::<false>(table, key)
}

#[inline(always)]
fn delegate<const FOLLOW: bool>() -> Probe<'static> {
    if FOLLOW {
        std::hint::cold_path();
    }
    Probe::Delegate
}

// In get(), a shared object can be returned directly even when another
// identifier occupies the head of the chain. No bucket survives this call.
#[inline(always)]
pub(crate) fn probe_key<'a, const FOLLOW: bool>(
    table: &'a ZendHashTable,
    key: &ZendStr,
) -> Probe<'a> {
    // Even an empty zend_string has its trailing NUL at val[0].
    if key.h == 0 || numeric_candidate(key.val[0] as u8) {
        return delegate::<FOLLOW>();
    }
    // Zend stores byte offsets on 32-bit builds.
    #[cfg(target_pointer_width = "64")]
    {
        let Some(offset) = hash_offset(table.nTableSize, table.nTableMask, key.h as u32) else {
            return delegate::<FOLLOW>();
        };
        // SAFETY: The checked mask bounds this negative index inside
        // the mixed array's hash prefix. Packed tables never reach it.
        let mut index = unsafe { *table.__bindgen_anon_1.arHash.offset(offset) };
        while index < table.nNumUsed {
            // SAFETY: Zend unlinks deleted entries. No PHP code can run
            // while following the live chain in this borrowed table.
            let bucket = unsafe { &*table.__bindgen_anon_1.arData.add(index as usize) };
            if std::ptr::eq(bucket.key, key) {
                return Probe::Found(&bucket.val);
            }
            // Equal hashes can hide an equal string at a different address.
            if bucket.h == key.h {
                return delegate::<FOLLOW>();
            }
            // SAFETY: A mixed bucket stores its next index in u2.
            index = unsafe { bucket.val.u2.next };
            if !FOLLOW && index != u32::MAX {
                return Probe::Delegate;
            }
        }
        Probe::Missing
    }
    #[cfg(not(target_pointer_width = "64"))]
    Probe::Delegate
}

impl<'a> Probe<'a> {
    // Zend handles integer conversion, unknown hashes and unexamined
    // links, including equal strings at different addresses.
    #[inline(always)]
    pub(crate) fn finish(self, table: &'a ZendHashTable, id: &Zval) -> Option<&'a Zval> {
        match self {
            Self::Found(slot) => Some(slot),
            Self::Missing => None,
            // SAFETY: Zend borrows a slot from table without invoking PHP.
            Self::Delegate => unsafe { super::symfony_zend_bag_find(table, id).as_ref() },
        }
    }
}

#[inline(always)]
pub(crate) fn string_slot<'a>(table: &'a ZendHashTable, id: &Zval) -> Option<&'a Zval> {
    probe(table, id).finish(table, id)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_zend_service_entry<'a>(
    table: &'a ZendHashTable,
    id: &Zval,
) -> Option<&'a Zval> {
    string_slot(table, id)
}

#[cfg(test)]
mod tests {
    #[test]
    fn zend_decides_all_potential_integer_keys() {
        for byte in 0..=u8::MAX {
            assert_eq!(
                super::numeric_candidate(byte),
                b"-0123456789".contains(&byte)
            );
        }
    }

    #[cfg(target_pointer_width = "64")]
    #[test]
    fn heads_stay_inside_the_mixed_hash_prefix() {
        use super::hash_offset;
        assert_eq!(hash_offset(1, (-2_i32) as u32, 0), None);
        assert_eq!(hash_offset(1 << 31, 0, 0), None);
        for shift in 3..=30 {
            let size = 1_u32 << shift;
            let words = size * 2;
            let mask = words.wrapping_neg();
            for hash in [0, 1, size, words - 1, words, u32::MAX] {
                assert_eq!(
                    hash_offset(size, mask, hash),
                    Some(-((words - hash % words) as isize))
                );
            }
            assert_eq!(hash_offset(size, (-2_i32) as u32, 0), None);
        }
    }
}
