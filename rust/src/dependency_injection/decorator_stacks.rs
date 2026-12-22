//! Collect ordinary decorator stacks and expand their service IDs. Each
//! root is planned independently because PHP can change the next stack.

use super::{
    symfony_zend_export_insert, symfony_zend_inherit_append, symfony_zend_next_service_tags,
    symfony_zend_path_fragment, symfony_zend_reference_entries, symfony_zend_tag_match,
};
use crate::values::{builtin_function, dense_buckets, packed};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::io::Write;

unsafe extern "C" {
    fn symfony_zend_stack_arguments(value: &Zval) -> *const Zval;
    fn symfony_zend_stack_member(value: &Zval, id: &mut *const Zval) -> u8;
}

fn lookup<'a>(table: &'a ZendHashTable, name: &[u8]) -> Option<&'a Zval> {
    // SAFETY: No user code runs while the input owns the returned slot.
    unsafe { symfony_zend_path_fragment(table, name.as_ptr(), name.len()).as_ref() }
}

fn collect(definitions: &ZendHashTable) -> Option<Zval> {
    let mut result = Zval::new();
    let mut mixed = std::ptr::null();
    // SAFETY: Both layouts are rooted by the definition snapshot.
    let packed = unsafe { symfony_zend_reference_entries(definitions, &mut mixed) };
    let mut i = 0;
    while i < definitions.nNumUsed as usize {
        // SAFETY: The bridge stops at custom definitions and skips deleted slots.
        let tags = unsafe { symfony_zend_next_service_tags(definitions, &mut i).as_ref() };
        if i == definitions.nNumUsed as usize {
            break;
        }
        let tags = tags?;
        if lookup(tags, b"container.stack").is_some_and(|v| !v.dereference().is_null()) {
            // Cloning a decorator for each service can change later entries.
            if lookup(tags, b"container.tag_decorator").is_some() {
                return None;
            }
            // SAFETY: The tag reader stopped at a live slot in this table.
            let (definition, key, index) = unsafe {
                if packed.is_null() {
                    let item = &*mixed.add(i);
                    (&item.val, item.key.cast_const(), item.h)
                } else {
                    (&*packed.add(i), std::ptr::null(), i as u64)
                }
            };
            // SAFETY: The accessor requires a nonempty ordinary ChildDefinition.
            let arguments = unsafe { symfony_zend_stack_arguments(definition).as_ref()? };
            // SAFETY: Zend copies the arguments and original key into a fresh map.
            unsafe { symfony_zend_tag_match(&mut result, key, index, arguments) };
        }
        i += 1;
    }
    Some(result)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_decorator_stacks(out: &mut Zval, definitions: &ZendHashTable) -> bool {
    let Some(result) = collect(definitions) else {
        return false;
    };
    *out = result;
    true
}

#[unsafe(no_mangle)]
extern "C" fn symfony_decorator_bindings(pop: bool) -> bool {
    macro_rules! builtin {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\dependencyinjection\compiler\", $name),
                $name,
            )
        };
    }
    if pop {
        builtin!("array_pop")
    } else {
        builtin!("end") && builtin!("key") && builtin!("array_search")
    }
}

fn cycle<'a>(path: &'a [&[u8]], target: &[u8]) -> Option<&'a [&'a [u8]]> {
    let start = path.iter().position(|&id| id == target)?;
    Some(&path[start..])
}

fn layer(name: &mut Vec<u8>, id: &[u8]) {
    name.push(b'.');
    name.extend_from_slice(id);
    name.push(b'.');
}

fn index(name: &mut Vec<u8>, key: u64) -> Option<()> {
    match key {
        0..=9 => name.push(b'0' + key as u8),
        _ => write!(name, "{}", key as i64).ok()?,
    }
    Some(())
}

struct Planner<'a> {
    stacks: &'a ZendHashTable,
    active: Vec<&'a [u8]>,
    name: Vec<u8>,
    rows: ext_php_rs::boxed::ZBox<ZendHashTable>,
    bound: bool,
    remaining: usize,
    error: Option<Zval>,
}

