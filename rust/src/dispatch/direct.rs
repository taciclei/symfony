use ext_php_rs::exception::PhpResult;
use ext_php_rs::types::{ZendHashTable, Zval};

use crate::listener_array;
use crate::registry::{
    array, contains, copy, insert, is_closure, is_lazy, key, matches, pending_exception, remove,
    sort_priorities,
};
use crate::values::{lookup_string, visit};

// More matches than this for one removal use the adapter.
const MATCHES: usize = 8;

fn bucket(listener: &Zval) -> PhpResult<Zval> {
    let mut bucket = Zval::new_array();
    listener_array(&mut bucket)?.push(copy(listener))?;
    Ok(bucket)
}

// Collect positions during a borrowed scan without allocating.
struct Positions<T> {
    items: [T; MATCHES],
    count: usize,
}

impl<T: Copy + Default> Positions<T> {
    fn new() -> Self {
        Self {
            items: [T::default(); MATCHES],
            count: 0,
        }
    }

    fn push(&mut self, item: T) -> bool {
        let Some(slot) = self.items.get_mut(self.count) else {
            return false;
        };
        *slot = item;
        self.count += 1;
        true
    }

    fn as_slice(&self) -> &[T] {
        &self.items[..self.count]
    }
}

fn append(registry: &mut Zval, name: &Zval, listener: &Zval, priority: i64) -> PhpResult {
    let registry = listener_array(registry)?;
    if let Some(groups) = registry.get_mut(key(name)?) {
        let groups = listener_array(groups)?;
        if let Some(bucket) = groups.get_index_mut(priority) {
            listener_array(bucket)?.push(copy(listener))?;
        } else {
            groups.insert_at_index(priority, bucket(listener)?)?;
        }
        return Ok(());
    }
    let mut groups = Zval::new_array();
    listener_array(&mut groups)?.insert_at_index(priority, bucket(listener)?)?;
    registry.insert(key(name)?, groups)?;
    Ok(())
}

#[unsafe(no_mangle)]
pub(crate) extern "C" fn symfony_event_add(
    registry: &mut Zval,
    name: &Zval,
    listener: &Zval,
    priority: i64,
) -> bool {
    // The adapter reports malformed registries.
    registry.array().is_some_and(|registry| {
        lookup_string(registry, name).is_none_or(|groups| {
            groups.array().is_some_and(|groups| {
                groups
                    .get_index(priority)
                    .is_none_or(|bucket| bucket.dereference().is_array())
            })
        })
    }) && append(registry, name, listener, priority).is_ok()
}

// Flatten a registration without lazy listeners or deferred removals. No
// factory can run, so the caches stay in place during the whole sort.
#[unsafe(no_mangle)]
extern "C" fn symfony_event_sort(
    registry: &mut Zval,
    sorted: &mut Zval,
    removed: &Zval,
    name: Option<&Zval>,
) -> bool {
    let Some(name) = name else {
        return false;
    };
    let plain = !contains(removed, name).unwrap_or(true)
        && sorted
            .array()
            .is_some_and(|sorted| lookup_string(sorted, name).is_none())
        && registry
            .array()
            .and_then(|registry| lookup_string(registry, name)?.array())
            .is_some_and(|groups| {
                !groups.is_empty()
                    && visit(groups, |group| {
                        group.value.dereference().array().is_some_and(|listeners| {
                            !listeners.is_empty()
                                && visit(listeners, |entry| !is_lazy(entry.value.dereference()))
                        })
                    })
            });
    plain && flatten(registry, sorted, name).is_ok()
}

fn flatten(registry: &mut Zval, sorted: &mut Zval, name: &Zval) -> PhpResult {
    let Some(groups) = listener_array(registry)?.get_mut(key(name)?) else {
        return Ok(());
    };
    if array(groups)?.len() > 1 {
        listener_array(groups)?;
        sort_priorities(groups)?;
    }
    let mut list = Zval::new_array();
    let target = listener_array(&mut list)?;
    for (_, group) in array(groups)?.iter() {
        for (_, listener) in array(group)?.iter() {
            target.push(copy(listener))?;
        }
    }
    insert(sorted, name, list)
}

// Priority and index of each match, then the priorities left empty.
type Matches = (Positions<(i64, i64)>, Positions<i64>);

// Lazy entries defer the removal and lazy needles run their factory. The
// adapter handles both. Everything else compares without user code.
fn find(groups: &ZendHashTable, needle: &Zval) -> Option<Matches> {
    let closure = is_closure(needle);
    let mut found = Positions::new();
    let mut empty = Positions::new();
    let plain = visit(groups, |group| {
        let Some(listeners) = group.value.dereference().array() else {
            return false;
        };
        let priority = group.index as i64;
        let before = found.count;
        let plain = visit(listeners, |entry| {
            let listener = entry.value.dereference();
            if is_lazy(listener) || entry.key.is_some() {
                return false;
            }
            let hit = if closure {
                is_closure(listener) && matches(listener, needle).unwrap_or(false)
            } else {
                listener.is_identical(needle)
            };
            !hit || found.push((priority, entry.index as i64))
        });
        plain
            && group.key.is_none()
            && (found.count - before != listeners.len() || empty.push(priority))
    });
    plain.then_some((found, empty))
}

fn erase(
    registry: &mut Zval,
    name: &Zval,
    found: &[(i64, i64)],
    empty: &[i64],
    released: &mut impl FnMut(Option<Zval>),
) -> PhpResult {
    let Some(groups) = listener_array(registry)?.get_mut(key(name)?) else {
        return Ok(());
    };
    let groups = listener_array(groups)?;
    for (priority, index) in found {
        // An active sort may hold this bucket by reference. Take each entry
        // out before the bucket itself, even when none is left.
        if let Some(bucket) = groups.get_index_mut(*priority) {
            released(listener_array(bucket)?.remove_index(*index));
        }
    }
    for priority in empty {
        released(groups.remove_index(*priority));
    }
    Ok(())
}

// Remove live registrations and invalidate both caches. Released values
// are destroyed last, once every table has reached its final state.
#[unsafe(no_mangle)]
pub(crate) extern "C" fn symfony_event_remove(
    registry: &mut Zval,
    sorted: &mut Zval,
    optimized: &mut Zval,
    name: &Zval,
    needle: &Zval,
) -> bool {
    if is_lazy(needle) || !sorted.dereference().is_array() {
        return false;
    }
    let Some(groups) = registry
        .array()
        .map(|registry| lookup_string(registry, name))
    else {
        return false;
    };
    let Some(groups) = groups else {
        return true;
    };
    let Some((found, empty)) = groups.array().and_then(|groups| find(groups, needle)) else {
        return false;
    };
    if pending_exception().is_err() {
        return false;
    }
    // Every match, every emptied bucket and one entry per cache.
    let mut values: [Option<Zval>; 2 * MATCHES + 2] = [const { None }; 2 * MATCHES + 2];
    let mut slots = values.iter_mut();
    let mut released = |value: Option<Zval>| {
        if value.is_some()
            && let Some(slot) = slots.next()
        {
            *slot = value;
        }
    };
    let (found, empty) = (found.as_slice(), empty.as_slice());
    if erase(registry, name, found, empty, &mut released).is_err() {
        return false;
    }
    if !found.is_empty() {
        released(remove(sorted, name).ok().flatten());
        if optimized.dereference().is_array() {
            released(remove(optimized, name).ok().flatten());
        }
    }
    drop(values);
    true
}
