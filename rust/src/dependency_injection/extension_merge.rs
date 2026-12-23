//! Import bundle definitions and restore services after loading bundles.
//! Keep callbacks in PHP and recheck the live container before skipping setters.

use super::{symfony_zend_alias_id, symfony_zend_alias_order};
use crate::values::{builtin_function, dense_buckets};
use ext_php_rs::ffi::{Bucket, zend_hash_find};
use ext_php_rs::types::{ZendHashTable, Zval};
use std::collections::HashSet;

unsafe extern "C" {
    fn symfony_zend_alias_loaded() -> bool;
    fn symfony_zend_plain_displacement(value: &Zval) -> bool;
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

fn imported_slot<'a>(
    table: &'a ZendHashTable,
    entry: &crate::values::Entry<'_>,
) -> Option<&'a Zval> {
    if table.nNumOfElements == 0 {
        return None;
    }
    if let Some(key) = entry.key {
        // SAFETY: The source keeps the hashed key alive. Neither
        // the borrowed table nor its slots escape this visit.
        unsafe { zend_hash_find(table, std::ptr::from_ref(key).cast_mut()).as_ref() }
    } else {
        table.get_index(entry.index as i64)
    }
}

// An inline setter may release only plain data. Even an ordinary
// object can own a callback through an argument or a WeakMap.
fn replaceable(definition: Option<&Zval>, alias: Option<&Zval>, marker: Option<&Zval>) -> bool {
    let plain = |value: &Zval| {
        // SAFETY: The bridge only inspects initialized slots. All
        // objects remain owned by the live maps until PHP resumes.
        unsafe { symfony_zend_plain_displacement(value) }
    };
    definition.is_none_or(plain)
        && alias.is_none_or(plain)
        && marker.is_none_or(|v| !v.is_reference() && v.bool().is_some())
}

#[repr(u8)]
enum Import {
    Setters = 0,
    Union = 1,
    Ordered = 2,
}

impl Import {
    fn select(safe: bool, union: bool) -> Self {
        match (safe, union) {
            (false, _) => Self::Setters,
            (true, true) => Self::Union,
            (true, false) => Self::Ordered,
        }
    }
}

