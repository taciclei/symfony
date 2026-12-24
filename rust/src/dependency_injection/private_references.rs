//! Select the original PHP keys of references to newly private services.
//! Nested arrays keep their shape. The pass creates each Reference in PHP
//! and never holds a native pointer across a setter or destructor.

use super::{
    entry, retention_slot, symfony_zend_last_root, symfony_zend_plain_reference_id,
    validity::TagValue,
};
use ext_php_rs::{
    flags::DataType,
    types::{ZendHashTable, Zval},
};

#[derive(Default)]
pub(super) struct Budget {
    visited: usize,
}

impl Budget {
    fn reserve(&mut self, slots: usize, depth: usize) -> Option<()> {
        if depth > 48 || slots > 65_536 - self.visited {
            return None;
        }
        self.visited += slots;
        Some(())
    }

    // A scalar key selects a direct child. A pair contains the parent
    // key and the list of changes below it. PHP null means no changes.
    pub(super) fn keys(
        &mut self,
        values: &ZendHashTable,
        aliases: &ZendHashTable,
        depth: usize,
    ) -> Option<Zval> {
        let mut result = Zval::null();
        let mut keys = None;
        let len = values.nNumUsed as usize;
        self.reserve(len, depth)?;
        for index in 0..len {
            let item = retention_slot(values, index)?;
            if item.is_reference() || item.double().is_some_and(f64::is_nan) {
                return None;
            }
            if item.scalar_or_null() || matches!(item.get_type(), DataType::Undef) {
                continue;
            }
            let nested = if let Some(children) = item.array() {
                let matches = self.keys(children, aliases, depth + 1)?;
                if matches.is_null() {
                    continue;
                }
                Some(matches)
            } else {
                item.object()?;
                // SAFETY: The array owns this object. The bridge checks
                // its exact class, attributes and weak references.
                let id = unsafe { symfony_zend_plain_reference_id(item, true).as_ref()? };
                if entry(aliases, id).is_none() {
                    continue;
                }
                None
            };
            let mut key = Zval::null();
            // SAFETY: This live slot belongs to the same rooted input.
            unsafe { symfony_zend_last_root(&mut key, values, index) };
            if let Some(matches) = nested {
                let mut pair = ZendHashTable::with_capacity(2);
                pair.push(key).ok()?;
                pair.push(matches).ok()?;
                key = Zval::null();
                key.set_hashtable(pair);
            }
            keys.get_or_insert_with(|| ZendHashTable::with_capacity(values.nNumOfElements.min(8)))
                .push(key)
                .ok()?;
        }
        if let Some(keys) = keys {
            result.set_hashtable(keys);
        }
        Some(result)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn sibling_fields_share_the_same_budget() {
        let mut budget = Budget::default();
        budget.reserve(65_530, 0).unwrap();
        budget.reserve(6, 48).unwrap();
        assert_eq!(budget.reserve(1, 0), None);
        assert_eq!(budget.reserve(usize::MAX, 1), None);
    }

    #[test]
    fn depth_is_bounded_even_for_empty_children() {
        assert_eq!(Budget::default().reserve(0, 49), None);
        assert_eq!(Budget::default().reserve(0, 48), Some(()));
    }
}
