//! Direct #[AsCallable] methods and precedence of relay tags. PHP owns
//! attribute construction, autoconfiguration rules and closure services.

use super::{entry, scalar_tree, symfony_zend_inherit_write};
use crate::values::{dense_buckets, packed};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

const CALLABLE: &[u8] = br"symfony\component\dependencyinjection\attribute\ascallable";

unsafe extern "C" {
    fn symfony_zend_callable_inactive(value: &Zval) -> bool;
    fn symfony_zend_callable_slot(
        methods: &ZendHashTable,
        slot: u32,
        attribute: &mut *const ZendStr,
    ) -> i32;
    fn symfony_zend_callable_tags(
        out: &mut Zval,
        methods: &ZendHashTable,
        slots: *const u32,
        count: usize,
    );
}

// Only an entirely inactive snapshot can be skipped. Once a service
// participates, a PHP callback may enable any of the following entries.
#[unsafe(no_mangle)]
extern "C" fn symfony_callable_idle(definitions: &ZendHashTable) -> bool {
    let inactive = |value: &Zval| {
        // SAFETY: Entries are rooted by the immutable snapshot. The accessor
        // refuses custom and lazy definitions before reading any fields.
        unsafe { symfony_zend_callable_inactive(value) }
    };
    if let Some(entries) = dense_buckets(definitions) {
        entries.iter().all(|entry| inactive(&entry.val))
    } else {
        packed(definitions).is_some_and(|entries| entries.iter().all(inactive))
    }
}

// Unknown attributes can trigger autoloading through IS_INSTANCEOF.
// Leave the entire class to PHP before emitting even the first tag.
fn collect<'a>(
    count: u32,
    mut read: impl FnMut(u32) -> Option<Option<&'a [u8]>>,
) -> Option<Vec<u32>> {
    if count > 65_536 {
        return None;
    }
    let mut slots = Vec::new();
    for slot in 0..count {
        match read(slot)? {
            None => {}
            Some(CALLABLE) => slots.push(slot),
            Some(_) => return None,
        }
    }
    Some(slots)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_callable_methods(out: &mut Zval, methods: &ZendHashTable) {
    let selected = collect(methods.nNumUsed, |slot| {
        let mut name = std::ptr::null();
        // SAFETY: The linked class roots the mixed method table, including
        // each lowercase attribute name. No PHP callback runs in this scan.
        match unsafe { symfony_zend_callable_slot(methods, slot, &mut name) } {
            0 => Some(None),
            // SAFETY: A positive match supplies the attribute's borrowed name.
            1 => Some(Some(unsafe { name.as_ref()? }.as_bytes())),
            _ => None,
        }
    });
    if let Some(slots) = selected {
        // SAFETY: Only validated methods are visited. Zend copies the method
        // and scope names into new arrays before the slot vector is dropped.
        unsafe { symfony_zend_callable_tags(out, methods, slots.as_ptr(), slots.len()) };
    }
}

// Record direct declarations immediately. Apply inherited rules in their
// original order only after every direct declaration has been visited.
fn declarations<T>(
    tags: impl Iterator<Item = Option<(T, bool)>>,
    mut write: impl FnMut(T, bool) -> bool,
) -> Option<()> {
    let mut first = None;
    let mut inherited = Vec::new();
    for tag in tags {
        let (pair, rule) = tag?;
        if rule {
            if first.is_none() {
                first = Some(pair);
            } else {
                inherited.push(pair);
            }
        } else if !write(pair, false) {
            return None;
        }
    }
    first
        .into_iter()
        .chain(inherited)
        .all(|v| write(v, true))
        .then_some(())
}

fn declaration(tag: &Zval) -> Option<((&Zval, &Zval), bool)> {
    if tag.is_reference() {
        return None;
    }
    let row = tag.array()?;
    let method = row.get("method")?;
    let class = row.get("declared_by")?;
    if method.is_reference() || class.is_reference() || !class.is_string() {
        return None;
    }
    // Numeric keys would be converted to integers by PHP.
    if matches!(method.zend_str()?.as_bytes().first()?, b'-' | b'0'..=b'9') {
        return None;
    }
    let inherited = match row.get("inherited") {
        None => false,
        Some(v) if !v.is_reference() => v.bool()?,
        _ => return None,
    };
    Some(((method, class), inherited))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_callable_declarations(out: &mut Zval, tags: &ZendHashTable) {
    let Some(rows) = packed(tags).filter(|v| v.len() <= 4096) else {
        return;
    };
    let mut map = ZendHashTable::with_capacity(tags.nNumOfElements);
    let result = declarations(rows.iter().map(declaration), |(key, value), inherited| {
        if inherited && entry(&map, key).is_some() {
            return true;
        }
        let Some(name) = key.zend_str() else {
            return false;
        };
        // SAFETY: Each string is rooted by the input. Only strings enter
        // the new table, so a replacement cannot trigger a destructor.
        unsafe { symfony_zend_inherit_write(&mut *map, name, 0, false, value) }
    });
    if result.is_some() {
        out.set_hashtable(map);
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_callable_scalars(attributes: &Zval) -> bool {
    let mut remaining = 512;
    scalar_tree(attributes, 16, &mut remaining)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn direct_methods_keep_source_order_without_touching_a_prototype() {
        let input = [None, Some(CALLABLE), None, Some(CALLABLE)];
        assert_eq!(Some(vec![1, 3]), collect(4, |i| Some(input[i as usize])));
        assert_eq!(Some(vec![]), collect(0, |_| unreachable!()));
    }

    #[test]
    fn a_subclass_or_unsupported_method_discards_the_whole_batch() {
        assert_eq!(
            None,
            collect(2, |i| Some(Some(if i == 0 { CALLABLE } else { b"custom" })))
        );
        assert_eq!(None, collect(2, |i| (i == 0).then_some(Some(CALLABLE))));
        assert_eq!(None, collect(65_537, |_| unreachable!()));
    }

    #[test]
    fn last_direct_declaration_wins_and_the_first_rule_fills_a_gap() {
        let tags = [
            (("a", "rule"), true),
            (("b", "direct"), false),
            (("c", "first"), true),
            (("a", "parent"), false),
            (("c", "second"), true),
            (("a", "self"), false),
        ];
        let mut result = Vec::new();
        declarations(tags.into_iter().map(Some), |(key, value), inherited| {
            if let Some((_, old)) = result.iter_mut().find(|(name, _)| *name == key) {
                if !inherited {
                    *old = value;
                }
            } else {
                result.push((key, value));
            }
            true
        })
        .unwrap();
        assert_eq!(result, [("b", "direct"), ("a", "self"), ("c", "first")]);
    }
}
