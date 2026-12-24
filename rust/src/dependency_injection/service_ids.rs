//! Service visibility for ContainerBuilder and the tables emitted by PhpDumper.
//! The caller supplies the existing order, including PHP's sort for removed IDs.

use crate::values::{Entry, visit};
use ext_php_rs::boxed::ZBox;
use ext_php_rs::ffi::{
    zend_hash_add_new, zend_hash_find_known_hash, zend_hash_index_find, zend_hash_index_update,
    zend_hash_update,
};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

unsafe extern "C" {
    fn symfony_zend_list_id(
        result: &mut ZendHashTable,
        position: u32,
        key: *const ZendStr,
        index: u64,
    );
    fn symfony_zend_list_root(result: &mut ZendHashTable, position: u32);
}

// array_unique keeps holes. The parent ID merge and array_values on
// unused tags instead renumber the surviving entries.
#[derive(Default)]
pub(super) struct Positions(u32);

impl Positions {
    pub(super) fn next(&mut self, duplicate: bool, compact: bool) -> Option<u32> {
        let position = self.0;
        if !duplicate || !compact {
            self.0 += 1;
        }
        (!duplicate).then_some(position)
    }
}

#[inline]
fn lookup<'a>(table: &'a ZendHashTable, key: Option<&ZendStr>, index: u64) -> Option<&'a Zval> {
    if table.nNumOfElements == 0 {
        return None;
    }
    // SAFETY: The source bucket roots the key and its cached hash. The
    // returned slot belongs to the other live map and cannot outlive it.
    unsafe {
        match key {
            Some(key) => zend_hash_find_known_hash(table, key),
            None => zend_hash_index_find(table, index),
        }
        .as_ref()
    }
}

fn contains(table: &ZendHashTable, entry: &Entry<'_>) -> bool {
    lookup(table, entry.key, entry.index).is_some()
}

fn emit(result: &mut ZendHashTable, position: u32, entry: &Entry<'_>) {
    let key = entry.key.map_or(std::ptr::null(), std::ptr::from_ref);
    // SAFETY: The fresh result owns its copy of the key. Integer keys
    // are formatted as signed PHP longs and never used as output offsets.
    unsafe { symfony_zend_list_id(result, position, key, entry.index) };
}

#[unsafe(no_mangle)]
extern "C" fn symfony_listed_service_ids(
    result: &mut ZendHashTable,
    maps: &[Option<&ZendHashTable>; 6],
) {
    let mut positions = Positions::default();
    let mut root_seen = false;
    let builder = maps[0].is_some();
    let (local, parent) = maps.split_at(2);
    // Keys inside one table are already unique. Earlier maps serve as
    // membership indexes, so there is no second allocation for seen IDs.
    for (i, map) in local.iter().enumerate() {
        let Some(source) = map else { continue };
        visit(source, |entry| {
            let duplicate = i != 0 && local[0].is_some_and(|old| contains(old, &entry));
            if let Some(position) = positions.next(duplicate, false) {
                root_seen |= entry
                    .key
                    .is_some_and(|key| key.as_bytes() == b"service_container");
                emit(result, position, &entry);
            }
            true
        });
    }
    if let Some(position) = positions.next(root_seen, false) {
        // SAFETY: The destination is a new map with capacity for the root.
        unsafe { symfony_zend_list_root(result, position) };
    }
    for (i, map) in parent.iter().enumerate() {
        let Some(source) = map else { continue };
        visit(source, |entry| {
            let duplicate = entry
                .key
                .is_some_and(|key| key.as_bytes() == b"service_container")
                || parent[..i]
                    .iter()
                    .flatten()
                    .any(|old| contains(old, &entry));
            if let Some(position) = positions.next(duplicate, builder)
                && !(builder && local.iter().flatten().any(|old| contains(old, &entry)))
            {
                emit(result, position, &entry);
            }
            true
        });
    }
}

#[derive(Clone, Copy)]
pub(super) enum Table {
    Synthetic,
    Private,
}

impl Table {
    pub(super) fn includes(self, flags: u8, id: &[u8]) -> Option<bool> {
        // Reading flags must succeed even on a hidden ID. Application
        // definitions still receive isSynthetic() or isPublic() in PHP.
        const SYNTHETIC: u8 = 1;
        const PUBLIC: u8 = 2;
        if flags > (SYNTHETIC | PUBLIC) {
            return None;
        }
        Some(match self {
            Self::Synthetic => flags & SYNTHETIC != 0 && id != b"service_container",
            Self::Private => flags & PUBLIC == 0 && !id.starts_with(b"."),
        })
    }
}

