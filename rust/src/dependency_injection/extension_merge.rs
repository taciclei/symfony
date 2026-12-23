//! MergeExtensionConfigurationPass restores the original services after
//! loading bundles. Select the overwritten definitions before callbacks,
//! then compare the live container again before omitting any setters.

use super::{symfony_zend_alias_id, symfony_zend_alias_order};
use crate::values::{builtin_function, dense_buckets};
use ext_php_rs::ffi::{Bucket, zend_hash_find};
use ext_php_rs::types::{ZendHashTable, Zval};
use std::collections::HashSet;

unsafe extern "C" {
    fn symfony_zend_merge_definition(value: &Zval) -> bool;
}

fn valid_id(id: &[u8]) -> bool {
    !id.is_empty()
        && id.last() != Some(&b'\\')
        && !id.iter().any(|b| matches!(b, 0 | b'\r' | b'\n' | b'\''))
}

fn lookup<'a>(table: &'a ZendHashTable, entry: &Bucket) -> Option<&'a Zval> {
    if table.nNumOfElements == 0 || entry.key.is_null() {
        return None;
    }
    // SAFETY: The snapshot roots the string and the live table roots
    // the result. No PHP code runs while either is borrowed.
    unsafe { zend_hash_find(table, entry.key).as_ref() }
}

#[derive(Default)]
struct Restore {
    displaced: HashSet<u32>,
}

impl Restore {
    fn discard(&mut self, value: &Zval) -> Option<()> {
        // A destructor can replace a later service. Require another owner
        // and decline a second displacement of the same object.
        let object = value.object()?;
        (!value.is_reference() && object.gc.refcount > 1 && self.displaced.insert(object.handle))
            .then_some(())
    }

    fn changes(
        &mut self,
        saved: &ZendHashTable,
        current: &ZendHashTable,
        opposite: &ZendHashTable,
        removed: &ZendHashTable,
        original_definitions: Option<&ZendHashTable>,
    ) -> Option<Vec<usize>> {
        let mut changes = Vec::new();
        let shared = std::ptr::eq(saved, current);
        for (index, entry) in dense_buckets(saved)?.iter().enumerate() {
            // SAFETY: The snapshot owns every key. Numeric IDs require
            // the original PHP string coercions.
            let id = unsafe { entry.key.as_ref()? }.as_bytes();
            if !valid_id(id) || entry.val.is_reference() {
                return None;
            }
            if let Some(definitions) = original_definitions {
                // SAFETY: The bridge checks the exact, initialized Alias
                // class before borrowing its ID. Keep custom casts in PHP.
                let target = unsafe { symfony_zend_alias_id(&entry.val, false).as_ref()? };
                if target.zend_str()?.as_bytes() == id || lookup(definitions, entry).is_some() {
                    return None;
                }
            // SAFETY: This tests class membership without autoloading.
            } else if !unsafe { symfony_zend_merge_definition(&entry.val) } {
                return None;
            }
            let other = lookup(opposite, entry);
            let marker = lookup(removed, entry);
            if let Some(value) = marker
                && !value.is_bool()
            {
                return None;
            }
            let existing = if shared {
                Some(&entry.val)
            } else {
                lookup(current, entry)
            };
            if let Some(value) = existing {
                if value.is_reference() {
                    return None;
                }
                if std::ptr::eq(value.object()?, entry.val.object()?) {
                    if other.is_none() && marker.is_none() {
                        continue;
                    }
                } else {
                    self.discard(value)?;
                }
            }
            if let Some(value) = other {
                self.discard(value)?;
            }
            changes.push(index);
        }
        Some(changes)
    }
}

fn subset(values: &ZendHashTable, slots: &[usize]) -> Zval {
    let mut result = Zval::new();
    if slots.is_empty() {
        result.set_hashtable(ZendHashTable::with_capacity(0));
    } else {
        // SAFETY: All indices came from this table, in insertion order.
        // Zend copies keys and values before the PHP setters run.
        unsafe { symfony_zend_alias_order(&mut result, values, slots.as_ptr(), slots.len()) };
    }
    result
}

