//! ContainerBuilder resolves arguments in insertion order. One factory
//! can change the meaning of every later reference, even a cached one.
use super::{
    slot, symfony_zend_alias_order, symfony_zend_reference_id, symfony_zend_reference_write,
};
use crate::values::{dense_buckets, packed};
use ext_php_rs::ffi::Bucket;
use ext_php_rs::types::{ZendHashTable, ZendObject, Zval};

unsafe extern "C" {
    fn symfony_zend_runtime_parameter(owner: *const ZendObject, value: *const Zval) -> *const Zval;
}

const LIMIT: u32 = 65_536;

// These values describe the output slot to the Zend adapter.
const FALLBACK: u8 = 0;
const UNCHANGED: u8 = 1;
const RESOLVED: u8 = 2;
const PENDING: u8 = 3;
const LAST: u8 = 4;

enum Items<'a> {
    List(&'a [Zval]),
    Map(&'a [Bucket]),
}

impl<'a> Items<'a> {
    fn read(table: &'a ZendHashTable, remaining: &mut u32) -> Option<Self> {
        *remaining = remaining.checked_sub(table.nNumUsed)?;
        // PHP writes a copy on the first assignment. An exhausted array
        // cursor restarts there, even if all elements are literals.
        if table.nNumUsed != 0 && table.nInternalPointer >= table.nNumUsed {
            return None;
        }
        if let Some(items) = packed(table) {
            Some(Self::List(items))
        } else {
            dense_buckets(table).map(Self::Map)
        }
    }

    fn at(&self, index: usize) -> &'a Zval {
        match self {
            Self::List(items) => &items[index],
            Self::Map(entries) => &entries[index].val,
        }
    }

    fn replace(&self, result: &mut Zval, source: &ZendHashTable, index: usize, value: &Zval) {
        let (key, id) = match self {
            Self::List(_) => (std::ptr::null(), index as u64),
            Self::Map(entries) => (entries[index].key.cast_const(), entries[index].h),
        };
        // SAFETY: The original dense table roots every entry. Zend
        // duplicates it once, preserving its keys, cursor and next index.
        // Replaced references remain owned by the original throughout.
        unsafe { symfony_zend_reference_write(result, source, key, id, value) };
    }
}

fn literal(value: &Zval, depth: u8, remaining: &mut u32) -> bool {
    if value.is_reference() {
        return false;
    }
    let Some(table) = value.array() else {
        return value.is_scalar() || value.is_null();
    };
    if depth == 0 {
        return false;
    }
    let Some(items) = Items::read(table, remaining) else {
        return false;
    };
    (0..table.nNumUsed as usize).all(|i| literal(items.at(i), depth - 1, remaining))
}

struct Services<'a> {
    builder: &'a ZendObject,
    inline: &'a ZendHashTable,
    private: &'a ZendHashTable,
    shared: &'a ZendHashTable,
}

impl<'a> Services<'a> {
    fn cached(&self, value: &Zval) -> Option<&'a Zval> {
        if !value.is_object() || value.is_reference() {
            return None;
        }
        let mut behavior = 0;
        let mut typed = false;
        // SAFETY: The input owns this object. Only ordinary, non-lazy
        // Reference and TypedReference instances lend their initialized ID.
        let id = unsafe { symfony_zend_reference_id(value, &mut behavior, &mut typed).as_ref() };
        let Some(id) = id else {
            // SAFETY: The exact builder keeps the bag alive throughout the
            // scan. The adapter rejects overrides, hooks and special keys.
            let entry = unsafe { symfony_zend_runtime_parameter(self.builder, value).as_ref()? };
            return (!entry.is_reference()
                && (entry.is_scalar() || entry.is_null() || entry.is_array()))
            .then_some(entry);
        };
        for map in [self.inline, self.private, self.shared] {
            if let Some(service) = slot(map, id) {
                return (service.is_object() && !service.is_reference()).then_some(service);
            }
        }
        None
    }
}

// Keep the complete set of active positions even after a cache hit.
// The first unresolved entry invalidates all speculative lookups.
struct Plan<T> {
    positions: Vec<usize>,
    cached: Vec<T>,
}

impl<T> Plan<T> {
    fn new() -> Self {
        Self {
            positions: Vec::new(),
            cached: Vec::new(),
        }
    }

    fn visit(&mut self, index: usize, lookup: impl FnOnce() -> Option<T>) {
        if self.positions.len() == self.cached.len()
            && let Some(service) = lookup()
        {
            self.cached.push(service);
        }
        self.positions.push(index);
    }
}

impl Plan<&Zval> {
    fn finish(mut self, out: &mut Zval, table: &ZendHashTable, items: Items<'_>) -> u8 {
        if self.positions.is_empty() {
            return UNCHANGED;
        }
        if self.positions.len() == self.cached.len() {
            for (index, value) in self.positions.into_iter().zip(self.cached) {
                items.replace(out, table, index, value);
            }
            return RESOLVED;
        }

        // A trailing literal releases the previous loop value before
        // PHP frees its foreach snapshot. Keep that assignment in PHP.
        let last = table.nNumUsed as usize - 1;
        if self.positions.last() != Some(&last) {
            self.positions.push(last);
        }
        if self.positions.len() == table.nNumUsed as usize {
            return FALLBACK;
        }
        // SAFETY: Every position identifies a live slot in this table,
        // in order. No callback runs until Zend has copied the subset.
        unsafe {
            symfony_zend_alias_order(out, table, self.positions.as_ptr(), self.positions.len())
        };
        PENDING
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_runtime_resolution(
    out: &mut Zval,
    builder: &ZendObject,
    table: &ZendHashTable,
    inline: &ZendHashTable,
    private: &ZendHashTable,
    shared: &ZendHashTable,
) -> u8 {
    let mut remaining = LIMIT;
    let Some(items) = Items::read(table, &mut remaining) else {
        return FALLBACK;
    };
    let services = Services {
        builder,
        inline,
        private,
        shared,
    };
    let mut plan = Plan::new();
    for i in 0..table.nNumUsed as usize {
        let value = items.at(i);
        if value.is_reference() {
            return FALLBACK;
        }
        if !literal(value, 32, &mut remaining) {
            // Most service constructors have only one dependency after
            // a literal prefix. Skip both vectors and the subset array.
            if plan.positions.is_empty() && i + 1 == table.nNumUsed as usize {
                let Some(hit) = services.cached(value) else {
                    return LAST;
                };
                items.replace(out, table, i, hit);
                return RESOLVED;
            }
            plan.visit(i, || services.cached(value));
        }
    }
    plan.finish(out, table, items)
}

#[cfg(test)]
mod tests {
    use super::Plan;

    #[test]
    fn a_miss_stops_speculation_without_losing_earlier_positions() {
        for missing in 0..=8 {
            let mut plan = Plan::new();
            for i in 0..8 {
                plan.visit(i * 3, || {
                    assert!(i <= missing);
                    (i != missing).then_some(i)
                });
            }
            assert_eq!(plan.cached.len(), missing);
            assert_eq!(plan.positions, [0, 3, 6, 9, 12, 15, 18, 21]);
        }
    }
}