/// Both scans emit each key at most once. Check existing flags and
/// duplicate the array only on the first write. Zend keeps the original
/// key order and next free index, including after numeric deletions.
struct PrivateIds<'a> {
    original: &'a ZendHashTable,
    changes: Option<(ZBox<ZendHashTable>, Zval)>,
    capacity: u32,
}

#[inline]
fn private_ids<T>(
    destination: &mut Zval,
    capacity: u32,
    fill: impl FnOnce(&mut PrivateIds<'_>) -> Option<T>,
) -> Option<T> {
    let mut ids = PrivateIds {
        original: destination.array()?,
        changes: None,
        capacity,
    };
    let result = fill(&mut ids)?;
    if let Some((table, _)) = ids.changes {
        destination.set_hashtable(table);
    }
    Some(result)
}

impl PrivateIds<'_> {
    // Keep allocation and Zend writes out of the public-service loop.
    #[inline(never)]
    fn mark(&mut self, id: Option<&ZendStr>, index: u64) -> Option<()> {
        let mut insert = true;
        if self.original.nNumOfElements != 0 {
            let current = self
                .changes
                .as_ref()
                .map_or(self.original, |(table, _)| table);
            if let Some(value) = lookup(current, id, index) {
                if value.is_true() {
                    return Some(());
                }
                // Replacing a reference or object can expose earlier writes.
                if !value.is_false() {
                    return None;
                }
                insert = false;
            }
        }

        let (table, flag) = self.changes.get_or_insert_with(|| {
            let mut flag = Zval::new();
            flag.set_bool(true);
            let table = if self.original.nNumOfElements == 0
                && self.original.nNextFreeElement == i64::MIN
            {
                // Bound speculative allocation for mostly public containers.
                ZendHashTable::with_capacity(self.capacity.min(128))
            } else {
                // A deleted numeric key can still determine the next append.
                // Preallocation could make Zend choose packed storage for
                // the first integer and reset that cursor. Use PHP's copy.
                self.original.to_owned()
            };
            (table, flag)
        });
        // SAFETY: Only a private duplicate is writable. The source bucket
        // roots the key. Zend retains it and copies the plain boolean.
        // For an empty original, uniqueness follows from each scan below.
        // Otherwise the lookup checked the current table before writing.
        // Replacing a plain boolean cannot call back into PHP.
        let written = unsafe {
            match id {
                Some(name) if insert => {
                    zend_hash_add_new(&mut **table, std::ptr::from_ref(name).cast_mut(), flag)
                }
                Some(name) => {
                    zend_hash_update(&mut **table, std::ptr::from_ref(name).cast_mut(), flag)
                }
                None => zend_hash_index_update(&mut **table, index, flag),
            }
        };
        (!written.is_null()).then_some(())
    }
}

// The PHP array union keeps definitions before aliases and discards an
// alias even if the overlapping definition is public or hidden. Each
// surviving key can therefore be inserted at most once into a fresh map.
#[inline]
fn visit_services<'a>(
    definitions: &'a ZendHashTable,
    aliases: &'a ZendHashTable,
    mut accept: impl FnMut(Entry<'a>, bool) -> bool,
) -> Option<&'a Zval> {
    let mut last = None;
    if !visit(definitions, |entry| {
        last = Some(entry.value);
        accept(entry, false)
    }) {
        return None;
    }
    if aliases.nNumOfElements != 0
        && !visit(aliases, |entry| {
            if contains(definitions, &entry) {
                return true;
            }
            last = Some(entry.value);
            accept(entry, true)
        })
    {
        return None;
    }
    last
}

#[unsafe(no_mangle)]
extern "C" fn symfony_private_ids(ids: &mut Zval, definitions: &ZendHashTable) -> bool {
    private_ids(ids, definitions.nNumOfElements, |flags| {
        super::service_ids(definitions, Table::Private, |id| flags.mark(Some(id), 0))
    })
    .is_some()
}

