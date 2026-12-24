//! Detect products required while configuring their own factory builder.
//! A named service only propagates constructor dependencies. An inlined
//! definition also runs its setters and configurator before it can return.

use super::{
    retention_slot, slot, symfony_resolve_definition, symfony_zend_proxy_fields,
    symfony_zend_reference_id,
};
use ext_php_rs::{
    flags::DataType,
    types::{ZendHashTable, ZendStr, Zval},
};
use std::collections::HashSet;

unsafe extern "C" {
    fn symfony_zend_factory_builder_fields(value: &Zval, fields: *mut *const Zval) -> i32;
    fn symfony_zend_factory_builder_name(
        definitions: &ZendHashTable,
        index: usize,
    ) -> *const ZendStr;
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum Edge {
    Product,
    Seen,
    Follow,
}

#[derive(Default)]
struct Visited<'a>(HashSet<&'a [u8]>);

impl<'a> Visited<'a> {
    fn edge(&mut self, product: &[u8], id: &'a [u8]) -> Edge {
        if id == product {
            Edge::Product
        } else if self.0.insert(id) {
            Edge::Follow
        } else {
            Edge::Seen
        }
    }
}

struct Fields<'a> {
    values: [&'a Zval; 5],
    deferred: bool,
}

fn fields(value: &Zval) -> Option<Fields<'_>> {
    let mut ptrs = [std::ptr::null(); 5];
    // SAFETY: The exact initialized Definition roots all five checked fields.
    // No PHP call or mutation is possible while this walk borrows them.
    let flags = unsafe { symfony_zend_factory_builder_fields(value, ptrs.as_mut_ptr()) };
    if flags < 0 {
        return None;
    }
    // SAFETY: Success above guarantees five initialized slots.
    let values = ptrs.map(|p| unsafe { &*p });
    Some(Fields {
        values,
        deferred: flags != 0,
    })
}

struct Graph<'a> {
    definitions: &'a ZendHashTable,
    aliases: &'a ZendHashTable,
}

