use crate::values::{builtin_function, declared_field, lookup_string};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};
use std::mem::MaybeUninit;

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_route_alias_builtin))
        .function(wrap_function!(symfony_rust_route_compiler_search_builtin))
}

#[php_function]
pub fn symfony_rust_route_alias_builtin() -> bool {
    builtin_function(r"symfony\component\routing\array_search", "array_search")
}

#[php_function]
pub fn symfony_rust_route_compiler_search_builtin() -> bool {
    builtin_function(
        r"symfony\component\routing\generator\dumper\array_search",
        "array_search",
    )
}

fn next<'a>(aliases: &'a ZendHashTable, name: &Zval) -> Option<&'a Zval> {
    let alias = lookup_string(aliases, name)?;
    read_id(alias)
}

unsafe extern "C" {
    fn symfony_zend_route_alias_id(alias: &Zval) -> *const Zval;
}

pub(super) fn read_id(alias: &Zval) -> Option<&Zval> {
    // SAFETY: Zend checks the concrete alias and the two declared slots.
    // The live alias owns this string, and no PHP callback runs during traversal.
    unsafe { symfony_zend_route_alias_id(alias).as_ref() }
}

fn same(a: &Zval, b: &Zval) -> bool {
    a.zend_str()
        .zip(b.zend_str())
        .is_some_and(|(x, y)| x.as_bytes() == y.as_bytes())
}

// Advance the second cursor by a full period. The first point where both
// names agree is the start of the loop, excluding the non-cyclic prefix.
#[cold]
fn cycle(aliases: &ZendHashTable, start: &Zval, period: usize) -> Option<Zval> {
    let (mut first, mut other) = (start, start);
    for _ in 0..period {
        other = next(aliases, other)?;
    }
    while !same(first, other) {
        first = next(aliases, first)?;
        other = next(aliases, other)?;
    }
    let mut path = ZendHashTable::with_capacity(u32::try_from(period + 1).ok()?);
    path.push(first.shallow_clone()).ok()?;
    for _ in 0..period {
        first = next(aliases, first)?;
        path.push(first.shallow_clone()).ok()?;
    }
    let mut result = Zval::null();
    result.set_hashtable(path);
    Some(result)
}

// Brent's algorithm compares each name against a checkpoint that moves
// after 1, 2, 4, ... steps. Acyclic lookups never allocate a visited list.
struct Checkpoint<T> {
    anchor: T,
    distance: usize,
    span: usize,
}

impl<T: Copy> Checkpoint<T> {
    fn new(start: T) -> Self {
        Self {
            anchor: start,
            distance: 0,
            span: 1,
        }
    }

    fn advance(&mut self, current: T, same: impl FnOnce(T, T) -> bool) -> Option<usize> {
        self.distance += 1;
        if same(current, self.anchor) {
            return Some(self.distance);
        }
        if self.distance == self.span {
            self.span *= 2;
            self.anchor = current;
            self.distance = 0;
        }
        None
    }
}

fn target(collection: &Zval, start: &Zval) -> Option<Zval> {
    let aliases = declared_field(
        collection,
        r"Symfony\Component\Routing\RouteCollection",
        "aliases",
    )?
    .dereference()
    .array()?;
    let mut current = start;
    let mut checkpoint = Checkpoint::new(start);
    loop {
        let Some(alias) = lookup_string(aliases, current) else {
            return Some(current.shallow_clone());
        };
        current = read_id(alias)?;
        if let Some(period) = checkpoint.advance(current, same) {
            return cycle(aliases, start, period);
        }
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_alias(result: &mut MaybeUninit<Zval>, collection: &Zval, name: &Zval) {
    result.write(target(collection, name).unwrap_or_else(Zval::null));
}

#[cfg(test)]
mod tests {
    use super::Checkpoint;

    #[test]
    fn distinct_names_never_cycle() {
        let mut checkpoint = Checkpoint::new(0);
        for id in 1..=4096 {
            assert_eq!(None, checkpoint.advance(id, |a, b| a == b));
        }
    }

    #[test]
    fn period_excludes_the_prefix() {
        for prefix in 0..=32 {
            for length in 1..=32 {
                let mut checkpoint = Checkpoint::new(0);
                let mut current = 0;
                let detected = (0..4 * (prefix + length)).find_map(|_| {
                    current += 1;
                    if current == prefix + length {
                        current = prefix;
                    }
                    checkpoint.advance(current, |a, b| a == b)
                });
                assert_eq!(Some(length), detected, "prefix {prefix}");
            }
        }
    }
}