/// Traverse PHP's left-biased union without allocating it. Publish the
/// private flags only after the last supported service has been visited.
#[unsafe(no_mangle)]
extern "C" fn symfony_finalize_ids(
    ids: &mut Zval,
    definitions: &ZendHashTable,
    aliases: &ZendHashTable,
) -> *const Zval {
    private_ids(
        ids,
        definitions
            .nNumOfElements
            .saturating_add(aliases.nNumOfElements),
        |flags| {
            visit_services(definitions, aliases, |entry, alias| {
                let removed = removed(entry.key.map(|id| id.as_bytes()), || {
                    // SAFETY: Only ordinary Definition and Alias bool slots are read.
                    unsafe { super::symfony_zend_retention_public(entry.value, alias) }
                });
                match removed {
                    Some(true) => flags.mark(entry.key, entry.index).is_some(),
                    Some(false) => true,
                    None => false,
                }
            })
        },
    )
    .map_or(std::ptr::null(), std::ptr::from_ref)
}

/// The builder skips hidden IDs *before* invoking isPrivate(). Unlike
/// PhpDumper, this also applies to aliases and integer keys.
pub(super) fn removed(id: Option<&[u8]>, public: impl FnOnce() -> i32) -> Option<bool> {
    if id.is_some_and(|id| id.starts_with(b".")) {
        return Some(false);
    }
    match public() {
        0 => Some(true),
        1 => Some(false),
        _ => None,
    }
}

/// ContainerBuilder::ANONYMOUS_ID_REGEXP under the C locale. IDs with
/// line breaks that need exporting use the original PHP exporter.
pub(super) fn anonymous(id: &[u8]) -> bool {
    let Some(bytes) = id.strip_prefix(b".") else {
        return false;
    };
    let digits = bytes.iter().take_while(|b| b.is_ascii_digit()).count();
    if digits == 0 || bytes.get(digits) != Some(&b'_') {
        return false;
    }
    let Some((stem, tail)) = bytes[digits + 1..].split_last_chunk::<8>() else {
        return false;
    };
    !stem.contains(&b'~')
        && tail[0] == b'~'
        && tail[1..]
            .iter()
            .all(|&b| b.is_ascii_alphanumeric() || matches!(b, b'.' | b'_'))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_the_parent_merge_closes_gaps() {
        let duplicates = [false, false, true, true, false, true, false];
        for (compact, expected) in [(false, [0, 1, 4, 6]), (true, [0, 1, 2, 3])] {
            let mut positions = Positions::default();
            let indices: Vec<_> = duplicates
                .into_iter()
                .filter_map(|duplicate| positions.next(duplicate, compact))
                .collect();
            assert_eq!(indices, expected);
        }
    }

    #[test]
    fn builder_skips_hidden_services_before_reading_visibility() {
        assert_eq!(removed(Some(b".hidden"), || panic!()), Some(false));
        assert_eq!(removed(Some(b"visible"), || -1), None);
        assert_eq!(removed(Some(b""), || 0), Some(true));
        assert_eq!(removed(Some(b"0.1"), || 1), Some(false));
    }

    #[test]
    fn numeric_ids_have_no_hidden_prefix() {
        assert_eq!(removed(None, || 0), Some(true));
        assert_eq!(removed(None, || 1), Some(false));
        assert_eq!(removed(None, || -1), None);
    }

    #[test]
    fn synthetic_and_private_are_independent() {
        assert_eq!(Table::Synthetic.includes(1, b"external"), Some(true));
        assert_eq!(Table::Private.includes(1, b"external"), Some(true));
        assert_eq!(Table::Private.includes(3, b"external"), Some(false));
        assert_eq!(Table::Private.includes(0, b".hidden"), Some(false));
        assert_eq!(Table::Private.includes(0, b""), Some(true));
        assert_eq!(
            Table::Synthetic.includes(3, b"service_container"),
            Some(false)
        );
        assert_eq!(Table::Synthetic.includes(255, b"service_container"), None);
        assert_eq!(Table::Private.includes(255, b".hidden"), None);
    }

    #[test]
    fn anonymous_ids_require_the_exact_suffix() {
        for value in [".1_~1234567", ".09_a.b~A0_.z9Z", ".123_a b~xyz...."] {
            assert!(anonymous(value.as_bytes()), "{value}");
        }
        for value in [
            "",
            ".",
            "._~1234567",
            ".0~1234567",
            ".9_a~b~1234567",
            ".9_x~123456",
            ".9_a~12345678",
            ".9_x~123-abc",
            "9_x~1234567",
        ] {
            assert!(!anonymous(value.as_bytes()), "{value}");
        }
    }
}
