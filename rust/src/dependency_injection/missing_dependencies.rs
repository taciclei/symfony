//! Evaluate container.remove_if_missing conditions up to the next PHP
//! action. A removal (including logging and destruction) can change any
//! later service, alias or condition.

use super::{
    entry, retention_slot, symfony_resolve_definition, symfony_zend_alias_id,
    symfony_zend_iterator_root,
    tagged_iterators::{Root, Step, walk},
};
use crate::values::{builtin_function, dense_buckets, packed};
use ext_php_rs::{
    flags::DataType,
    types::{ZendHashTable, Zval},
};

unsafe extern "C" {
    fn symfony_zend_missing_defined(
        definitions: &ZendHashTable,
        tagged: &ZendHashTable,
        index: usize,
    ) -> bool;
    fn symfony_zend_missing_step(
        out: &mut Zval,
        tagged: &ZendHashTable,
        index: usize,
        tag: *const Zval,
    );
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum Condition<T> {
    Services(T),
    Php,
}

// PHP diagnoses invalid keys and missing attributes in declaration order.
// A null attribute is absent for isset(), but its name still needs checking.
fn condition<'a, T>(
    fields: impl Iterator<Item = Option<(&'a [u8], Option<T>)>>,
) -> Option<Condition<T>> {
    let mut service = None;
    let mut class = false;
    let mut package = false;
    for field in fields {
        match field? {
            (b"service", value) => service = value,
            (b"class", value) => class = value.is_some(),
            (b"package" | b"parent_packages", value) => package |= value.is_some(),
            _ => return None,
        }
    }
    if class {
        Some(Condition::Php)
    } else if package {
        None
    } else {
        service.map(Condition::Services)
    }
}

fn attributes(tag: &Zval) -> Option<Condition<&Zval>> {
    if tag.is_reference() {
        return None;
    }
    let fields = dense_buckets(tag.array()?)?;
    condition(fields.iter().map(|b| {
        // SAFETY: The tag roots its dense, mixed buckets. An integer key
        // or a reference requires PHP validation.
        let name = unsafe { b.key.as_ref()? };
        (!b.val.is_reference()).then_some((name.as_bytes(), (!b.val.is_null()).then_some(&b.val)))
    }))
}

fn validate(tagged: &ZendHashTable) -> Option<bool> {
    if !builtin_function(
        r"symfony\component\dependencyinjection\compiler\array_keys",
        "array_keys",
    ) || !builtin_function(
        r"symfony\component\dependencyinjection\compiler\array_diff",
        "array_diff",
    ) {
        return None;
    }
    let mut has_services = false;
    for i in 0..tagged.nNumUsed as usize {
        let tags = retention_slot(tagged, i)?;
        if tags.is_reference() {
            return None;
        }
        for tag in packed(tags.array()?)? {
            has_services |= matches!(attributes(tag)?, Condition::Services(_));
        }
    }
    Some(has_services)
}

struct Services<'a> {
    definitions: &'a ZendHashTable,
    aliases: &'a ZendHashTable,
}

impl Services<'_> {
    fn has(&self, name: &Zval) -> Option<bool> {
        if name.is_reference() || !name.is_string() {
            return None;
        }
        // SAFETY: The alias map and tag both live through this lookup.
        // Cycles and custom string conversions defer to the original loop.
        let id = unsafe { symfony_resolve_definition(self.aliases, name, false).as_ref()? };
        Some(entry(self.definitions, id).is_some())
    }

    fn holds(&self, services: &Zval) -> Option<bool> {
        if services.is_reference() {
            return None;
        }
        let Some(names) = services.array() else {
            return self.has(services);
        };
        for i in 0..names.nNumUsed as usize {
            let name = retention_slot(names, i)?;
            if !matches!(name.get_type(), DataType::Undef) && self.has(name)? {
                return Some(true);
            }
        }
        Some(false)
    }

    fn check<'a>(&self, tags: &'a Zval) -> Option<Visit<&'a Zval>> {
        if tags.is_reference() {
            return None;
        }
        for tag in packed(tags.array()?)? {
            let Condition::Services(names) = attributes(tag)? else {
                return Some(Visit::Check);
            };
            if !self.holds(names)? {
                return Some(Visit::Remove(tag));
            }
        }
        Some(Visit::Keep)
    }
}

// A callback must finish before we can read the next row. PHP decides
// whether to start another sweep after visiting the last row.
#[derive(Debug, PartialEq, Eq)]
enum Visit<T> {
    Keep,
    Check,
    Remove(T),
}

fn next<T>(
    len: usize,
    start: usize,
    mut read: impl FnMut(usize) -> Visit<T>,
) -> Option<(usize, Option<T>)> {
    for index in start..len {
        match read(index) {
            Visit::Keep => continue,
            Visit::Check => return Some((index, None)),
            Visit::Remove(tag) => return Some((index, Some(tag))),
        }
    }
    None
}