// A PHP foreach keeps its last value alive through the following setters.
// Retain that slot even if its definition does not need serialization.
fn candidates(
    current: &ZendHashTable,
    definitions: &ZendHashTable,
    aliases: &ZendHashTable,
) -> Option<Vec<usize>> {
    use ext_php_rs::flags::DataType;

    let mut selected = Vec::new();
    let mut last = None;
    let shared = std::ptr::eq(current, definitions);
    let dense = dense_buckets(current);
    let original = dense_buckets(definitions);
    for i in 0..current.nNumUsed as usize {
        let value = if let Some(entries) = dense {
            &entries[i].val
        } else {
            let value = super::retention_slot(current, i)?;
            if matches!(value.get_type(), DataType::Undef) {
                continue;
            }
            value
        };
        // A serializer can rebind a later reference in any of the three
        // snapshots. Decline the entire scan before running any callback.
        if value.is_reference() {
            return None;
        }
        let object = value.object()?;
        last = Some(i);
        let find = |table| {
            if let Some(entries) = dense
                && !entries[i].key.is_null()
            {
                return lookup(table, &entries[i]);
            }
            // SAFETY: i is a live slot in current. The bridge preserves
            // integer keys and reads only from the borrowed target map.
            unsafe { super::symfony_zend_inline_node(table, current, i).as_ref() }
        };
        if !aliases.is_empty()
            && let Some(alias) = find(aliases)
        {
            if alias.is_reference() || !alias.is_object() {
                return None;
            }
            selected.push(i);
            continue;
        }
        if shared {
            continue;
        }
        // A copy-on-write map keeps the string keys at their original
        // positions until an insertion or deletion changes the order.
        let saved = match (dense, original.and_then(|items| items.get(i))) {
            (Some(entries), Some(row)) if !row.key.is_null() && entries[i].key == row.key => {
                &row.val
            }
            _ => match find(definitions) {
                Some(value) => value,
                None => continue,
            },
        };
        if saved.is_reference() {
            return None;
        }
        if !std::ptr::eq(saved.object()?, object) {
            selected.push(i);
        }
    }
    if let Some(index) = last
        && selected.last() != Some(&index)
    {
        selected.push(index);
    }
    Some(selected)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_extension_overrides(
    out: &mut Zval,
    current: &ZendHashTable,
    definitions: &ZendHashTable,
    aliases: &ZendHashTable,
) {
    if let Some(slots) = candidates(current, definitions, aliases) {
        if slots.len() == current.nNumOfElements as usize {
            // SAFETY: Zero positions asks the bridge for a shared copy.
            // Every live slot was selected in its original order.
            unsafe { symfony_zend_alias_order(out, current, std::ptr::null(), 0) };
        } else {
            *out = subset(current, &slots);
        }
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_extension_merge(
    out: &mut Zval,
    definitions: &ZendHashTable,
    aliases: &ZendHashTable,
    current: &ZendHashTable,
    targets: &ZendHashTable,
    removed: &ZendHashTable,
) {
    if !builtin_function(r"symfony\component\dependencyinjection\strcspn", "strcspn") {
        return;
    }
    let mut restore = Restore::default();
    let Some(services) = restore.changes(definitions, current, targets, removed, None) else {
        return;
    };
    let Some(links) = restore.changes(aliases, targets, current, removed, Some(definitions)) else {
        return;
    };
    let mut result = ZendHashTable::with_capacity(2);
    if (!services.is_empty() || !links.is_empty())
        && (result.push(subset(definitions, &services)).is_err()
            || result.push(subset(aliases, &links)).is_err())
    {
        return;
    }
    out.set_hashtable(result);
}

#[cfg(test)]
mod tests {
    use super::valid_id;

    #[test]
    fn validate_setter_ids_as_php_byte_strings() {
        assert!(!valid_id(b""));
        for byte in 0..=255u8 {
            let allowed = ![0, b'\r', b'\n', b'\''].contains(&byte);
            assert_eq!(valid_id(&[byte, b'x']), allowed);
            assert_eq!(valid_id(&[b'x', byte]), allowed && byte != b'\\');
        }
    }
}
