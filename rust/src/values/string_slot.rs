//! DI and Config inspect raw slots, including stored nulls and references.
use ext_php_rs::types::{ZendHashTable, Zval};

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
pub(crate) fn probe<'a>(table: &'a ZendHashTable, id: &Zval) -> Probe<'a> {
    if table.nNumOfElements == 0 || !id.is_string() {
        return Probe::Missing;
    }
    let Some(key) = id.zend_str() else {
        return Probe::Missing;
    };
    // Even an empty zend_string has its trailing NUL at val[0].
    if key.h == 0 || numeric_candidate(key.val[0] as u8) {
        return Probe::Delegate;
    }
    // On 32-bit builds Zend stores byte offsets instead of bucket indices.
    #[cfg(target_pointer_width = "64")]
    if let Some(offset) = hash_offset(table.nTableSize, table.nTableMask, key.h as u32) {
        // SAFETY: The mixed layout above makes offset a negative index
        // into the hash prefix of this allocation. Reject HT_INVALID_IDX
        // and any index outside the initialized part of arData.
        let head = unsafe { *table.__bindgen_anon_1.arHash.offset(offset) };
        if head >= table.nNumUsed {
            return Probe::Missing;
        }
        // SAFETY: The indexed bucket is live and rooted by table. No PHP
        // callback or mutation can occur during this lookup.
        let bucket = unsafe { &*table.__bindgen_anon_1.arData.add(head as usize) };
        if std::ptr::eq(bucket.key, key) {
            return Probe::Found(&bucket.val);
        }
        // SAFETY: u2 stores the next link in a mixed array bucket.
        if bucket.h != key.h && unsafe { bucket.val.u2.next } == u32::MAX {
            return Probe::Missing;
        }
    }
    Probe::Delegate
}

impl<'a> Probe<'a> {
    // Complete a single probe. Zend handles integer conversion, unknown
    // hashes and collision chains, including equal strings at other addresses.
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