// Both setters clear the opposite map and the removal marker before
// writing the destination. Reusing an identical object releases nothing.
fn can_write(
    entry: &crate::values::Entry<'_>,
    destination: &ZendHashTable,
    conflicts: &ZendHashTable,
    removed: &ZendHashTable,
    union: &mut bool,
) -> bool {
    let conflict = imported_slot(conflicts, entry);
    let marker = imported_slot(removed, entry);
    let current = imported_slot(destination, entry);
    if conflict.is_none() && marker.is_none() && current.is_none() {
        return true;
    }
    if let Some(old) = current
        && !old.is_reference()
        && let (Some(left), Some(right)) = (old.object(), entry.value.object())
        && std::ptr::eq(left, right)
    {
        if conflict.is_none() && marker.is_none() {
            return true;
        }
        *union = false;
        return replaceable(conflict, None, marker);
    }
    *union = false;
    replaceable(conflict, current, marker)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_bulk_definitions(
    incoming: &ZendHashTable,
    definitions: &ZendHashTable,
    aliases: &ZendHashTable,
    removed: &ZendHashTable,
) -> Import {
    // addDefinitions() writes every entry, including service_container
    // and excluded services. It never calls hasTag() or inspects the body.
    let mut union = true;
    let safe = crate::values::visit(incoming, |entry| {
        if entry.value.is_reference() || entry.key.is_some_and(|key| !valid_id(key.as_bytes())) {
            return false;
        }
        // SAFETY: Only the class hierarchy is inspected. This cannot
        // initialize a lazy definition or invoke a user method.
        if !unsafe { symfony_zend_merge_definition(entry.value) } {
            return false;
        }
        can_write(&entry, definitions, aliases, removed, &mut union)
    });
    Import::select(safe, union)
}

// The setter coerces integer keys to decimal strings before checking
// for a self-reference. String keys such as "01" retain their spelling.
fn valid_alias(name: Option<&[u8]>, index: i64, target: &[u8]) -> bool {
    match name {
        Some(name) => valid_id(name) && name != target,
        None => itoa::Buffer::new().format(index).as_bytes() != target,
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_alias_imports(
    incoming: &ZendHashTable,
    definitions: &ZendHashTable,
    aliases: &ZendHashTable,
    removed: &ZendHashTable,
) -> Import {
    let mut union = true;
    let mut loaded = false;
    let safe = crate::values::visit(incoming, |entry| {
        if entry.value.is_reference() {
            return false;
        }
        let target = if let Some(id) = entry.value.zend_str() {
            // Autoloading Alias can change later entries or install a
            // namespace function. Leave the first load inside setAlias().
            if !loaded {
                // SAFETY: This only reads the class table without autoloading.
                loaded = unsafe { symfony_zend_alias_loaded() };
                if !loaded {
                    return false;
                }
            }
            union = false;
            id
        } else {
            // SAFETY: The source roots the ID. The bridge rejects custom
            // casts, lazy objects, references and uninitialized fields.
            let Some(id) = (unsafe { symfony_zend_alias_id(entry.value, false).as_ref() })
                .and_then(Zval::zend_str)
            else {
                return false;
            };
            id
        };
        if !valid_alias(
            entry.key.map(|s| s.as_bytes()),
            entry.index as i64,
            target.as_bytes(),
        ) {
            return false;
        }
        can_write(&entry, aliases, definitions, removed, &mut union)
    });
    Import::select(safe, union)
}

// PHP has already processed service_container, including any destructor.
// A union skips an existing definition and inserts a missing one. That is
// exactly the setter loop only when no other map needs to change.
fn union_entry(available: i32, present: bool, conflict: bool) -> bool {
    match available {
        1 => !present && !conflict,
        // has() can also find an alias, a shared service or a factory.
        // Only an existing definition proves we can skip the lookup.
        0 => present,
        _ => false,
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_definition_imports(
    incoming: &ZendHashTable,
    current: &ZendHashTable,
    aliases: &ZendHashTable,
    removed: &ZendHashTable,
    empty_parent: bool,
) -> Import {
    if incoming.nNumOfElements < 2
        || !builtin_function(r"symfony\component\dependencyinjection\strcspn", "strcspn")
    {
        return Import::Setters;
    }
    let mut first = true;
    let mut union = true;
    let safe = crate::values::visit(incoming, |entry| {
        if entry.value.is_reference() {
            return false;
        }
        if first {
            first = false;
            return entry
                .key
                .is_some_and(|key| key.as_bytes() == b"service_container")
                && imported_slot(current, &entry).is_some();
        }
        // Integer keys round-trip through the setter's string parameter.
        if entry.key.is_some_and(|key| !valid_id(key.as_bytes())) {
            return false;
        }
        // SAFETY: The bridge reads ordinary Definition and ChildDefinition
        // tags only. Custom methods and uninitialized objects stay in PHP.
        let available = unsafe { super::symfony_zend_reference_available(entry.value) };
        let existing = imported_slot(current, &entry);
        if existing.is_some_and(|v| !v.is_object() || v.is_reference()) {
            return false;
        }
        let alias = imported_slot(aliases, &entry);
        let marker = imported_slot(removed, &entry);
        if available == 0 && existing.is_none() && alias.is_none() && !empty_parent {
            // Parent service maps can satisfy has() independently.
            return false;
        }
        if union_entry(
            available,
            existing.is_some(),
            alias.is_some() || marker.is_some(),
        ) {
            return true;
        }
        if available < 0 {
            return false;
        }
        union = false;
        replaceable(existing, alias, marker)
    });
    Import::select(safe, union)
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
    use super::{union_entry, valid_alias, valid_id};

    #[test]
    fn alias_self_references_use_the_exact_php_string() {
        for index in [i64::MIN, -1, 0, 1, i64::MAX] {
            assert!(!valid_alias(None, index, index.to_string().as_bytes()));
            assert!(valid_alias(None, index, b"01"));
        }
        assert!(valid_alias(Some(b"01"), 1, b"1"));
        assert!(!valid_alias(Some(b"01"), 1, b"01"));
        assert!(!valid_alias(Some(b"name\\"), 0, b"other"));
        assert!(valid_alias(Some(b"name"), 0, b"target\\"));
    }

    #[test]
    fn union_requires_an_uncontested_insertion_or_a_known_exclusion() {
        assert!(union_entry(1, false, false));
        assert!(!union_entry(1, true, false));
        assert!(!union_entry(1, false, true));
        for conflict in [false, true] {
            assert!(union_entry(0, true, conflict));
            assert!(!union_entry(0, false, conflict));
            for present in [false, true] {
                assert!(!union_entry(-1, present, conflict));
            }
        }
    }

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
