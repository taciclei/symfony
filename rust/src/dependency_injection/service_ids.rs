//! Service visibility for ContainerBuilder and the tables emitted by PhpDumper.
//! The caller supplies the existing order, including PHP's sort for removed IDs.

use crate::values::{Entry, visit};
use ext_php_rs::ffi::{zend_hash_find_known_hash, zend_hash_index_find};
use ext_php_rs::types::{ZendHashTable, ZendStr};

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

fn contains(table: &ZendHashTable, entry: &Entry<'_>) -> bool {
    if table.nNumOfElements == 0 {
        return false;
    }
    // SAFETY: The source roots the key and its cached hash. Only probe
    // the other live map, without dereferencing the matching value.
    unsafe {
        match entry.key {
            Some(key) => !zend_hash_find_known_hash(table, key).is_null(),
            None => !zend_hash_index_find(table, entry.index).is_null(),
        }
    }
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
