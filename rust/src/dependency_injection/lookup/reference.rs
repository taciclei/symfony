//! The builder and the dumper read only exact, initialized references.
//! A subclass may run user code in getType() or __toString().
use std::ptr::NonNull;

use ext_php_rs::ffi::{IS_LONG, IS_STRING, zend_class_entry};
use ext_php_rs::types::Zval;

use super::{Bindings, bindings, store};
use crate::values::typed_private_offset;

const PLAIN: &str = r"Symfony\Component\DependencyInjection\Reference";
const TYPED: &str = r"Symfony\Component\DependencyInjection\TypedReference";

#[derive(Clone, Copy)]
pub(super) struct Layout {
    owner: NonNull<zend_class_entry>,
    id: usize,
    behavior: usize,
    name: Option<usize>,
}

pub(in crate::dependency_injection) struct Reference<'a> {
    pub(in crate::dependency_injection) id: &'a Zval,
    pub(in crate::dependency_injection) behavior: i64,
    pub(in crate::dependency_injection) name: Option<&'a Zval>,
}

fn declared(class: &str, parent: Option<&str>) -> bool {
    matches!((class, parent), (PLAIN, None) | (TYPED, Some(PLAIN)))
}

#[cold]
unsafe fn bind(class: &zend_class_entry) -> Option<Layout> {
    let parent = class.parent();
    if !declared(class.name()?, parent.and_then(|ce| ce.name())) {
        return None;
    }
    let base = parent.unwrap_or(class);
    let layout = Layout {
        owner: NonNull::from(class),
        id: typed_private_offset(class, base, "id", 1 << IS_STRING)?,
        behavior: typed_private_offset(class, base, "invalidBehavior", 1 << IS_LONG)?,
        name: if parent.is_some() {
            Some(typed_private_offset(class, class, "type", 1 << IS_STRING)?)
        } else {
            None
        },
    };
    // SAFETY: Only immutable class metadata enters the executor's cache.
    unsafe {
        let mut state: Bindings = bindings();
        if parent.is_some() {
            state.typed_reference = Some(layout);
        } else {
            state.reference = Some(layout);
        }
        store(state);
    }
    Some(layout)
}

#[inline(always)]
pub(in crate::dependency_injection) fn read(value: &Zval) -> Option<Reference<'_>> {
    if !value.is_object() {
        return None;
    }
    let object = value.object()?;
    if object.is_lazy() {
        return None;
    }
    // SAFETY: The live object owns every slot, including the parent's
    // private fields. No PHP call can intervene. A deserialized reference
    // may lack its behavior until getInvalidBehavior() restores it.
    unsafe {
        let state = bindings();
        let layout = match (state.reference, state.typed_reference) {
            (Some(plain), _) if plain.owner.as_ptr() == object.ce => plain,
            (_, Some(typed)) if typed.owner.as_ptr() == object.ce => typed,
            _ => bind(object.get_class_entry())?,
        };
        let slot = |offset| &*value.value.obj.byte_add(offset).cast::<Zval>();
        let id = slot(layout.id);
        let behavior = slot(layout.behavior);
        if !id.is_string() || !behavior.is_long() {
            return None;
        }
        let name = layout.name.map(slot);
        if name.is_some_and(|ty| !ty.is_string()) {
            return None;
        }
        Some(Reference {
            id,
            behavior: behavior.value.lval,
            name,
        })
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_exact_reference_classes_can_skip_accessors() {
        assert!(declared(PLAIN, None));
        assert!(declared(TYPED, Some(PLAIN)));
        assert!(!declared(TYPED, None));
        assert!(!declared("Custom", Some(TYPED)));
        assert!(!declared("Overridden", Some(PLAIN)));
        assert!(!declared(TYPED, Some("Other")));
    }
}
