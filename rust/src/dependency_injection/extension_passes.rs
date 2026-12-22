//! ExtensionCompilerPass runs only extensions absent from the configured
//! passes. A live Zend object has one handle even if several aliases or
//! priorities point to it. No handle may escape a single plan.

use super::PassGroup;
use crate::values::{dense_buckets, packed};
use ext_php_rs::types::{ZendHashTable, Zval};
use std::{borrow::Cow, collections::HashSet};

// PassConfig builds its passes together. Extensions often live in a
// second group of handles allocated much later. Keep a bitmap for each
// group and store outliers without allocating up to the highest handle.
const RANGE: u32 = 1024;

struct Registered {
    first: u32,
    second: u32,
    nearby: [u64; RANGE as usize / 64],
    distant: [u64; RANGE as usize / 64],
    overflow: HashSet<u32>,
}

impl Registered {
    fn new(merge: u32) -> Self {
        let mut index = Self {
            first: merge / RANGE,
            second: u32::MAX,
            nearby: [0; RANGE as usize / 64],
            distant: [0; RANGE as usize / 64],
            overflow: HashSet::new(),
        };
        index.insert(merge);
        index
    }

    fn insert(&mut self, id: u32) {
        let range = id / RANGE;
        let bits = if range == self.first {
            &mut self.nearby
        } else {
            if self.second == u32::MAX {
                self.second = range;
            } else if self.second != range {
                self.overflow.insert(id);
                return;
            }
            &mut self.distant
        };
        bits[(id % RANGE / 64) as usize] |= 1 << (id % 64);
    }

    fn contains(&self, id: u32) -> bool {
        let range = id / RANGE;
        let bits = if range == self.first {
            &self.nearby
        } else if range == self.second {
            &self.distant
        } else {
            return self.overflow.contains(&id);
        };
        bits[(id % RANGE / 64) as usize] & (1 << (id % 64)) != 0
    }
}

unsafe extern "C" {
    fn symfony_zend_compiler_extension(value: &Zval) -> bool;
}

fn configured(groups: &[PassGroup], mut visit: impl FnMut(u32) -> bool) -> Option<bool> {
    for group in groups {
        // SAFETY: The caller validated each group as a packed object list
        // rooted by the live config. No PHP callbacks run while planning.
        let list = unsafe { group.entries.as_ref()? };
        for pass in packed(list)? {
            if visit(pass.object()?.handle) {
                return Some(true);
            }
        }
    }
    Some(false)
}

/// ASCII digits have the desired boolean values when PHP reads a byte.
/// An empty mask means that no callback can run. Keep the original PHP
/// foreach even for mixed results so it owns the same extension snapshot.
pub(super) fn select(
    extensions: &ZendHashTable,
    merge: &Zval,
    groups: &[PassGroup],
) -> Option<Cow<'static, [u8]>> {
    let mut passes = None;
    let mut pass_class = std::ptr::null_mut();
    let mut other_class = std::ptr::null_mut();
    let mut mask: Cow<'static, [u8]> = Cow::Borrowed(&[]);
    let mut check = |i: usize, value: &Zval| {
        if value.is_reference() {
            return None;
        }
        let object = value.object()?;
        // Interface membership is constant for a linked class, even for
        // a lazy instance. Reuse the answer only inside this traversal.
        if object.ce == other_class {
            return Some(());
        }
        if object.ce != pass_class {
            // SAFETY: The slot is a live object. The interface check does
            // not initialize it or invoke application code.
            if !unsafe { symfony_zend_compiler_extension(value) } {
                other_class = object.ce;
                return Some(());
            }
            pass_class = object.ce;
        }
        if extensions.nNumOfElements == 1 {
            // One query needs neither an index nor a heap-allocated mask.
            if merge.object()?.handle != object.handle
                && !configured(groups, |id| id == object.handle)?
            {
                mask = Cow::Borrowed(b"1");
            }
            return Some(());
        }
        let index = match &passes {
            Some(index) => index,
            None => {
                let mut index = Registered::new(merge.object()?.handle);
                configured(groups, |id| {
                    index.insert(id);
                    false
                })?;
                passes.insert(index)
            }
        };
        if !index.contains(object.handle) {
            if mask.is_empty() {
                mask = Cow::Owned(vec![b'0'; extensions.nNumOfElements as usize]);
            }
            mask.to_mut()[i] = b'1';
        }
        Some(())
    };
    if let Some(values) = packed(extensions) {
        for (i, value) in values.iter().enumerate() {
            check(i, value)?;
        }
    } else {
        for (i, item) in dense_buckets(extensions)?.iter().enumerate() {
            check(i, &item.val)?;
        }
    }
    Some(mask)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn handles_around_and_beyond_the_bitmap_are_exact() {
        for merge in [0, 1024, 9000, u32::MAX] {
            let mut index = Registered::new(merge);
            let mut expected = HashSet::from([merge]);
            for offset in [-1025_i32, -1024, -1, 0, 1, 63, 64, 1023, 1024, 2048] {
                let id = merge.wrapping_add_signed(offset);
                index.insert(id);
                index.insert(id);
                expected.insert(id);
            }
            for offset in -4096_i32..=4096 {
                let id = merge.wrapping_add_signed(offset);
                assert_eq!(expected.contains(&id), index.contains(id));
            }
        }
    }

    #[test]
    fn repeated_offsets_in_distant_ranges_remain_distinct() {
        let mut index = Registered::new(1);
        for block in 0..32 {
            index.insert(block * 8192 + block);
        }
        for block in 0..32 {
            let base = block * 8192;
            assert!(index.contains(base + block));
            assert!(!index.contains(base + block + 64));
            assert!(!index.contains(base + 1024 + block));
        }
        assert!(!index.overflow.is_empty());
    }

    #[test]
    fn identities_do_not_survive_the_pass() {
        let mut first = Registered::new(10);
        first.insert(11);
        first.insert(10000);
        let next = Registered::new(10);
        assert!(next.contains(10));
        assert!(!next.contains(11));
        assert!(!next.contains(10000));
    }
}