impl<'a> Planner<'a> {
    fn visit(
        &mut self,
        id: &'a [u8],
        stack: &'a ZendHashTable,
        parent: Option<usize>,
    ) -> Option<()> {
        if stack.is_empty() || self.active.len() >= 64 {
            return None;
        }
        if let Some(path) = cycle(&self.active, id) {
            let mut report = ZendHashTable::with_capacity(path.len() as u32 + 1);
            for service in path.iter().copied().chain([id]) {
                let mut item = Zval::new();
                item.set_zend_string(ZendStr::new(service, false));
                // SAFETY: Zend copies each string into the private path list.
                if !unsafe { symfony_zend_inherit_append(&mut *report, &item) } {
                    return None;
                }
            }
            let mut error = Zval::new();
            error.set_hashtable(report);
            self.error = Some(error);
            return None;
        }
        self.active.push(id);
        layer(&mut self.name, id);
        let prefix = self.name.len();
        if let Some(items) = packed(stack) {
            for (k, value) in items.iter().enumerate() {
                index(&mut self.name, k as u64)?;
                self.member(value, parent)?;
                self.name.truncate(prefix);
            }
        } else {
            for item in dense_buckets(stack)? {
                // SAFETY: The stack roots all its string keys for this call.
                if let Some(key) = unsafe { item.key.as_ref() } {
                    self.name.extend_from_slice(key.as_bytes());
                } else {
                    index(&mut self.name, item.h)?;
                }
                self.member(&item.val, parent)?;
                self.name.truncate(prefix);
            }
        }
        self.active.pop();
        Some(())
    }

    fn member(&mut self, value: &'a Zval, mut parent: Option<usize>) -> Option<()> {
        self.remaining = self.remaining.checked_sub(1)?;
        let mut id = std::ptr::null();
        // SAFETY: Only exact, initialized PHP objects can lend a string ID.
        match unsafe { symfony_zend_stack_member(value, &mut id) } {
            1 => (),
            kind @ (2 | 3) => {
                // SAFETY: The ID belongs to the object rooted in the stack.
                let id = unsafe { id.as_ref()? }.zend_str()?.as_bytes();
                let target = lookup(self.stacks, id);
                if kind == 2 {
                    // A child extending a stack must run DeepCloner in PHP.
                    if target.is_some() {
                        return None;
                    }
                } else {
                    if !self.bound {
                        return None;
                    }
                    let offset = *parent.get_or_insert(self.name.len());
                    if let Some(target) = target {
                        if target.is_reference() {
                            return None;
                        }
                        return self.visit(id, target.array()?, Some(offset));
                    }
                    self.name.extend_from_slice(id);
                }
            }
            _ => return None,
        }
        let mut child = Zval::new();
        // Only the root reuses definitions. A nested stack contributes the
        // expanded key below the first edge as a ChildDefinition parent.
        let row = if let Some(offset) = parent {
            child.set_zend_string(ZendStr::new(&self.name[offset..], false));
            &child
        } else {
            value
        };
        let count = self.rows.nNumOfElements;
        // SAFETY: The key and value are copied into a private array. On a
        // duplicate key PHP must choose the last assigned decoration target.
        unsafe {
            symfony_zend_export_insert(&mut *self.rows, self.name.as_ptr(), self.name.len(), row)
        };
        (self.rows.nNumOfElements != count).then_some(())
    }
}

fn expand(stacks: &ZendHashTable, root: &Zval, bound: bool) -> Option<Zval> {
    let id = root.zend_str()?.as_bytes();
    let stack = lookup(stacks, id)?;
    if stack.is_reference() {
        return None;
    }
    let stack = stack.array()?;
    let mut plan = Planner {
        stacks,
        active: Vec::new(),
        name: Vec::with_capacity(id.len() + 32),
        rows: ZendHashTable::with_capacity(stack.nNumOfElements),
        bound,
        remaining: 65_536,
        error: None,
    };
    if plan.visit(id, stack, None).is_none() {
        return plan.error;
    }
    let mut rows = Zval::new();
    rows.set_hashtable(plan.rows);
    Some(rows)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_decorator_stack(
    out: &mut Zval,
    stacks: &ZendHashTable,
    root: &Zval,
    bound: bool,
) {
    if let Some(result) = expand(stacks, root, bound) {
        *out = result;
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn cycle_begins_at_the_first_strict_match() {
        let path: &[&[u8]] = &[b"outer", b"01", b"1"];
        assert_eq!(cycle(path, b"01"), Some(&path[1..]));
        assert_eq!(cycle(path, b"1"), Some(&path[2..]));
        assert_eq!(cycle(path, b"001"), None);
    }

    #[test]
    fn indexes_preserve_signed_php_keys() {
        for key in [i64::MIN, -1, 0, 3, 10, i64::MAX] {
            let mut name = Vec::new();
            index(&mut name, key as u64).unwrap();
            assert_eq!(name, key.to_string().as_bytes());
        }
    }

    #[test]
    fn parent_starts_immediately_after_the_outer_key() {
        let mut name = Vec::new();
        layer(&mut name, b"outer");
        name.extend_from_slice(b"first");
        let start = name.len();
        layer(&mut name, b"inner\0\xff");
        index(&mut name, 2).unwrap();
        name.extend_from_slice(b"leaf");
        assert_eq!(name, b".outer.first.inner\0\xff.2leaf");
        assert_eq!(&name[start..], b".inner\0\xff.2leaf");
    }
}