impl<'a> Graph<'a> {
    // A nested option distinguishes a non-Reference from a deferred alias.
    fn reference(&self, value: &'a Zval) -> Option<Option<&'a Zval>> {
        if !value.is_object() {
            return None;
        }
        let mut behavior = 0;
        let mut typed = false;
        // SAFETY: The object is rooted by the graph. Custom and lazy
        // references never expose an ID, so their PHP callbacks still run.
        let id = unsafe { symfony_zend_reference_id(value, &mut behavior, &mut typed).as_ref() };
        let Some(id) = id else { return Some(None) };
        if self.aliases.nNumOfElements == 0 {
            return Some(Some(id));
        }
        // SAFETY: The result is the original ID or a checked alias field
        // borrowed from this same builder. A null pointer requires PHP.
        let resolved = unsafe { symfony_resolve_definition(self.aliases, id, false).as_ref()? };
        Some(Some(resolved))
    }
}

struct Walk<'a, 'g> {
    graph: &'g Graph<'a>,
    product: &'a ZendStr,
    visited: Visited<'a>,
    remaining: usize,
    path: Vec<&'a ZendStr>,
}

impl<'a> Walk<'a, '_> {
    fn visit(&mut self, values: &[&'a Zval], depth: u8) -> Option<bool> {
        for value in values {
            if self.value(value, depth)? {
                return Some(true);
            }
        }
        Some(false)
    }

    fn value(&mut self, value: &'a Zval, depth: u8) -> Option<bool> {
        self.remaining = self.remaining.checked_sub(1)?;
        if depth == 0 || value.is_reference() || value.is_indirect() {
            return None;
        }
        if let Some(table) = value.array() {
            for i in 0..table.nNumUsed as usize {
                let item = retention_slot(table, i)?;
                if !matches!(item.get_type(), DataType::Undef) && self.value(item, depth - 1)? {
                    return Some(true);
                }
            }
            return Some(false);
        }
        if !value.is_object() {
            return Some(false);
        }
        let Some(id) = self.graph.reference(value)? else {
            return self.visit(&fields(value)?.values, depth - 1);
        };
        let name = id.zend_str()?;
        match self.visited.edge(self.product.as_bytes(), name.as_bytes()) {
            Edge::Product => return Some(true),
            Edge::Seen => return Some(false),
            Edge::Follow => {}
        }
        let Some(definition) = slot(self.graph.definitions, id) else {
            return Some(false);
        };
        let next = fields(definition)?;
        if next.deferred || !self.visit(&next.values[..2], depth - 1)? {
            return Some(false);
        }
        // Record the successful branch on return. A failed sibling cannot
        // leak into the exception, and valid graphs allocate no path.
        self.path.push(name);
        Some(true)
    }
}

fn check(out: &mut Zval, graph: Graph<'_>) -> Option<()> {
    let definitions = graph.definitions;
    for i in 0..definitions.nNumUsed as usize {
        let definition = retention_slot(definitions, i)?;
        if matches!(definition.get_type(), DataType::Undef) {
            continue;
        }
        let mut lazy = false;
        // SAFETY: This accessor borrows an exact Definition's initialized
        // factory without touching a custom getter or a lazy object.
        let factory = unsafe { symfony_zend_proxy_fields(definition, &mut lazy).as_ref()? };
        let Some(pair) = factory.array() else {
            continue;
        };
        let target = pair.get_index(0)?;
        if target.is_reference() || target.is_indirect() {
            return None;
        }
        if !target.is_object() {
            continue;
        }
        let owner = graph.reference(target)?;
        let builder = if let Some(id) = owner {
            let Some(value) = slot(definitions, id) else {
                continue;
            };
            value
        } else {
            target
        };
        let setup = fields(builder)?.values;
        if setup[2].array()?.nNumOfElements == 0
            && setup[3].array()?.nNumOfElements == 0
            && setup[4].is_null()
        {
            continue;
        }
        // SAFETY: The active definition's key stays valid for the whole
        // call. Numeric product IDs keep PHP's original path types.
        let product = unsafe { symfony_zend_factory_builder_name(definitions, i).as_ref()? };
        let mut walk = Walk {
            graph: &graph,
            product,
            visited: Visited::default(),
            remaining: 65_536,
            path: Vec::new(),
        };
        if walk.visit(&setup[2..], 64)? {
            let mut path = ZendHashTable::with_capacity((walk.path.len() + 3) as u32);
            let via = owner.and_then(Zval::zend_str);
            for name in [product]
                .into_iter()
                .chain(via)
                .chain(walk.path.into_iter().rev())
                .chain([product])
            {
                let mut key = Zval::null();
                key.set_zend_string(name.to_owned());
                path.push(key).ok()?;
            }
            out.set_hashtable(path);
            return Some(());
        }
    }
    out.set_bool(true);
    Some(())
}

#[unsafe(no_mangle)]
extern "C" fn symfony_factory_builder_cycle(
    out: &mut Zval,
    definitions: &ZendHashTable,
    aliases: &ZendHashTable,
) {
    // The adapter initializes out to null. Any unsupported value restarts
    // the unmodified PHP traversal before the first observable callback.
    let _ = check(
        out,
        Graph {
            definitions,
            aliases,
        },
    );
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_constructor_path_only_reports_the_product() {
        let mut seen = Visited::default();
        assert_eq!(Edge::Follow, seen.edge(b"product", b"mid"));
        assert_eq!(Edge::Seen, seen.edge(b"product", b"mid"));
        assert_eq!(Edge::Product, seen.edge(b"product", b"product"));
        assert_eq!(Edge::Product, seen.edge(b"product", b"product"));
    }

    #[test]
    fn separate_builds_and_binary_ids_do_not_share_visits() {
        for _ in 0..2 {
            let mut seen = Visited::default();
            assert_eq!(Edge::Follow, seen.edge(b"x", b"x\xff"));
            assert_eq!(Edge::Follow, seen.edge(b"x", b"x\xfe"));
            assert_eq!(Edge::Seen, seen.edge(b"x", b"x\xff"));
        }
    }
}