#[unsafe(no_mangle)]
extern "C" fn symfony_missing_dependencies(
    out: &mut Zval,
    tagged: &ZendHashTable,
    definitions: &ZendHashTable,
    aliases: &ZendHashTable,
    offset: i64,
) {
    let start = if offset == -1 {
        match validate(tagged) {
            None => return,
            Some(false) => return out.set_bool(false),
            Some(true) => 0,
        }
    } else {
        offset as usize
    };
    let services = Services {
        definitions,
        aliases,
    };
    let result = next(tagged.nNumUsed as usize, start, |i| {
        let Some(tags) = retention_slot(tagged, i) else {
            return Visit::Keep;
        };
        if matches!(tags.get_type(), DataType::Undef) {
            return Visit::Keep;
        }
        // SAFETY: The nonempty slot owns a live integer or string key.
        if !unsafe { symfony_zend_missing_defined(definitions, tagged, i) } {
            return Visit::Keep;
        }
        services.check(tags).unwrap_or(Visit::Check)
    });
    if let Some((index, tag)) = result {
        let failed = tag.map_or(std::ptr::null(), std::ptr::from_ref);
        // SAFETY: The key and optional failed tag belong to the PHP snapshot.
        // Zend copies both before a callback can change the live graph.
        unsafe { symfony_zend_missing_step(out, tagged, index, failed) };
    } else {
        out.set_bool(true);
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_missing_alias(
    out: &mut Zval,
    aliases: &ZendHashTable,
    id: &Zval,
    offset: usize,
    observed: bool,
) {
    let Some(name) = id.zend_str() else { return };
    let step = walk(aliases.nNumUsed as usize, offset, |i| {
        let Some(alias) = retention_slot(aliases, i) else {
            return Root::Custom;
        };
        if matches!(alias.get_type(), DataType::Undef) {
            return Root::Skip;
        }
        if observed {
            return Root::Custom;
        }
        // SAFETY: Only an ordinary alias lends its string. The snapshot
        // owns that string until recursion returns to PHP.
        match unsafe { symfony_zend_alias_id(alias, false).as_ref() }.and_then(Zval::zend_str) {
            Some(target) if target.as_bytes() == name.as_bytes() => Root::Visit,
            Some(_) => Root::Skip,
            None => Root::Custom,
        }
    });
    match step {
        Some(Step::Done(_)) => out.set_bool(true),
        Some(Step::Visit {
            slot,
            next,
            previous,
        }) => {
            // SAFETY: The chosen slot is live in this alias snapshot.
            unsafe {
                symfony_zend_iterator_root(out, aliases, slot, next, previous.is_some(), usize::MAX)
            };
        }
        None => {}
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn checks_every_attribute_before_selecting_php() {
        let class = Some((b"class".as_slice(), Some(3)));
        let service = Some((b"service".as_slice(), Some(2)));
        let package = Some((b"package".as_slice(), Some(1)));
        assert_eq!(
            condition([service].into_iter()),
            Some(Condition::Services(2))
        );
        assert_eq!(
            condition([class, service, package].into_iter()),
            Some(Condition::Php)
        );
        assert_eq!(condition([service, package].into_iter()), None);
        assert_eq!(condition([class, Some((b"bad", None))].into_iter()), None);
        assert_eq!(
            condition([Some((b"service".as_slice(), None::<u8>))].into_iter()),
            None
        );
        assert_eq!(
            condition([service, Some((b"parent_packages", None))].into_iter()),
            Some(Condition::Services(2))
        );
    }

    #[test]
    fn never_replays_earlier_class_lookups() {
        for len in 0..9 {
            for cursor in 0..=len {
                let mut seen = Vec::new();
                assert_eq!(
                    next(len, cursor, |i| {
                        seen.push(i);
                        Visit::<()>::Keep
                    }),
                    None
                );
                assert_eq!(seen, (cursor..len).collect::<Vec<_>>());
            }
        }
    }

    #[test]
    fn resumes_at_the_live_row_after_each_php_callback() {
        let mut flags = [true, false, true, false];
        assert_eq!(
            next(4, 0, |i| match i {
                0 => Visit::Keep,
                1 => Visit::Remove(i),
                _ => panic!("read beyond a removal"),
            }),
            Some((1, Some(1)))
        );
        flags[0] = false;
        flags[3] = true;
        assert_eq!(
            next(4, 2, |i| if flags[i] {
                Visit::Keep
            } else {
                Visit::Remove(i)
            }),
            None
        );
        assert_eq!(
            next(4, 0, |i| if flags[i] {
                Visit::Keep
            } else {
                Visit::Remove(i)
            }),
            Some((0, Some(0)))
        );
        assert_eq!(
            next(4, 1, |i| if i == 1 {
                Visit::<()>::Check
            } else {
                panic!("read beyond PHP")
            }),
            Some((1, None))
        );
    }
}
