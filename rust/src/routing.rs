use crate::values::builtin_function;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ArrayKey, ZendHashTable, Zval};
use std::cmp::Reverse;
use std::mem::MaybeUninit;

#[php_function]
pub fn symfony_rust_route_sort_builtin() -> bool {
    builtin_function(r"symfony\component\routing\uksort", "uksort")
}

// Keep the original key type and bytes, even for numeric-looking and
// non-UTF-8 route names.
fn key(name: &Zval) -> Option<ArrayKey<'_>> {
    if let Some(index) = name.long() {
        Some(ArrayKey::Long(index))
    } else {
        name.zend_str().map(ArrayKey::ZendString)
    }
}

fn order<T>(entries: &mut [(i64, T)]) {
    // Stable ties are part of the routing contract. Negating the priority
    // would overflow for PHP_INT_MIN.
    entries.sort_by_key(|(priority, _)| Reverse(*priority));
}

fn sorted_routes(routes: &Zval, priorities: &ZendHashTable) -> Option<Zval> {
    let source = routes.array()?;
    let size = source.nNumOfElements as usize;
    let mut iter = source.iter();
    let mut next = || {
        let (name, route) = iter.next_zval()?;
        // A nonstandard map restored by user code can require PHP reference
        // or comparison semantics. Do not publish a partial ordering.
        if !route.is_object() || route.is_reference() {
            return None;
        }
        let priority = match priorities.get(key(&name)?) {
            Some(value) => value.dereference().long()?,
            None => 0,
        };
        Some((priority, (name, route)))
    };
    // Small collections are common during imports. Avoid allocating a
    // sorting buffer when there is only one possible comparison.
    if size == 2 {
        let mut pair = [next()?, next()?];
        if pair[0].0 < pair[1].0 {
            pair.swap(0, 1);
        } else if source.nInternalPointer == 0 {
            return Some(routes.shallow_clone());
        }
        return publish(source, pair);
    }
    if size <= 1 && source.nInternalPointer == 0 {
        if size == 1 {
            next()?;
        }
        return Some(routes.shallow_clone());
    }
    let mut entries = Vec::with_capacity(size);
    for _ in 0..size {
        entries.push(next()?);
    }
    if source.nInternalPointer == 0 && entries.is_sorted_by_key(|(p, _)| Reverse(*p)) {
        return Some(routes.shallow_clone());
    }
    order(&mut entries);
    publish(source, entries)
}

fn publish<'a>(
    source: &ZendHashTable,
    entries: impl IntoIterator<Item = (i64, (Zval, &'a Zval))>,
) -> Option<Zval> {
    let mut sorted = ZendHashTable::with_capacity(source.nNumOfElements);
    for (_, (name, route)) in entries {
        let index = key(&name)?;
        sorted.insert(index, route.shallow_clone()).ok()?;
    }
    // A previous removal can leave the next append index above every live key.
    sorted.nNextFreeElement = source.nNextFreeElement;
    let mut result = Zval::null();
    result.set_hashtable(sorted);
    Some(result)
}

// Zend owns both inputs for this call. The sorted array holds the same PHP
// objects and is published only after every key and value has been checked.
#[unsafe(no_mangle)]
extern "C" fn symfony_route_order(
    result: &mut MaybeUninit<Zval>,
    routes: &Zval,
    priorities: &ZendHashTable,
) {
    result.write(sorted_routes(routes, priorities).unwrap_or_else(Zval::null));
}

pub(crate) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_route_sort_builtin))
}

#[cfg(test)]
mod tests {
    use super::order;

    #[test]
    fn priorities_are_descending_and_stable_across_the_full_range() {
        let mut routes = [
            (0, 'a'),
            (i64::MIN, 'b'),
            (3, 'c'),
            (i64::MAX, 'd'),
            (0, 'e'),
            (3, 'f'),
        ];
        order(&mut routes);
        assert_eq!(routes.map(|(_, id)| id), ['d', 'c', 'f', 'a', 'e', 'b']);
    }
}
