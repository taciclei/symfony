//! ContainerBuilder captures a locator's arguments by value. Each row
//! still invokes the builder on demand, even for literal arguments.
use super::symfony_zend_reference_id;
use crate::values::visit;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::ptr;

unsafe extern "C" {
    fn symfony_zend_locator_type(reference: &Zval) -> *const Zval;
    fn symfony_zend_locator_row(
        refs: &mut ZendHashTable,
        types: &mut ZendHashTable,
        key: *const ZendStr,
        index: u64,
        value: &Zval,
        name: *const Zval,
    );
}

enum Provided<'a> {
    Unknown,
    Typed(&'a Zval),
}

fn provided(value: &Zval, expression: bool) -> Option<Provided<'_>> {
    if !value.is_object() {
        return Some(Provided::Unknown);
    }
    let mut behavior = 0;
    let mut typed = false;
    // SAFETY: An exact non-lazy reference lends initialized properties.
    // Subclasses can override getType(), so defer the entire walk to PHP.
    if unsafe { symfony_zend_reference_id(value, &mut behavior, &mut typed).is_null() } {
        if !expression {
            return None;
        }
        let class = value.object()?.get_class_entry().name()?;
        return super::expression_arguments::deferred(class).then_some(Provided::Unknown);
    }
    if !typed {
        return Some(Provided::Unknown);
    }
    // SAFETY: The exact TypedReference just checked is rooted in the
    // input. No callback can invalidate its type before Zend copies it.
    let name = unsafe { symfony_zend_locator_type(value).as_ref()? };
    (name.is_string() && !name.is_reference()).then_some(Provided::Typed(name))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_runtime_locators(
    source: &ZendHashTable,
    refs: &mut ZendHashTable,
    types: &mut ZendHashTable,
    expression: bool,
) -> bool {
    visit(source, |entry| {
        if entry.value.is_indirect() {
            return false;
        }
        // foreach by value breaks the outer reference, but not references
        // held inside a nested array.
        let value = entry.value.dereference();
        let name = match provided(value, expression) {
            Some(Provided::Unknown) => ptr::null(),
            Some(Provided::Typed(name)) => ptr::from_ref(name),
            None => return false,
        };
        // SAFETY: The two fresh outputs cannot alias the borrowed source.
        // The adapter copies both values under the original PHP key.
        unsafe {
            symfony_zend_locator_row(
                refs,
                types,
                entry.key.map_or(ptr::null(), ptr::from_ref),
                entry.index,
                value,
                name,
            )
        }
        true
    })
}
